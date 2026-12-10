<?php

namespace App\Console\Commands;

use App\Services\Plugin\PhpWorkerDispatcher;
use Illuminate\Console\Command;

class PhpPluginWorkerCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'fboard:php-worker';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'PHP 插件 worker：STDIN 逐行读 JSON 请求，STDOUT 逐行写 JSON 响应';

    // subscribe.render 的 params 含全部可见服务器（每节点约 0.4–1.5KB）、模板（约 71KB 起）与全量 settings，
    // 两千节点即数 MB，故上限放宽到 16MiB 仍保留防失控兜底；超限语义不变：回 bad_json 且不退出、整行丢弃至换行。
    private const MAX_LINE_BYTES = 16 * 1024 * 1024;

    private bool $shouldStop = false;

    private string $inBuffer = '';

    public function handle(): int
    {
        set_time_limit(0);
        ignore_user_abort(true);

        $in = defined('STDIN') ? STDIN : fopen('php://stdin', 'r');
        $out = defined('STDOUT') ? STDOUT : fopen('php://stdout', 'w');
        $err = defined('STDERR') ? STDERR : fopen('php://stderr', 'w');

        $this->shouldStop = false;
        $this->inBuffer = '';
        stream_set_blocking($in, false);

        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
        }
        if (function_exists('pcntl_signal') && extension_loaded('pcntl')) {
            // handler 只置标志：阻塞读由 readLine 的非阻塞轮询检测标志后走正常返回退出 0
            $handler = function () {
                $this->shouldStop = true;
            };
            pcntl_signal(SIGTERM, $handler);
            pcntl_signal(SIGINT, $handler);
        }

        $dispatcher = null;
        if (class_exists(PhpWorkerDispatcher::class)) {
            try {
                $dispatcher = app(PhpWorkerDispatcher::class);
            } catch (\Throwable $e) {
                $this->writeStderr($err, 'failed to resolve PhpWorkerDispatcher: ' . $e->getMessage());
            }
        }

        while (true) {
            $tooLarge = false;
            $eof = false;
            $stopped = false;
            $line = $this->readLine($in, $tooLarge, $eof, $stopped);

            if ($stopped) {
                break;
            }
            if ($line === null && !$tooLarge) {
                break;
            }
            if ($tooLarge) {
                $this->writeError($out, null, 'bad_json', 'request line too large');
                if ($eof) {
                    break;
                }
                continue;
            }

            if (trim((string) $line) === '') {
                continue;
            }

            $decoded = json_decode((string) $line, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
                $message = json_last_error() !== JSON_ERROR_NONE
                    ? 'invalid JSON: ' . json_last_error_msg()
                    : 'request must be a JSON object';
                $this->writeError($out, null, 'bad_json', $message);
                continue;
            }

            $id = $decoded['id'] ?? null;
            $method = $decoded['method'] ?? null;
            if (!is_string($method) || $method === '') {
                $this->writeError($out, $id, 'bad_request', 'missing or invalid method');
                continue;
            }

            if ($method === 'shutdown') {
                $this->writeResponse($out, ['id' => $id, 'ok' => true, 'result' => null]);
                return self::SUCCESS;
            }

            $code = $decoded['code'] ?? null;
            if ($code !== null && !is_string($code)) {
                $this->writeError($out, $id, 'bad_request', 'invalid code');
                continue;
            }

            $config = $decoded['config'] ?? [];
            if (!is_array($config)) {
                $this->writeError($out, $id, 'bad_request', 'invalid config');
                continue;
            }

            $params = $decoded['params'] ?? null;

            try {
                $result = $this->dispatchRequest($dispatcher, $code, $method, $params, $config);
                $this->writeResponse($out, ['id' => $id, 'ok' => true, 'result' => $result]);
            } catch (\Throwable $e) {
                $this->writeStderr($err, sprintf(
                    'dispatch failed id=%s method=%s: %s',
                    var_export($id, true),
                    $method,
                    $e->getMessage()
                ));
                $errorCode = $e instanceof \InvalidArgumentException ? 'bad_request' : 'internal_error';
                $this->writeError($out, $id, $errorCode, $e->getMessage() !== '' ? $e->getMessage() : $e::class);
            }
        }

        return self::SUCCESS;
    }

    private function dispatchRequest(?PhpWorkerDispatcher $dispatcher, ?string $code, string $method, mixed $params, array $config): mixed
    {
        if ($dispatcher !== null) {
            return $dispatcher->dispatch($code, $method, $params, $config);
        }
        // shortcut: Z02 dispatcher 可能尚未合入；仅在类不存在时回 ping 冒烟，合入后自动走上方分支
        if ($method === 'ping') {
            return 'pong';
        }
        throw new \RuntimeException('PhpWorkerDispatcher is not available');
    }

    /**
     * @param resource $in
     */
    private function readLine($in, bool &$tooLarge, bool &$eof, bool &$stopped): ?string
    {
        $tooLarge = false;
        $eof = false;
        $stopped = false;
        $parts = [];
        $lineLen = 0;

        while (true) {
            if ($this->shouldStop) {
                $stopped = true;
                return null;
            }
            if (function_exists('pcntl_signal_dispatch')) {
                pcntl_signal_dispatch();
            }
            if ($this->shouldStop) {
                $stopped = true;
                return null;
            }

            $pos = strpos($this->inBuffer, "\n");
            if ($pos !== false) {
                $segment = substr($this->inBuffer, 0, $pos + 1);
                $this->inBuffer = substr($this->inBuffer, $pos + 1);
                if (!$tooLarge) {
                    $parts[] = $segment;
                    $lineLen += strlen($segment);
                    if ($lineLen > self::MAX_LINE_BYTES) {
                        $tooLarge = true;
                        $parts = [];
                    }
                }
                return $tooLarge ? '' : implode('', $parts);
            }

            if ($this->inBuffer !== '') {
                if (!$tooLarge) {
                    $parts[] = $this->inBuffer;
                    $lineLen += strlen($this->inBuffer);
                    if ($lineLen > self::MAX_LINE_BYTES) {
                        $tooLarge = true;
                        $parts = [];
                    }
                }
                $this->inBuffer = '';
                continue;
            }

            $read = [$in];
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, 0, 200000);
            if ($ready === false || $ready === 0) {
                continue;
            }

            $chunk = fread($in, 65536);
            if ($chunk === false || $chunk === '') {
                if (feof($in)) {
                    $eof = true;
                    if ($this->inBuffer !== '') {
                        if (!$tooLarge) {
                            $parts[] = $this->inBuffer;
                            $lineLen += strlen($this->inBuffer);
                            if ($lineLen > self::MAX_LINE_BYTES) {
                                $tooLarge = true;
                                $parts = [];
                            }
                        }
                        $this->inBuffer = '';
                    }
                    break;
                }
                continue;
            }
            $this->inBuffer .= $chunk;
        }

        if ($parts === [] && !$tooLarge) {
            return null;
        }

        return $tooLarge ? '' : implode('', $parts);
    }

    /**
     * @param resource $out
     */
    private function writeResponse($out, array $payload): void
    {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            $json = json_encode([
                'id' => $payload['id'] ?? null,
                'ok' => false,
                'error' => ['code' => 'internal_error', 'message' => 'failed to encode response'],
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        fwrite($out, ($json === false ? '{}' : $json) . "\n");
        fflush($out);
    }

    /**
     * @param resource $out
     */
    private function writeError($out, mixed $id, string $code, string $message): void
    {
        $this->writeResponse($out, [
            'id' => $id,
            'ok' => false,
            'error' => ['code' => $code, 'message' => $message],
        ]);
    }

    /**
     * @param resource $err
     */
    private function writeStderr($err, string $message): void
    {
        fwrite($err, "[fboard:php-worker] {$message}\n");
        fflush($err);
    }
}
