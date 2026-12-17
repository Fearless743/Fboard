<?php

namespace App\Http\Resources;

use App\Models\Order;
use App\Services\OrderService;
use App\Services\PlanService;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

/**
 * @mixin Order
 */
class OrderResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $order = $this->resource;
        $isDeposit = OrderService::isDepositOrder($order);

        // 不再调用 parent::toArray()：它会把已加载的 plan / payment 关系先按模型
        // 数组序列化一遍，随后又被下面的 period / plan / payment 覆盖，等于把
        // plan 关系（含 PlanResource 的模板替换）重复算两次。这里直接取属性数组，
        // 再按关系加载顺序补上关系字段，键顺序与原生实现一致。
        $row = $order->attributesToArray();

        foreach ($order->getRelations() as $relation => $value) {
            $key = Model::$snakeAttributes ? Str::snake($relation) : $relation;

            if ($key === 'plan') {
                $row[$key] = $isDeposit
                    ? ['id' => 0, 'name' => 'deposit']
                    : ($value ? PlanResource::make($value)->toArray($request) : null);
                continue;
            }

            if ($key === 'payment') {
                $row[$key] = $value ? [
                    'id' => $value->id,
                    'name' => $value->name,
                    'payment' => $value->payment,
                    'icon' => $value->icon,
                ] : null;
                continue;
            }

            if ($value instanceof Arrayable) {
                $row[$key] = $value->toArray();
            } elseif ($value === null) {
                $row[$key] = null;
            }
        }

        // period 在原实现里总是最后追加（'plan' 已存在于 spread 结果中，只覆盖值不移动位置）
        $row['period'] = $isDeposit
            ? Order::PERIOD_DEPOSIT
            : PlanService::getLegacyPeriod((string) $order->period);

        return $row;
    }
}
