<?php

namespace App\Services\Plugin;

use App\Contracts\PaymentInterface;
use App\Support\AbstractProtocol;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * PHP 插件 Worker 分发器（Rust 池 stdio 协议的 PHP 侧入口）。
 *
 * 每条 method 的核心入口对照：
 * - ping: 本地响应 "pong"，无核心调用。
 * - hook.filter → HookManager::filter（app/Services/Plugin/HookManager.php:131）
 * - hook.action → HookManager::call（app/Services/Plugin/HookManager.php:106），核心返回 void，本类回传 args
 * - payment.pay / payment.notify / payment.form
 *     → 已启用支付插件实例的 PaymentInterface::pay / notify / form
 *       （app/Contracts/PaymentInterface.php:7-9；定位路径同 PaymentService::__construct
 *       的 getEnabledPaymentPlugins + getPluginCode 比对，app/Services/PaymentService.php:59-66；
 *       参数形状同 PaymentService::pay / notify / form，app/Services/PaymentService.php:73-125）
 * - subscribe.render → AbstractProtocol 子类实例 handle()
 *     （ProtocolManager 按插件目录发现协议类，app/Support/ProtocolManager.php:45-80；
 *      实例化与 handle 调用同 ClientController::doSubscribe，app/Http/Controllers/V1/Client/ClientController.php:70-78）
 * - action.execute → HookManager::filter('plugin.action.execute.{code}.{action}', [], params)
 *     （执行入口同 PluginController::executeAction，app/Http/Controllers/V2/Admin/PluginController.php:425-429；
 *      handler 注册见 AbstractPlugin::registerAction，app/Services/Plugin/AbstractPlugin.php:212。
 *      PluginManager 无 action 入口，故走此既有 HookManager 路径。）
 *
 * 全部异常向上抛由命令层转结构化错误；返回值经 normalize 保证可 json_encode（Collection/Arrayable 转 array）。
 * params 形状对齐 Rust 侧调用方（Fboard-rust rust/src/plugin/mod.rs 的 payment_pay/payment_notify/payment_form/render_subscription/execute_action）：
 * payment.pay 为 {config, order}、payment.notify 为 {config, params, raw_body, headers}（PHP 接口只取 params），
 * subscribe.render 为 {user, servers, flag, client{name,version}, ...}。
 */
class PhpWorkerDispatcher
{
    /** @var array<int, array{plugin: AbstractPlugin, config: array}> 插件实例 → initialize 后 DB 配置基线（进程级快照） */
    private static array $configBaselines = [];

    private ?PluginManager $pluginManager = null;

    public function __construct(?PluginManager $pluginManager = null)
    {
        $this->pluginManager = $pluginManager;
    }

    public function dispatch(?string $code, string $method, mixed $params, array $config): mixed
    {
        $result = match ($method) {
            'ping' => 'pong',
            'hook.filter' => $this->hookFilter($code, $params),
            'hook.action' => $this->hookAction($code, $params),
            'payment.pay' => $this->paymentPay($code, $params, $config),
            'payment.notify' => $this->paymentNotify($code, $params, $config),
            'payment.form' => $this->paymentForm($code, $params, $config),
            'subscribe.render' => $this->subscribeRender($code, $params, $config),
            'action.execute' => $this->actionExecute($code, $params, $config),
            default => throw new \InvalidArgumentException('unknown method: ' . $method),
        };

        return $this->normalize($result);
    }

    private function pluginManager(): PluginManager
    {
        // 进程级缓存同一实例：initializeEnabledPlugins 靠实例标记防重复 boot，避免常驻 worker 内 hook 重复注册。
        return $this->pluginManager ??= app(PluginManager::class);
    }

    /** @param mixed $params 期望 {hook, value, args}；code=null 为聚合全局触发，非空时仅校验该插件已启用（核心无按插件隔离的 filter 入口） */
    private function hookFilter(?string $code, mixed $params): array
    {
        $this->ensurePluginsInitialized($code);

        $hook = $this->requireHook($params);
        $value = is_array($params) && array_key_exists('value', $params) ? $params['value'] : null;
        $args = is_array($params) && array_key_exists('args', $params) ? $params['args'] : [];
        $args = is_array($args) ? array_values($args) : [$args];

        return ['value' => HookManager::filter($hook, $value, ...$args)];
    }

    /** @param mixed $params 期望 {hook, args}；HookManager::call 返回 void，回传 args 本身 */
    private function hookAction(?string $code, mixed $params): mixed
    {
        $this->ensurePluginsInitialized($code);

        $hook = $this->requireHook($params);
        $args = is_array($params) && array_key_exists('args', $params) ? $params['args'] : null;

        HookManager::call($hook, $args);

        return $args;
    }

    /** PaymentInterface::pay($order)；order 取 params.order 或平铺 params（形状见类注释） */
    private function paymentPay(?string $code, mixed $params, array $config): mixed
    {
        $plugin = $this->paymentPlugin($code, $params, $config);
        $order = is_array($params) && array_key_exists('order', $params) ? $params['order'] : $params;

        return $plugin->pay($order);
    }

    /** PaymentInterface::notify($params)；取 params.params，Rust 包装层多余键（config/raw_body/headers）不透传给插件 */
    private function paymentNotify(?string $code, mixed $params, array $config): mixed
    {
        $plugin = $this->paymentPlugin($code, $params, $config);

        $notifyParams = is_array($params) && array_key_exists('params', $params) ? $params['params'] : $params;
        if (is_array($notifyParams) && !is_array($params['params'] ?? null)) {
            unset($notifyParams['config'], $notifyParams['raw_body'], $notifyParams['headers']);
        }

        return $plugin->notify($notifyParams);
    }

    /** PaymentInterface::form() 无参 */
    private function paymentForm(?string $code, mixed $params, array $config): mixed
    {
        $plugin = $this->paymentPlugin($code, $params, $config);

        return $plugin->form();
    }

    /**
     * 输出（协议）插件渲染：按 code 在 ProtocolManager 已发现类中定位 AbstractProtocol 子类
     * （命名空间段归一化比对，兼容 singbox/sing_box、clash_meta 等 Rust code 写法），
     * 以 ClientController 同款容器参数实例化后调用 handle()，结果归一为 ["body" => ...]。
     */
    private function subscribeRender(?string $code, mixed $params, array $config): array
    {
        if ($code === null || $code === '') {
            throw new \RuntimeException('subscribe.render requires plugin code');
        }

        $params = is_array($params) ? $params : [];
        $class = $this->protocolClassFor($code);
        if ($class === null) {
            throw new \RuntimeException('output plugin not found: ' . $code);
        }

        $client = is_array($params['client'] ?? null) ? $params['client'] : [];
        $instance = app()->make($class, [
            'user' => $this->normalize($params['user'] ?? []),
            'servers' => $this->normalize($params['servers'] ?? []),
            'clientName' => $client['name'] ?? ($params['clientName'] ?? null),
            'clientVersion' => $client['version'] ?? ($params['clientVersion'] ?? null),
            'userAgent' => $params['flag'] ?? ($params['userAgent'] ?? ($client['flag'] ?? null)),
        ]);

        $result = $instance->handle();

        if ($result instanceof SymfonyResponse) {
            $out = ['body' => (string) ($result->getContent() ?: '')];
            $contentType = $result->headers->get('content-type');
            if (is_string($contentType) && $contentType !== '') {
                $out['content_type'] = $contentType;
            }
            return $out;
        }
        if (is_string($result)) {
            return ['body' => $result];
        }
        if ($result === null) {
            return ['body' => ''];
        }

        return ['body' => (string) json_encode($this->normalize($result))];
    }

    /** params {action, params}；映射同 PluginController::executeAction 的 HookManager filter 路径 */
    private function actionExecute(?string $code, mixed $params, array $config): mixed
    {
        if ($code === null || $code === '') {
            throw new \RuntimeException('action.execute requires plugin code');
        }
        $action = is_array($params) ? ($params['action'] ?? null) : null;
        if (!is_string($action) || $action === '') {
            throw new \InvalidArgumentException('action.execute requires action');
        }

        $plugin = $this->findEnabledPlugin($code);
        if ($plugin === null) {
            throw new \RuntimeException('plugin not found or not enabled: ' . $code);
        }
        $this->applyConfig($plugin, $config, $params);

        $actionParams = is_array($params) && array_key_exists('params', $params) ? $params['params'] : [];

        return HookManager::filter(
            'plugin.action.execute.' . $plugin->getPluginCode() . '.' . $action,
            [],
            $actionParams
        );
    }

    /** 定位已启用支付插件并校验实现 PaymentInterface，配置以请求 config（叠加 params.config）覆盖注入 */
    private function paymentPlugin(?string $code, mixed $params, array $config): PaymentInterface
    {
        if ($code === null || $code === '') {
            throw new \RuntimeException('payment method requires plugin code');
        }

        foreach ($this->pluginManager()->getEnabledPaymentPlugins() as $plugin) {
            if (strcasecmp($plugin->getPluginCode(), $code) === 0) {
                if (!$plugin instanceof PaymentInterface) {
                    throw new \RuntimeException('plugin does not implement PaymentInterface: ' . $code);
                }
                $this->applyConfig($plugin, $config, $params);
                return $plugin;
            }
        }

        throw new \RuntimeException('payment plugin not found or not enabled: ' . $code);
    }

    private function findEnabledPlugin(string $code): ?AbstractPlugin
    {
        foreach ($this->pluginManager()->getEnabledPlugins() as $plugin) {
            if (strcasecmp($plugin->getPluginCode(), $code) === 0) {
                return $plugin;
            }
        }

        return null;
    }

    /** hook.* 前置：boot 全部已启用插件以注册其 listen/filter；code 非空时校验该插件存在且已启用 */
    private function ensurePluginsInitialized(?string $code): void
    {
        $enabled = $this->pluginManager()->getEnabledPlugins();
        if ($code === null || $code === '') {
            return;
        }
        foreach ($enabled as $plugin) {
            if (strcasecmp($plugin->getPluginCode(), $code) === 0) {
                return;
            }
        }
        throw new \RuntimeException('plugin not found or not enabled: ' . $code);
    }

    private function requireHook(mixed $params): string
    {
        $hook = is_array($params) ? ($params['hook'] ?? null) : null;
        if (!is_string($hook) || $hook === '') {
            throw new \InvalidArgumentException('hook name required');
        }

        return $hook;
    }

    /**
     * 每请求独立合并配置：以基线（initialize 注入的 DB 配置）为底，叠加 params.config 与请求 config 后整表 setConfig。
     * 基线在插件实例进程内首次 applyConfig 前快照（静态表，跨 Dispatcher 实例有效），
     * 避免常驻 worker 内向已变异的单例配置累积合并导致上请求配置残留泄漏（含密钥键）；
     * 两者皆空时整表恢复基线。
     */
    private function applyConfig(AbstractPlugin $plugin, array $config, mixed $params): void
    {
        $id = spl_object_id($plugin);
        if (!isset(self::$configBaselines[$id]) || self::$configBaselines[$id]['plugin'] !== $plugin) {
            $this->pluginManager()->initializeEnabledPlugins();
            self::$configBaselines[$id] = [
                'plugin' => $plugin,
                'config' => $plugin->getConfig() ?: [],
            ];
        }

        $extra = is_array($params) && is_array($params['config'] ?? null) ? $params['config'] : [];
        $plugin->setConfig(array_merge(self::$configBaselines[$id]['config'], $extra, $config));
    }

    private function protocolClassFor(string $code): ?string
    {
        $normalize = static fn (string $s): string => str_replace(['_', '-'], '', strtolower($s));
        $target = $normalize($code);

        foreach (app('protocols.manager')->getProtocolClasses() as $class) {
            $segments = explode('\\', $class);
            if (!isset($segments[1]) || $normalize($segments[1]) !== $target) {
                continue;
            }
            if (!is_subclass_of($class, AbstractProtocol::class)) {
                continue;
            }
            if (!(new \ReflectionClass($class))->isInstantiable()) {
                continue;
            }
            return $class;
        }

        return null;
    }

    /** 递归将 Collection/Arrayable 转 array，保证返回值可 json_encode */
    private function normalize(mixed $value): mixed
    {
        if ($value instanceof Collection) {
            $value = $value->all();
        } elseif ($value instanceof Arrayable) {
            $value = $value->toArray();
        }
        if (is_array($value)) {
            return array_map(fn ($v) => $this->normalize($v), $value);
        }

        return $value;
    }
}
