<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class EnsureTransactionState
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // 只回滚本次请求内新增的事务层级：测试用 RefreshDatabase 会在请求外
        // 预置一层事务，直接 rollback 到 0 会破坏测试隔离；Octane 下则能清掉
        // 因异常未闭合的事务，防止状态泄漏到下一个请求。
        $entryLevel = DB::transactionLevel();
        try {
            return $next($request);
        } finally {
            while (DB::transactionLevel() > $entryLevel) {
                DB::rollBack();
            }
        }
    }
}
