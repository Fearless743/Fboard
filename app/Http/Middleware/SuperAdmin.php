<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use Closure;
use Illuminate\Support\Facades\Auth;

class SuperAdmin
{
    /**
     * 仅允许 id=1 的超级管理员访问。
     *
     * 插件管理（上传/安装/启用/配置/执行动作等）等价于服务器任意代码执行：
     * 插件包中的 Plugin.php 会被 require_once 并实例化，任何 is_admin=1 的
     * 普通管理员一旦能上传插件即可提权到超管同等权限。故此类写操作必须
     * 与 UserController/ConfigController 中的提权防护保持一致，限定超管。
     */
    public function handle($request, Closure $next)
    {
        /** @var \App\Models\User|null $user */
        $user = Auth::guard('sanctum')->user();

        if (!$user || (int) $user->id !== 1 || (int) $user->banned === 1) {
            return response()->json(['message' => '仅超级管理员可执行此操作'], 403);
        }

        return $next($request);
    }
}
