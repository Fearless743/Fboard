<?php

namespace App\Jobs;

use App\Models\User;
use App\Models\UserPlan;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

class TrafficFetchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $data;
    protected $server;
    protected $protocol;
    protected $timestamp;
    /** 面板收到这份 report 的时刻，用于判断流量产生于哪次流量重置之前 */
    protected $reportTs;

    public $tries = 3;
    public $timeout = 60;
    public $maxExceptions = 3;

    public function backoff(): array
    {
        return [5, 15, 30];
    }

    public function __construct(array $server, array $data, $protocol, int $timestamp, ?int $reportTs = null)
    {
        $this->onQueue('traffic_fetch');
        $this->server = $server;
        $this->data = $data;
        $this->protocol = $protocol;
        $this->timestamp = $timestamp;
        $this->reportTs = $reportTs;
    }

    public function handle(): void
    {
        $userIds = array_keys($this->data);
        if (empty($userIds)) {
            return;
        }

        $rate = (float) ($this->server['rate'] ?? 1);
        if ($rate <= 0) {
            $rate = 1.0;
        }
        $reportTs = (int) ($this->reportTs ?: time());
        $now = time();
        $touched = [];
        // 节点流量只扣该节点所属权限组的套餐；未配置分组时保持兼容（全部有效套餐）。
        $serverGroupIds = $this->server['group_ids'] ?? [];
        if (is_string($serverGroupIds)) {
            $decodedGroups = json_decode($serverGroupIds, true);
            $serverGroupIds = is_array($decodedGroups) ? $decodedGroups : [];
        }
        $serverGroupIds = array_values(array_unique(array_map('intval', (array) $serverGroupIds)));

        foreach ($this->data as $uid => $v) {
            $uid = (int) $uid;
            $uInc = (int) max(0, (int) round(((float) $v[0]) * $rate));
            $dInc = (int) max(0, (int) round(((float) $v[1]) * $rate));
            if ($uInc === 0 && $dInc === 0) {
                continue;
            }

            $charged = DB::transaction(function () use ($uid, $uInc, $dInc, $reportTs, $now, $serverGroupIds) {
                $row = DB::table('v2_user')->where('id', $uid)->lockForUpdate()->first();
                if (!$row) {
                    return false;
                }
                $raw = $row->plans;
                $decoded = is_string($raw) ? json_decode($raw, true) : ($raw ?? []);
                $entries = [];
                foreach ((array) $decoded as $item) {
                    if (is_array($item) && !empty($item['plan_id'])) {
                        $entries[] = UserPlan::fromArray($item);
                    }
                }
                $active = array_values(array_filter($entries, fn (UserPlan $p) => $p->isActive($now)));
                if (!empty($serverGroupIds)) {
                    $active = array_values(array_filter(
                        $active,
                        fn (UserPlan $p) => in_array($p->group_id, $serverGroupIds, true)
                    ));
                }
                if (empty($active)) {
                    return false;
                }
                $ordered = UserPlan::sortForDeduction($active);

                $remU = $uInc;
                $remD = $dInc;
                $changedPlanIds = [];
                $last = null;
                foreach ($ordered as $entry) {
                    if ($remU <= 0 && $remD <= 0) {
                        break;
                    }
                    // 该套餐最近一次重置之后才产生流量：重置前的旧上报不计入。
                    if ($entry->last_reset_at !== null && $reportTs < $entry->last_reset_at) {
                        continue;
                    }
                    $last = $entry;
                    $capacity = max(0, $entry->transfer_enable - $entry->u - $entry->d);
                    if ($capacity <= 0) {
                        continue;
                    }
                    $takeU = min($remU, $capacity);
                    $takeD = min($remD, $capacity - $takeU);
                    if ($takeU <= 0 && $takeD <= 0) {
                        continue;
                    }
                    $entry->u += $takeU;
                    $entry->d += $takeD;
                    $entry->updated_at = $now;
                    $remU -= $takeU;
                    $remD -= $takeD;
                    $changedPlanIds[$entry->plan_id] = true;
                }

                if (($remU > 0 || $remD > 0) && $last !== null) {
                    // 全部套餐已满：剩余记到最后一条负债，不丢流量。
                    $last->u += $remU;
                    $last->d += $remD;
                    $last->updated_at = $now;
                    $remU = 0;
                    $remD = 0;
                    $changedPlanIds[$last->plan_id] = true;
                }

                if ($remU === $uInc && $remD === $dInc) {
                    return false;
                }

                $serialized = array_map(fn (UserPlan $p) => $p->toArray(), $entries);
                DB::table('v2_user')->where('id', $uid)->update([
                    'plans' => json_encode($serialized, JSON_UNESCAPED_UNICODE),
                    't' => $now,
                ]);
                return true;
            }, 3);

            if ($charged) {
                $touched[] = $uid;
            }
        }

        if (!empty($touched)) {
            Redis::sadd('traffic:pending_check', ...$touched);
        }
    }
}
