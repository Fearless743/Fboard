<?php

namespace Tests\Unit\Middleware;

use App\Http\Middleware\Admin;
use App\Models\User;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * 未登录访问管理端 API 应返回 401（前端据此提示登录过期并回退登录页），
 * 已登录但非管理员返回 403（权限不足，不登出）。
 */
class AdminUnauthenticatedAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_middleware_returns_401_when_unauthenticated(): void
    {
        Auth::guard('sanctum')->forgetUser();

        $mw = new Admin();
        $request = Request::create('/api/v2/secure/user/fetch', 'GET');

        $response = $mw->handle($request, fn () => response()->json(['ok' => true]));

        $this->assertSame(401, $response->getStatusCode(), '未登录应返回 401');
    }

    public function test_admin_middleware_returns_403_for_non_admin_user(): void
    {
        $user = new User();
        $user->forceFill([
            'email' => 'plain-' . Helper::guid() . '@example.com',
            'password' => password_hash('p', PASSWORD_DEFAULT),
            'uuid' => Helper::guid(true),
            'token' => Helper::guid(),
            'is_admin' => 0,
            'banned' => 0,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        $user->save();

        Auth::guard('sanctum')->setUser($user);

        $mw = new Admin();
        $request = Request::create('/api/v2/secure/user/fetch', 'GET');

        $response = $mw->handle($request, fn () => response()->json(['ok' => true]));

        $this->assertSame(403, $response->getStatusCode(), '非管理员应返回 403');
    }
}
