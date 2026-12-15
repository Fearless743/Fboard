<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PlanSave;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Models\UserPlan;
use App\Services\Plugin\HookManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PlanController extends Controller
{
    public function fetch(Request $request)
    {
        $current = $request->input('current', 1);
        $pageSize = $request->input('pageSize', 10);

        $plans = Plan::orderBy('sort', 'ASC')
            ->with([
                'group:id,name'
            ]);

        // 名称模糊搜索（含拼音支持）
        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $plans->pinyinSearch($search, ['name']);
        }

        $plans = $plans->paginate(
                perPage: $pageSize,
                page: $current
            );

        $now = time();
        $planIds = collect($plans->items())->pluck('id')->map(fn ($id) => (int) $id)->all();
        $counts = [];
        if (!empty($planIds)) {
            User::query()->whereNotNull('plans')->orderBy('id')->chunkById(500, function ($users) use (&$counts, $planIds, $now) {
                foreach ($users as $user) {
                    $seen = [];
                    $activeSeen = [];
                    foreach ($user->getPlanEntries() as $entry) {
                        if (in_array($entry->plan_id, $planIds, true)) {
                            $seen[$entry->plan_id] = true;
                            if ($entry->isActive($now)) {
                                $activeSeen[$entry->plan_id] = true;
                            }
                        }
                    }
                    foreach ($seen as $pid => $v) {
                        $counts[$pid]['users'] = ($counts[$pid]['users'] ?? 0) + 1;
                    }
                    foreach ($activeSeen as $pid => $v) {
                        $counts[$pid]['active'] = ($counts[$pid]['active'] ?? 0) + 1;
                    }
                }
            });
        }
        foreach ($plans->items() as $plan) {
            $plan->setAttribute('users_count', (int) ($counts[$plan->id]['users'] ?? 0));
            $plan->setAttribute('active_users_count', (int) ($counts[$plan->id]['active'] ?? 0));
        }

        return response([
            'data' => $plans->items(),
            'total' => $plans->total(),
            'current_page' => $plans->currentPage(),
            'per_page' => $plans->perPage(),
            'last_page' => $plans->lastPage(),
        ]);
    }

    public function save(PlanSave $request)
    {
        $params = $request->validated();

        if ($request->input('id')) {
            $plan = Plan::find($request->input('id'));
            if (!$plan) {
                return $this->fail([400202, '该订阅不存在']);
            }

            HookManager::call('admin.plan.save.before', [
                'plan' => $plan,
                'params' => $params,
                'request' => $request,
            ]);

            DB::beginTransaction();
            try {
                if ($request->input('force_update')) {
                    $quota = (int) $params['transfer_enable'] * 1073741824;
                    User::query()->whereNotNull('plans')->orderBy('id')->chunkById(500, function ($users) use ($plan, $params, $quota) {
                        foreach ($users as $user) {
                            // 逐行加锁后再读改写 plans，避免覆盖并发流量扣减/其它订单写入。
                            $locked = User::query()->whereKey($user->id)->lockForUpdate()->first();
                            if (!$locked) {
                                continue;
                            }
                            $entries = $locked->getPlanEntries();
                            $changed = false;
                            foreach ($entries as $entry) {
                                if ($entry->plan_id === (int) $plan->id) {
                                    $entry->group_id = (int) $params['group_id'];
                                    $entry->transfer_enable = $quota;
                                    $entry->speed_limit = $params['speed_limit'] !== null ? (int) $params['speed_limit'] : null;
                                    $entry->device_limit = $params['device_limit'] !== null ? (int) $params['device_limit'] : null;
                                    $entry->updated_at = time();
                                    $changed = true;
                                }
                            }
                            if ($changed) {
                                $locked->putPlanEntries($entries);
                                $locked->save();
                            }
                        }
                    });
                }
                $plan->update($params);
                DB::commit();

                HookManager::call('admin.plan.save.after', [
                    'plan' => $plan,
                    'params' => $params,
                    'request' => $request,
                ]);

                return $this->success(true);
            } catch (\Exception $e) {
                DB::rollBack();
                Log::error($e);
                return $this->fail([500, '保存失败']);
            }
        }

        HookManager::call('admin.plan.save.before', [
            'plan' => null,
            'params' => $params,
            'request' => $request,
        ]);

        $plan = Plan::create($params);
        if (!$plan) {
            return $this->fail([500, '创建失败']);
        }

        HookManager::call('admin.plan.save.after', [
            'plan' => $plan,
            'params' => $params,
            'request' => $request,
        ]);

        return $this->success(true);
    }

    public function drop(Request $request)
    {
        $planId = $request->input('id');

        // 仅拦截进行中的订单；已完成/已取消/已折抵为历史记录，不挡删除
        $hasActiveOrders = Order::where('plan_id', $planId)
            ->whereIn('status', [
                Order::STATUS_PENDING,
                Order::STATUS_PROCESSING,
            ])
            ->exists();
        if ($hasActiveOrders) {
            return $this->fail([400201, '该订阅下存在未完成订单无法删除']);
        }

        $now = time();
        $hasActiveUsers = false;
        User::query()->whereNotNull('plans')->orderBy('id')->chunkById(500, function ($users) use (&$hasActiveUsers, $planId, $now) {
            if ($hasActiveUsers) {
                return;
            }
            foreach ($users as $user) {
                $entry = $user->getPlanEntry((int) $planId);
                if ($entry && $entry->isActive($now)) {
                    $hasActiveUsers = true;
                    return;
                }
            }
        });
        if ($hasActiveUsers) {
            return $this->fail([400201, '该订阅下存在用户无法删除']);
        }

        $plan = Plan::find($planId);
        if (!$plan) {
            return $this->fail([400202, '该订阅不存在']);
        }

        HookManager::call('admin.plan.drop.before', [
            'plan' => $plan,
            'request' => $request,
        ]);

        DB::beginTransaction();
        try {
            // 解除该套餐的用户记录后再删套餐（事务内加锁并二次确认无活跃实例）。
            User::query()->whereNotNull('plans')->orderBy('id')->chunkById(500, function ($users) use ($planId) {
                foreach ($users as $user) {
                    $locked = User::query()->whereKey($user->id)->lockForUpdate()->first();
                    if (!$locked) {
                        continue;
                    }
                    $entries = $locked->getPlanEntries();
                    $entry = null;
                    foreach ($entries as $e) {
                        if ($e->plan_id === (int) $planId) {
                            $entry = $e;
                            break;
                        }
                    }
                    if ($entry && $entry->isActive(time())) {
                        throw new \RuntimeException('该订阅下存在用户无法删除');
                    }
                    $filtered = array_values(array_filter($entries, fn ($e) => $e->plan_id !== (int) $planId));
                    if (count($filtered) !== count($entries)) {
                        $locked->putPlanEntries($filtered);
                        $locked->save();
                    }
                }
            });
            $result = $plan->delete();
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e);
            return $this->fail([500, '删除失败']);
        }

        HookManager::call('admin.plan.drop.after', [
            'plan' => $plan,
            'request' => $request,
        ]);

        return $this->success($result);
    }

    public function update(Request $request)
    {
        $updateData = $request->only([
            'show',
            'renew',
            'sell'
        ]);

        $plan = Plan::find($request->input('id'));
        if (!$plan) {
            return $this->fail([400202, '该订阅不存在']);
        }

        HookManager::call('admin.plan.update.before', [
            'plan' => $plan,
            'params' => $updateData,
            'request' => $request,
        ]);

        try {
            $plan->update($updateData);
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '保存失败']);
        }

        HookManager::call('admin.plan.update.after', [
            'plan' => $plan,
            'params' => $updateData,
            'request' => $request,
        ]);

        return $this->success(true);
    }

    public function sort(Request $request)
    {
        $params = $request->validate([
            'ids' => 'required|array'
        ]);

        HookManager::call('admin.plan.sort.before', [
            'params' => $params,
            'request' => $request,
        ]);

        try {
            DB::beginTransaction();
            foreach ($params['ids'] as $k => $v) {
                if (!Plan::find($v)->update(['sort' => $k + 1])) {
                    throw new \Exception();
                }
            }
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e);
            return $this->fail([500, '保存失败']);
        }

        HookManager::call('admin.plan.sort.after', [
            'params' => $params,
            'request' => $request,
        ]);

        return $this->success(true);
    }
}
