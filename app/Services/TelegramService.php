<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Jobs\SendTelegramJob;
use App\Models\User;
use App\Services\Plugin\HookManager;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TelegramService
{
    protected PendingRequest $http;
    protected string $apiUrl;

    public function __construct(?string $token = null)
    {
        $botToken = admin_setting('telegram_bot_token', $token);
        $this->apiUrl = "https://api.telegram.org/bot{$botToken}/";

        $this->http = Http::timeout(30)
            ->retry(3, 1000)
            ->withHeaders([
                'Accept' => 'application/json',
            ]);
    }

    public function sendMessage(int $chatId, string $text, string $parseMode = ''): void
    {
        $text = $parseMode === 'markdown' ? str_replace('_', '\_', $text) : $text;

        $this->request('sendMessage', [
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => $parseMode ?: null,
        ]);
    }

    public function approveChatJoinRequest(int $chatId, int $userId): void
    {
        $this->request('approveChatJoinRequest', [
            'chat_id' => $chatId,
            'user_id' => $userId,
        ]);
    }

    public function declineChatJoinRequest(int $chatId, int $userId): void
    {
        $this->request('declineChatJoinRequest', [
            'chat_id' => $chatId,
            'user_id' => $userId,
        ]);
    }

    public function getMe(): object
    {
        return $this->request('getMe');
    }

    /**
     * 读取 Bot 自身信息（带缓存）。
     *
     * 前端拉取 Bot 用户名只是展示用途，Bot 的 username 对同一 token 是稳定值。
     * 原先每次请求都打一次 Telegram API（timeout 30s × retry 3），网络不通时
     * 单次接口耗时可达数十秒；这里按 bot token 缓存成功结果，并用短超时快速失败。
     */
    public function getMeCached(int $ttlSeconds = 3600): object
    {
        $cacheKey = 'telegram:getMe:' . md5($this->apiUrl);

        $cached = Cache::get($cacheKey);
        if (is_array($cached) && isset($cached['username'])) {
            return (object) ['ok' => true, 'result' => (object) $cached];
        }

        // 最近失败过就快速失败，避免前端轮询把 3s 超时叠加成雪崩
        if (Cache::get($cacheKey . ':failed')) {
            throw new ApiException('Telegram 服务错误: 最近请求失败，稍后重试');
        }

        // 展示型读取不值得等 30s × 3 次重试：单独用一个短超时请求
        try {
            $response = Http::timeout(3)
                ->withHeaders(['Accept' => 'application/json'])
                ->get($this->apiUrl . 'getMe');
        } catch (\Throwable $e) {
            Cache::put($cacheKey . ':failed', 1, 60);
            throw new ApiException('Telegram 服务错误: ' . $e->getMessage());
        }

        if (!$response->successful()) {
            throw new ApiException("Telegram 服务错误: HTTP {$response->status()}");
        }

        $data = $response->object();
        if (!isset($data->ok) || !$data->ok) {
            throw new ApiException('Telegram 服务错误: ' . ($data->description ?? '无效响应'));
        }

        $result = (array) ($data->result ?? []);
        if (isset($result['username'])) {
            Cache::put($cacheKey, $result, $ttlSeconds);
        }

        return $data;
    }

    public function setWebhook(string $url, ?string $secretToken = null): object
    {
        $params = ['url' => $url];
        if ($secretToken !== null && $secretToken !== '') {
            // Telegram 会把 secret_token 放在回调的 X-Telegram-Bot-Api-Secret-Token 头中带回，
            // 凭据无需出现在 URL query（会落入代理/访问日志）。
            $params['secret_token'] = $secretToken;
        }
        return $this->request('setWebhook', $params);
    }

    /**
     * 注册 Bot 命令列表
     */
    public function registerBotCommands(): void
    {
        try {
            $commands = HookManager::filter('telegram.bot.commands', []);

            if (empty($commands)) {
                Log::warning('没有找到任何 Telegram Bot 命令');
                return;
            }

            $this->request('setMyCommands', [
                'commands' => json_encode($commands),
                'scope' => json_encode(['type' => 'default'])
            ]);

            Log::info('Telegram Bot 命令注册成功', [
                'commands_count' => count($commands),
                'commands' => $commands
            ]);

        } catch (\Exception $e) {
            Log::error('Telegram Bot 命令注册失败', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
        }
    }

    /**
     * 获取当前注册的命令列表
     */
    public function getMyCommands(): object
    {
        return $this->request('getMyCommands');
    }

    /**
     * 删除所有命令
     */
    public function deleteMyCommands(): object
    {
        return $this->request('deleteMyCommands');
    }

    public function sendMessageWithAdmin(string $message, bool $isStaff = false): void
    {
        $query = User::where('telegram_id', '!=', null);
        $query->where(
            fn($q) => $q->where('is_admin', 1)
                ->when($isStaff, fn($q) => $q->orWhere('is_staff', 1))
        );
        $users = $query->get();
        foreach ($users as $user) {
            SendTelegramJob::dispatch($user->telegram_id, $message);
        }
    }

    protected function request(string $method, array $params = []): object
    {
        try {
            $response = $this->http->get($this->apiUrl . $method, $params);

            if (!$response->successful()) {
                throw new ApiException("HTTP 请求失败: {$response->status()}");
            }

            $data = $response->object();

            if (!isset($data->ok)) {
                throw new ApiException('无效的 Telegram API 响应');
            }

            if (!$data->ok) {
                $description = $data->description ?? '未知错误';
                throw new ApiException("Telegram API 错误: {$description}");
            }

            return $data;

        } catch (\Exception $e) {
            $logParams = $params;
            if (isset($logParams['secret_token'])) {
                $logParams['secret_token'] = '[REDACTED]';
            }
            Log::error('Telegram API 请求失败', [
                'method' => $method,
                'params' => $logParams,
                'error' => $e->getMessage(),
            ]);

            throw new ApiException("Telegram 服务错误: {$e->getMessage()}");
        }
    }
}
