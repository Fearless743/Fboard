<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use Closure;
use Illuminate\Support\Facades\Auth;

class SuperAdmin
{
    /**
     * 仅允许超级管理员访问（插件管理专用中间件）。
     *
     * 插件管理（上传/安装/启用/配置/执行动作等）等价于服务器任意代码执行：
     * 插件包中的 Plugin.php 会被 require_once 并实例化。
     * 超级管理员判定为 id=1（安装时创建的初始管理员）或 is_admin=1 的管理员，
     * 封禁账号一律拒绝。此处仅放开插件管理，不改变用户提权/敏感配置的限制。
     */
    public function handle($request, Closure $next)
    {
        /** @var \App\Models\User|null $user */
        $user = Auth::guard('sanctum')->user();

        if (!$user
            || (int) $user->banned === 1
            || ((int) $user->id !== 1 && (int) $user->is_admin !== 1)) {
            return response()->json(['message' => '仅超级管理员可执行此操作'], 403);
        }

        return $next($request);
    }
}
