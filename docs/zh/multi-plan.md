# 多套餐（multi-plan）运维手册

> 套餐数据唯一权威源：`v2_user.plans`（JSON 数组）。`v2_user` 旧 9 列
> （`plan_id/group_id/transfer_enable/u/d/expired_at/speed_limit/device_limit/next_reset_at`）已删除，
> 旧接口字段由 `User` 模型访问器从 `plans` 实时聚合返回。
>
> 开关（订阅配置段）：
> - `multi_plan_enable`：关闭=单套餐语义；开启=多套餐并行。
> - `multi_plan_user_sort_enable`：是否允许用户手动排序扣减顺序（默认关闭，需同时开启多套餐）。

## 数据结构

同一用户同一 `plan_id` 只有一条记录，`plan_id` 兼作标识：

```json
[
  {
    "plan_id": 3,
    "group_id": 1,
    "order_ids": [12, 13],
    "transfer_enable": 107374182400,
    "u": 0,
    "d": 0,
    "expired_at": 1767225600,
    "last_reset_at": null,
    "speed_limit": null,
    "device_limit": null,
    "sort_order": 0,
    "created_at": 1764547200,
    "updated_at": 1764547200
  }
]
```

- `expired_at = null` 表示永久。
- `last_reset_at` 用于按套餐判断自动重置是否到期，以及过滤重置前入队的旧上报。
- 是否耗尽实时按 `u + d >= transfer_enable` 判断；下次重置时间按规则实时计算，不落库。
- 所有写操作需在事务内锁住用户行后读改写 `plans`。

## 发版顺序

1. `2026_10_04_000001_add_plans_to_v2_user_table`：新增 `plans` 列并回填存量用户（幂等）。
2. `2026_10_05_000001_drop_plan_columns_from_v2_user_table`：删除旧 9 列（大表注意备份/低阻塞删列）。

## 行为速查

- 扣减范围：节点只扣自身 `group_ids` 覆盖的套餐（节点未配置分组时兼容为全部有效套餐）；范围内按顺序扣减。
- 扣减顺序：手动排序生效时 `sort_order` 非 0 优先（小在前）→ `expired_at` 升序（永久最后）→ `created_at` 升序 → `plan_id` 升序。
- 用户端 `POST /api/v1/user/planSort` 传有序 `plan_id` 数组；开关关闭返回 400 且扣减忽略 `sort_order`。
- 同套餐购买：未过期=续费（累加配额、顺延到期、保留用量）；已过期=复用记录（重置配额/用量/到期）。
- 购买其他套餐时清理已过期套餐、已耗尽的永久套餐；购买重置包不清理。
- 重置包只清目标 `plan_id` 套餐的 `u/d` 并刷新 `last_reset_at`，不影响其他套餐。
- 不设定时清理任务；定时流量重置任务按规则实时判断到期套餐。
- 一致性检查：`php artisan fboard:check-user-plans`（只报不改，每日 01:30）。
