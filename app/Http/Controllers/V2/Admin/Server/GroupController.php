<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class GroupController extends Controller
{
    public function fetch(Request $request): JsonResponse
    {
        $serverGroups = ServerGroup::query()
            ->orderByDesc('id')
            ->get();

        $groupCounts = [];
        User::query()->whereNotNull('plans')->orderBy('id')->chunkById(500, function ($users) use (&$groupCounts) {
            foreach ($users as $user) {
                $gids = [];
                foreach ($user->getPlanEntries() as $entry) {
                    $gids[$entry->group_id] = true;
                }
                foreach ($gids as $gid => $v) {
                    $groupCounts[$gid] = ($groupCounts[$gid] ?? 0) + 1;
                }
            }
        });
        $serverGroups->each(fn ($group) => $group->setAttribute('users_count', (int) ($groupCounts[$group->id] ?? 0)));

        // 只在需要时手动加载server_count
        $serverGroups->each(function ($group) {
            $group->setAttribute('server_count', $group->server_count);
        });

        return $this->success($serverGroups);
    }

    public function save(Request $request)
    {
        if (empty($request->input('name'))) {
            return $this->fail([422, '组名不能为空']);
        }

        if ($request->input('id')) {
            $serverGroup = ServerGroup::find($request->input('id'));
        } else {
            $serverGroup = new ServerGroup();
        }

        $serverGroup->name = $request->input('name');
        return $this->success($serverGroup->save());
    }

    public function drop(Request $request)
    {
        $groupId = $request->input('id');

        $serverGroup = ServerGroup::find($groupId);
        if (!$serverGroup) {
            return $this->fail([400202, '组不存在']);
        }
        if (Server::whereJsonContains('group_ids', $groupId)->exists()) {
            return $this->fail([400, '该组已被节点所使用，无法删除']);
        }

        if (Plan::where('group_id', $groupId)->exists()) {
            return $this->fail([400, '该组已被订阅所使用，无法删除']);
        }
        $usedByUser = false;
        User::query()->whereNotNull('plans')->orderBy('id')->chunkById(500, function ($users) use (&$usedByUser, $groupId) {
            if ($usedByUser) {
                return;
            }
            foreach ($users as $user) {
                foreach ($user->getPlanEntries() as $entry) {
                    if ($entry->group_id === (int) $groupId) {
                        $usedByUser = true;
                        return;
                    }
                }
            }
        });
        if ($usedByUser) {
            return $this->fail([400, '该组已被用户所使用，无法删除']);
        }
        return $this->success($serverGroup->delete());
    }
}
