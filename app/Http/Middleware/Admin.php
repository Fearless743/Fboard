<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use Illuminate\Support\Facades\Auth;
use Closure;
use App\Models\User;

class Admin
{
    /**
     * Handle an incoming request.
     *
     * @param \Illuminate\Http\Request $request
     * @param \Closure $next
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        /** @var User|null $user */
        $user = Auth::guard('sanctum')->user();

        // 未登录/token 失效 → 401，前端据此提示过期并回退登录页；
        // 已登录但非管理员/被封禁 → 403，仅禁止访问不触发登出回退。
        if (!$user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        if (!$user->is_admin || (int) $user->banned === 1) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        return $next($request);
    }
}
