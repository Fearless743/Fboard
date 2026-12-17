<?php

namespace App\Support;

use App\Services\Plugin\HookManager;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class ProtocolManager
{
    protected Container $container;

    protected array $protocolClasses = [];

    protected bool $registered = false;

    protected array $pluginScanPaths = [];

    /**
     * 按类缓存的协议 flags，避免每次匹配都反射 + 实例化。
     *
     * @var array<class-string, array<int, string>>
     */
    protected array $flagsCache = [];

    /**
     * 按 flag 缓存的匹配结果（含未匹配的 null）。
     *
     * @var array<string, string|null>
     */
    protected array $flagMatchCache = [];

    public function __construct(Container $container)
    {
        $this->container = $container;
        $this->pluginScanPaths = [
            base_path('plugins-core'),
            base_path('plugins'),
        ];
    }

    public function registerAllProtocols(): self
    {
        if ($this->registered) {
            return $this;
        }

        $this->protocolClasses = [];

        $this->discoverFromPlugins();
        $this->discoverFromHook();

        $this->registered = true;

        return $this;
    }

    protected function discoverFromPlugins(): void
    {
        foreach ($this->pluginScanPaths as $pluginsDir) {
            if (!is_dir($pluginsDir)) {
                continue;
            }
            $directories = glob($pluginsDir . '/*', GLOB_ONLYDIR);
            foreach ($directories as $dir) {
                $configFile = $dir . '/config.json';
                if (!File::exists($configFile)) {
                    continue;
                }
                $config = json_decode(File::get($configFile), true);
                if (($config['type'] ?? '') !== 'protocol') {
                    continue;
                }
                $dirName = basename($dir);
                $namespace = 'Plugin\\' . Str::studly($dirName);

                $phpFiles = glob($dir . '/*.php');
                foreach ($phpFiles as $phpFile) {
                    $className = basename($phpFile, '.php');
                    if ($className === 'Plugin') {
                        continue;
                    }
                    require_once $phpFile;
                    $fqcn = $namespace . '\\' . $className;
                    if (is_subclass_of($fqcn, AbstractProtocol::class)) {
                        if (!in_array($fqcn, $this->protocolClasses, true)) {
                            $this->protocolClasses[] = $fqcn;
                        }
                    }
                }
            }
        }
    }

    protected function discoverFromHook(): void
    {
        $extraClasses = HookManager::filter('protocols.register', []);
        foreach ($extraClasses as $className) {
            if (!in_array($className, $this->protocolClasses, true)
                && class_exists($className)
                && is_subclass_of($className, AbstractProtocol::class)) {
                $this->protocolClasses[] = $className;
            }
        }
    }

    public function reset(): self
    {
        $this->registered = false;
        $this->protocolClasses = [];
        $this->flagsCache = [];
        $this->flagMatchCache = [];
        return $this;
    }

    public function getProtocolClasses(): array
    {
        if (!$this->registered) {
            $this->registerAllProtocols();
        }
        return $this->protocolClasses;
    }

    public function getAllFlags(): array
    {
        return collect($this->getProtocolClasses())
            ->map(function ($class) {
                try {
                    $reflection = new \ReflectionClass($class);
                    if (!$reflection->isInstantiable()) {
                        return [];
                    }
                    return $this->protocolFlags($class, $reflection);
                } catch (\ReflectionException $e) {
                    report($e);
                    return [];
                }
            })
            ->flatten()
            ->unique()
            ->values()
            ->all();
    }

    public function matchProtocolClassName(string $flag): ?string
    {
        // 同一个 flag 在一次请求内可能被查多次（订阅 + 客户端信息解析），
        // 每次都要反射全部协议类并实例化取 flags，代价不小。
        if (array_key_exists($flag, $this->flagMatchCache)) {
            return $this->flagMatchCache[$flag];
        }

        foreach (array_reverse($this->getProtocolClasses()) as $protocolClassString) {
            try {
                $reflection = new \ReflectionClass($protocolClassString);

                if (!$reflection->isInstantiable() || !$reflection->isSubclassOf(AbstractProtocol::class)) {
                    continue;
                }

                $flags = $this->protocolFlags($protocolClassString, $reflection);

                foreach ($flags as $f) {
                    if (stripos($flag, (string) $f) !== false) {
                        return $this->flagMatchCache[$flag] = $protocolClassString;
                    }
                }
            } catch (\ReflectionException $e) {
                report($e);
                continue;
            }
        }
        return $this->flagMatchCache[$flag] = null;
    }

    /**
     * 协议类的 flags 列表（按类缓存，避免重复反射 + 实例化）。
     *
     * @return array<int, string>
     */
    private function protocolFlags(string $protocolClassString, ?\ReflectionClass $reflection = null): array
    {
        if (isset($this->flagsCache[$protocolClassString])) {
            return $this->flagsCache[$protocolClassString];
        }

        $reflection ??= new \ReflectionClass($protocolClassString);
        $instance = $reflection->newInstanceWithoutConstructor();

        return $this->flagsCache[$protocolClassString] = (array) $instance->flags;
    }

    public function matchProtocol($flag, $user, $servers, $clientInfo = [])
    {
        $protocolClassName = $this->matchProtocolClassName($flag);
        if ($protocolClassName) {
            return $this->makeProtocolInstance($protocolClassName, [
                'user' => $user,
                'servers' => $servers,
                'clientName' => $clientInfo['name'] ?? null,
                'clientVersion' => $clientInfo['version'] ?? null,
            ]);
        }
        return null;
    }

    protected function makeProtocolInstance($class, array $parameters)
    {
        return $this->container->make($class, $parameters);
    }
}
