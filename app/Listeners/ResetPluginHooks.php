<?php

namespace App\Listeners;

use App\Services\Plugin\HookManager;

/**
 * Octane 每请求清理插件 hook 注册表。
 *
 * HookManager 的注册表是进程级静态状态，插件在每次请求的
 * InitializePlugins 中间件里重新 boot 并注册 hook。如果没有在请求边界清空，
 * 同一个 hook 的回调会随请求数线性增长：
 *
 *   - ticket.create.after 累积后，提交 1 个工单会派发 N 份 Telegram 通知；
 *   - protocols.definitions 累积后，订阅渲染耗时随请求数上升。
 *
 * 必须挂在 RequestReceived（而非 WorkerStarting）：后者每个 worker 只触发
 * 一次，挡不住请求级累积。
 */
class ResetPluginHooks
{
    public function handle(): void
    {
        HookManager::reset();
    }
}
