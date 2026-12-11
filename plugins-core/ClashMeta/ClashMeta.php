<?php

namespace Plugin\ClashMeta;

use App\Support\AbstractProtocol;
use App\Support\SudokuKey;
use App\Utils\Helper;
use Illuminate\Support\Facades\File;
use Symfony\Component\Yaml\Yaml;
use Plugin\CoreProtocols\ProtocolTypes;

class ClashMeta extends AbstractProtocol
{
    public $flags = ['meta', 'verge', 'flclash', 'nekobox', 'clashmetaforandroid'];
    const CUSTOM_TEMPLATE_FILE = 'resources/rules/custom.clashmeta.yaml';
    const CUSTOM_CLASH_TEMPLATE_FILE = 'resources/rules/custom.clash.yaml';
    const DEFAULT_TEMPLATE_FILE = 'resources/rules/default.clash.yaml';
    public $allowedProtocols = [
        ProtocolTypes::SHADOWSOCKS,
        ProtocolTypes::VMESS,
        ProtocolTypes::TROJAN,
        ProtocolTypes::VLESS,
        ProtocolTypes::HYSTERIA,
        ProtocolTypes::TUIC,
        ProtocolTypes::ANYTLS,
        ProtocolTypes::SOCKS,
        ProtocolTypes::HTTP,
        ProtocolTypes::MIERU,
        ProtocolTypes::SHADOWQUIC,
        ProtocolTypes::SUDOKU,
        ProtocolTypes::TRUSTTUNNEL,
        ProtocolTypes::MASQUE,
        ProtocolTypes::SNELL,
    ];

    protected $protocolRequirements = [
        '*.vless.protocol_settings.network' => [
            'whitelist' => [
                'tcp' => '0.0.0',
                'ws' => '0.0.0',
                'grpc' => '0.0.0',
                'http' => '0.0.0',
                'h2' => '0.0.0',
                'httpupgrade' => '0.0.0',
                'xhttp' => '0.0.0',
            ],
            'strict' => true,
        ],
        '*.vmess.protocol_settings.network' => [
            'whitelist' => [
                'tcp' => '0.0.0',
                'ws' => '0.0.0',
                'grpc' => '0.0.0',
                'http' => '0.0.0',
                'h2' => '0.0.0',
                'httpupgrade' => '0.0.0',
            ],
            'strict' => true,
        ],
        '*.trojan.protocol_settings.network' => [
            'whitelist' => [
                'tcp' => '0.0.0',
                'ws' => '0.0.0',
                'grpc' => '0.0.0',
                'h2' => '0.0.0',
                'httpupgrade' => '0.0.0',
                'xhttp' => '0.0.0',
            ],
            'strict' => true,
        ],
        'nekobox.hysteria.protocol_settings.version' => [
            1 => '0.0.0',
            2 => '1.2.7',
        ],
        'clashmetaforandroid.hysteria.protocol_settings.version' => [
            2 => '2.9.0',
        ],
        'nekoray.hysteria.protocol_settings.version' => [
            2 => '3.24',
        ],
        'verge.hysteria.protocol_settings.version' => [
            2 => '1.3.8',
        ],
        'ClashX Meta.hysteria.protocol_settings.version' => [
            2 => '1.3.5',
        ],
        'flclash.hysteria.protocol_settings.version' => [
            2 => '0.8.0',
        ],
        'meta.vmess.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'meta.vless.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'meta.trojan.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'meta.anytls.protocol_settings.tls.ech.enabled' => [
            1 => '1.19.9',
        ],
        'verge.vmess.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'verge.vless.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'verge.trojan.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'verge.anytls.protocol_settings.tls.ech.enabled' => [
            1 => '1.19.9',
        ],
        'flclash.vmess.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'flclash.vless.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'flclash.trojan.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'flclash.anytls.protocol_settings.tls.ech.enabled' => [
            1 => '1.19.9',
        ],
        'nekobox.vmess.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'nekobox.vless.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'nekobox.trojan.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'nekobox.anytls.protocol_settings.tls.ech.enabled' => [
            1 => '1.19.9',
        ],
        'clashmetaforandroid.vmess.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'clashmetaforandroid.vless.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'clashmetaforandroid.trojan.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'clashmetaforandroid.anytls.protocol_settings.tls.ech.enabled' => [
            1 => '1.19.9',
        ],
    ];

    public function handle()
    {
        $servers = $this->servers;
        $user = $this->user;
        $appName = admin_setting('app_name', 'Fboard');

        $template = subscribe_template('clashmeta');

        $config = Yaml::parse($template);
        $proxy = [];
        $proxies = [];

        foreach ($servers as $item) {
            if ($item['type'] === ProtocolTypes::SHADOWSOCKS) {
                array_push($proxy, self::buildShadowsocks($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === ProtocolTypes::VMESS) {
                array_push($proxy, self::buildVmess($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === ProtocolTypes::TROJAN) {
                array_push($proxy, self::buildTrojan($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === ProtocolTypes::VLESS) {
                array_push($proxy, self::buildVless($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === ProtocolTypes::HYSTERIA) {
                array_push($proxy, self::buildHysteria($item['password'], $item, $user));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === ProtocolTypes::TUIC) {
                array_push($proxy, self::buildTuic($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === ProtocolTypes::ANYTLS) {
                array_push($proxy, self::buildAnyTLS($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === ProtocolTypes::SOCKS) {
                array_push($proxy, self::buildSocks5($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === ProtocolTypes::HTTP) {
                array_push($proxy, self::buildHttp($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === ProtocolTypes::MIERU) {
                array_push($proxy, self::buildMieru($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === ProtocolTypes::SHADOWQUIC) {
                array_push($proxy, self::buildShadowQUIC($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === ProtocolTypes::SUDOKU) {
                array_push($proxy, self::buildSudoku($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === ProtocolTypes::TRUSTTUNNEL) {
                array_push($proxy, self::buildTrustTunnel($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === ProtocolTypes::SNELL) {
                array_push($proxy, self::buildSnell($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === ProtocolTypes::MASQUE) {
                // usque 模式：mihomo masque（ECDSA 设备密钥 + 静态 IP）。
                // 与 sing-box CONNECT-IP 不兼容的客户端请勿混用同一节点。
                $masque = $this->buildMasque($item);
                if (is_array($masque)) {
                    array_push($proxy, $masque);
                    array_push($proxies, $item['name']);
                }
            }
        }

        $config['proxies'] = array_merge($config['proxies'] ? $config['proxies'] : [], $proxy);
        foreach ($config['proxy-groups'] as $k => $v) {
            if (!is_array($config['proxy-groups'][$k]['proxies']))
                $config['proxy-groups'][$k]['proxies'] = [];
            $isFilter = false;
            foreach ($config['proxy-groups'][$k]['proxies'] as $src) {
                foreach ($proxies as $dst) {
                    if (!$this->isRegex($src))
                        continue;
                    $isFilter = true;
                    $config['proxy-groups'][$k]['proxies'] = array_values(array_diff($config['proxy-groups'][$k]['proxies'], [$src]));
                    if ($this->isMatch($src, $dst)) {
                        array_push($config['proxy-groups'][$k]['proxies'], $dst);
                    }
                }
                if ($isFilter)
                    continue;
            }
            if ($isFilter)
                continue;
            $config['proxy-groups'][$k]['proxies'] = array_merge($config['proxy-groups'][$k]['proxies'], $proxies);
        }
        $config['proxy-groups'] = array_filter($config['proxy-groups'], function ($group) {
            return $group['proxies'];
        });
        $config['proxy-groups'] = array_values($config['proxy-groups']);
        $config = $this->buildRules($config);

        $yaml = Yaml::dump($config, 2, 4, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE);
        $yaml = str_replace('$app_name', admin_setting('app_name', 'Fboard'), $yaml);
        return response($yaml)
            ->header('content-type', 'text/yaml')
            ->header('subscription-userinfo', "upload={$user['u']}; download={$user['d']}; total={$user['transfer_enable']}; expire={$user['expired_at']}")
            ->header('profile-update-interval', '24')
            ->header('content-disposition', 'attachment;filename*=UTF-8\'\'' . rawurlencode($appName));
    }

    /**
     * Build the rules for Clash.
     */
    public function buildRules($config)
    {
        // Force the current subscription domain to be a direct rule
        $subsDomain = request()->header('Host');
        if ($subsDomain) {
            array_unshift($config['rules'], "DOMAIN,{$subsDomain},DIRECT");
        }
        return $config;
    }

    public static function buildShadowsocks($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $array = [];
        $array['name'] = $server['name'];
        $array['type'] = 'ss';
        $array['server'] = $server['host'];
        $array['port'] = $server['port'];
        $array['cipher'] = data_get($server['protocol_settings'], 'cipher');
        $array['password'] = data_get($server, 'password', $password);
        $array['udp'] = true;
        if (data_get($protocol_settings, 'plugin') && data_get($protocol_settings, 'plugin_opts')) {
            $plugin = data_get($protocol_settings, 'plugin');
            $pluginOpts = data_get($protocol_settings, 'plugin_opts', '');
            $array['plugin'] = $plugin;

            // 解析插件选项
            $parsedOpts = collect(explode(';', $pluginOpts))
                ->filter()
                ->mapWithKeys(function ($pair) {
                    if (!str_contains($pair, '=')) {
                        return [trim($pair) => true];
                    }
                    [$key, $value] = explode('=', $pair, 2);
                    return [trim($key) => trim($value)];
                })
                ->all();

            // 根据插件类型进行字段映射
            switch ($plugin) {
                case 'obfs':
                case 'obfs-local':
                    $array['plugin'] = 'obfs';
                    $array['plugin-opts'] = array_filter([
                        'mode' => $parsedOpts['obfs'] ?? ($parsedOpts['mode'] ?? 'http'),
                        'host' => $parsedOpts['obfs-host'] ?? ($parsedOpts['host'] ?? 'www.bing.com'),
                    ]);
                    break;

                case 'v2ray-plugin':
                    $array['plugin-opts'] = array_filter([
                        'mode' => $parsedOpts['mode'] ?? 'websocket',
                        'tls' => isset($parsedOpts['tls']) || isset($parsedOpts['server']),
                        'host' => $parsedOpts['host'] ?? null,
                        'path' => $parsedOpts['path'] ?? '/',
                        'mux' => isset($parsedOpts['mux']) ? true : null,
                        'headers' => isset($parsedOpts['host']) ? ['Host' => $parsedOpts['host']] : null
                    ], fn($v) => $v !== null);
                    break;

                case 'shadow-tls':
                    $array['plugin-opts'] = array_filter([
                        'host' => $parsedOpts['host'] ?? null,
                        'password' => $parsedOpts['password'] ?? null,
                        'version' => isset($parsedOpts['version']) ? (int) $parsedOpts['version'] : 2
                    ], fn($v) => $v !== null);
                    break;

                case 'restls':
                    $array['plugin-opts'] = array_filter([
                        'host' => $parsedOpts['host'] ?? null,
                        'password' => $parsedOpts['password'] ?? null,
                        'restls-script' => $parsedOpts['restls-script'] ?? '123'
                    ], fn($v) => $v !== null);
                    break;

                default:
                    $array['plugin-opts'] = $parsedOpts;
            }
        }
        return $array;
    }

    public static function buildVmess($uuid, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'name' => $server['name'],
            'type' => 'vmess',
            'server' => $server['host'],
            'port' => $server['port'],
            'uuid' => $uuid,
            'alterId' => 0,
            'cipher' => 'auto',
            'udp' => true
        ];

        if (data_get($protocol_settings, 'tls')) {
            $array['tls'] = (bool) data_get($protocol_settings, 'tls');
            $array['skip-cert-verify'] = (bool) data_get($protocol_settings, 'tls_settings.allow_insecure', false);
            $array['servername'] = data_get($protocol_settings, 'tls_settings.server_name');
            if ($alpn = data_get($protocol_settings, 'tls_settings.client_alpn', data_get($protocol_settings, 'tls_settings.alpn'))) {
                $array['alpn'] = is_array($alpn) ? array_values($alpn) : [$alpn];
            }
            self::appendEch($array, data_get($protocol_settings, 'tls_settings.ech'));
        }

        self::appendUtls($array, $protocol_settings);
        self::appendMultiplex($array, $protocol_settings);

        switch (data_get($protocol_settings, 'network')) {
            case 'tcp':
                $headerType = data_get($protocol_settings, 'network_settings.header.type', 'none');
                $array['network'] = ($headerType === 'http') ? 'http' : 'tcp';
                if ($headerType === 'http') {
                    if (
                        $httpOpts = array_filter([
                            'headers' => data_get($protocol_settings, 'network_settings.header.request.headers'),
                            'path' => data_get($protocol_settings, 'network_settings.header.request.path', ['/'])
                        ])
                    ) {
                        $array['http-opts'] = $httpOpts;
                    }
                }
                break;
            case 'ws':
                $array['network'] = 'ws';
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $array['ws-opts']['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.headers.Host'))
                    $array['ws-opts']['headers'] = ['Host' => $host];
                break;
            case 'grpc':
                $array['network'] = 'grpc';
                if ($serviceName = data_get($protocol_settings, 'network_settings.serviceName'))
                    $array['grpc-opts']['grpc-service-name'] = $serviceName;
                break;
            case 'h2':
                $array['network'] = 'h2';
                $array['h2-opts'] = [];
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $array['h2-opts']['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.host'))
                    $array['h2-opts']['host'] = is_array($host) ? $host : [$host];
                break;
            case 'httpupgrade':
                $array['network'] = 'ws';
                $array['ws-opts'] = ['v2ray-http-upgrade' => true];
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $array['ws-opts']['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.host'))
                    $array['ws-opts']['headers'] = ['Host' => $host];
                break;
            default:
                break;
        }

        return $array;
    }

    public static function buildVless($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'name' => $server['name'],
            'type' => 'vless',
            'server' => $server['host'],
            'port' => $server['port'],
            'uuid' => $password,
            'alterId' => 0,
            'cipher' => 'auto',
            'udp' => true,
            'flow' => data_get($protocol_settings, 'flow'),
            'encryption' => match (data_get($protocol_settings, 'encryption.enabled')) {
                true => data_get($protocol_settings, 'encryption.encryption', 'none'),
                default => 'none'
            },
            'tls' => false
        ];

        switch (data_get($protocol_settings, 'tls')) {
            case 1:
                $array['tls'] = true;
                $array['skip-cert-verify'] = (bool) data_get($protocol_settings, 'tls_settings.allow_insecure', false);
                if ($serverName = data_get($protocol_settings, 'tls_settings.server_name')) {
                    $array['servername'] = $serverName;
                }
                if ($alpn = data_get($protocol_settings, 'tls_settings.client_alpn', data_get($protocol_settings, 'tls_settings.alpn'))) {
                    $array['alpn'] = is_array($alpn) ? array_values($alpn) : [$alpn];
                }
                self::appendEch($array, data_get($protocol_settings, 'tls_settings.ech'));
                self::appendUtls($array, $protocol_settings);
                break;
            case 2:
                $array['tls'] = true;
                $array['skip-cert-verify'] = (bool) data_get($protocol_settings, 'reality_settings.allow_insecure', false);
                $array['servername'] = data_get($protocol_settings, 'reality_settings.server_name');
                $array['reality-opts'] = [
                    'public-key' => data_get($protocol_settings, 'reality_settings.public_key'),
                    'short-id' => data_get($protocol_settings, 'reality_settings.short_id')
                ];
                self::appendMlkem($array, $server);
                self::appendEch($array, data_get($protocol_settings, 'reality_settings.ech'));
                self::appendUtls($array, $protocol_settings);
                break;
            default:
                break;
        }

        switch (data_get($protocol_settings, 'network')) {
            case 'tcp':
                $array['network'] = 'tcp';
                $headerType = data_get($protocol_settings, 'network_settings.header.type', 'none');
                if ($headerType === 'http') {
                    $array['network'] = 'http';
                    if (
                        $httpOpts = array_filter([
                            'headers' => data_get($protocol_settings, 'network_settings.header.request.headers'),
                            'path' => data_get($protocol_settings, 'network_settings.header.request.path', ['/'])
                        ])
                    ) {
                        $array['http-opts'] = $httpOpts;
                    }
                }
                break;
            case 'ws':
                $array['network'] = 'ws';
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $array['ws-opts']['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.headers.Host'))
                    $array['ws-opts']['headers'] = ['Host' => $host];
                break;
            case 'grpc':
                $array['network'] = 'grpc';
                if ($serviceName = data_get($protocol_settings, 'network_settings.serviceName'))
                    $array['grpc-opts']['grpc-service-name'] = $serviceName;
                break;
            case 'h2':
                $array['network'] = 'h2';
                $array['h2-opts'] = [];
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $array['h2-opts']['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.host'))
                    $array['h2-opts']['host'] = is_array($host) ? $host : [$host];
                break;
            case 'httpupgrade':
                $array['network'] = 'ws';
                $array['ws-opts'] = ['v2ray-http-upgrade' => true];
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $array['ws-opts']['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.host'))
                    $array['ws-opts']['headers'] = ['Host' => $host];
                break;
            case 'xhttp':
                $array['network'] = 'xhttp';
                $xhttpOpts = [];
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $xhttpOpts['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.host'))
                    $xhttpOpts['host'] = $host;
                if ($mode = data_get($protocol_settings, 'network_settings.mode'))
                    $xhttpOpts['mode'] = $mode;
                foreach (['downloadSettings', 'download-settings', 'download_settings'] as $dsKey) {
                    $ds = data_get($protocol_settings, 'network_settings.' . $dsKey);
                    if (is_array($ds) && !empty($ds)) {
                        $xhttpOpts['download-settings'] = $ds;
                        break;
                    }
                }
                if (!empty($xhttpOpts))
                    $array['xhttp-opts'] = $xhttpOpts;
                break;
            default:
                break;
        }

        self::appendMultiplex($array, $protocol_settings);

        return $array;
    }

    public static function buildTrojan($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'name' => $server['name'],
            'type' => 'trojan',
            'server' => $server['host'],
            'port' => $server['port'],
            'password' => $password,
            'udp' => true,
        ];

        $tlsMode = (int) data_get($protocol_settings, 'tls', 1);
        switch ($tlsMode) {
            case 2: // Reality
                $array['skip-cert-verify'] = (bool) data_get($protocol_settings, 'reality_settings.allow_insecure', false);
                if ($serverName = data_get($protocol_settings, 'reality_settings.server_name')) {
                    $array['sni'] = $serverName;
                }
                $array['reality-opts'] = [
                    'public-key' => data_get($protocol_settings, 'reality_settings.public_key'),
                    'short-id' => data_get($protocol_settings, 'reality_settings.short_id'),
                ];
                self::appendMlkem($array, $server);
                self::appendEch($array, data_get($protocol_settings, 'reality_settings.ech'));
                break;
            default: // Standard TLS
                $array['skip-cert-verify'] = (bool) data_get($protocol_settings, 'tls_settings.allow_insecure', false);
                if ($serverName = data_get($protocol_settings, 'tls_settings.server_name')) {
                    $array['sni'] = $serverName;
                }
                if ($alpn = data_get($protocol_settings, 'tls_settings.client_alpn', data_get($protocol_settings, 'tls_settings.alpn'))) {
                    $array['alpn'] = is_array($alpn) ? array_values($alpn) : [$alpn];
                }
                self::appendEch($array, data_get($protocol_settings, 'tls_settings.ech'));
                break;
        }

        self::appendUtls($array, $protocol_settings);
        self::appendMultiplex($array, $protocol_settings);

        switch (data_get($protocol_settings, 'network')) {
            case 'tcp':
                $array['network'] = 'tcp';
                break;
            case 'ws':
                $array['network'] = 'ws';
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $array['ws-opts']['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.headers.Host'))
                    $array['ws-opts']['headers'] = ['Host' => $host];
                break;
            case 'grpc':
                $array['network'] = 'grpc';
                if ($serviceName = data_get($protocol_settings, 'network_settings.serviceName'))
                    $array['grpc-opts']['grpc-service-name'] = $serviceName;
                break;
            case 'h2':
                $array['network'] = 'h2';
                $array['h2-opts'] = [];
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $array['h2-opts']['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.host'))
                    $array['h2-opts']['host'] = is_array($host) ? $host : [$host];
                break;
            case 'httpupgrade':
                $array['network'] = 'ws';
                $array['ws-opts'] = ['v2ray-http-upgrade' => true];
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $array['ws-opts']['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.host'))
                    $array['ws-opts']['headers'] = ['Host' => $host];
                break;
            case 'xhttp':
                $array['network'] = 'xhttp';
                $xhttpOpts = [];
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $xhttpOpts['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.host'))
                    $xhttpOpts['host'] = $host;
                if ($mode = data_get($protocol_settings, 'network_settings.mode'))
                    $xhttpOpts['mode'] = $mode;
                foreach (['downloadSettings', 'download-settings', 'download_settings'] as $dsKey) {
                    $ds = data_get($protocol_settings, 'network_settings.' . $dsKey);
                    if (is_array($ds) && !empty($ds)) {
                        $xhttpOpts['download-settings'] = $ds;
                        break;
                    }
                }
                if (!empty($xhttpOpts))
                    $array['xhttp-opts'] = $xhttpOpts;
                break;
            default:
                $array['network'] = 'tcp';
                break;
        }

        return $array;
    }

    public static function buildHysteria($password, $server, $user)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'name' => $server['name'],
            'server' => $server['host'],
            'port' => $server['port'],
            'sni' => data_get($protocol_settings, 'tls.server_name'),
            'up' => data_get($protocol_settings, 'bandwidth.up'),
            'down' => data_get($protocol_settings, 'bandwidth.down'),
            'skip-cert-verify' => (bool) data_get($protocol_settings, 'tls.allow_insecure', false),
        ];
        if (isset($server['ports'])) {
            $array['ports'] = $server['ports'];
        }
        if ($hopInterval = data_get($protocol_settings, 'hop_interval')) {
            $array['hop-interval'] = (int) $hopInterval;
        }
        switch (data_get($protocol_settings, 'version')) {
            case 1:
                $array['type'] = 'hysteria';
                $array['auth_str'] = $password;
                $array['protocol'] = 'udp'; // 支持 udp/wechat-video/faketcp
                if (data_get($protocol_settings, 'obfs.open')) {
                    $array['obfs'] = data_get($protocol_settings, 'obfs.password');
                }
                $array['fast-open'] = true;
                $array['disable_mtu_discovery'] = true;
                break;
            case 2:
                $array['type'] = 'hysteria2';
                $array['password'] = $password;
                if (data_get($protocol_settings, 'obfs.open')) {
                    $array['obfs'] = data_get($protocol_settings, 'obfs.type');
                    $array['obfs-password'] = data_get($protocol_settings, 'obfs.password');
                }
                break;
        }

        return $array;
    }

    public static function buildTuic($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'name' => $server['name'],
            'type' => 'tuic',
            'server' => $server['host'],
            'port' => $server['port'],
            'udp' => true,
        ];

        if (data_get($protocol_settings, 'version') === 4) {
            $array['token'] = $password;
        } else {
            $array['uuid'] = $password;
            $array['password'] = $password;
        }

        $array['skip-cert-verify'] = (bool) data_get($protocol_settings, 'tls.allow_insecure', false);
        if ($serverName = data_get($protocol_settings, 'tls.server_name')) {
            $array['sni'] = $serverName;
        }

        if ($alpn = data_get($protocol_settings, 'alpn')) {
            $array['alpn'] = $alpn;
        }

        $array['congestion-controller'] = data_get($protocol_settings, 'congestion_control', 'cubic');
        $array['udp-relay-mode'] = data_get($protocol_settings, 'udp_relay_mode', 'native');

        return $array;
    }

    public static function buildAnyTLS($password, $server)
    {

        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'name' => $server['name'],
            'type' => 'anytls',
            'server' => $server['host'],
            'port' => $server['port'],
            'password' => $password,
            'udp' => true,
        ];

        if ($serverName = data_get($protocol_settings, 'tls.server_name')) {
            $array['sni'] = $serverName;
        }
        if ($allowInsecure = data_get($protocol_settings, 'tls.allow_insecure')) {
            $array['skip-cert-verify'] = (bool) $allowInsecure;
        }
        self::appendEch($array, data_get($protocol_settings, 'tls.ech'));

        return $array;
    }

    public static function buildSnell($password, $server)
    {
        $protocolSettings = data_get($server, 'protocol_settings', []);
        $version = (int) data_get($protocolSettings, 'version', 5);
        $array = [
            'name' => $server['name'],
            'type' => 'snell',
            'server' => $server['host'],
            'port' => $server['port'],
            'psk' => data_get($protocolSettings, 'psk', ''),
            'client-id' => $password,
            'version' => $version,
            'udp' => true,
        ];
        if ($version === 5) {
            $obfs = data_get($protocolSettings, 'obfs', 'none');
            if ($obfs && $obfs !== 'none') {
                $array['obfs'] = $obfs;
            }
        } else {
            $mode = data_get($protocolSettings, 'v6_mode', 'default');
            if ($mode && $mode !== 'default') {
                $array['mode'] = $mode;
            }
        }
        if (data_get($protocolSettings, 'reuse', false)) {
            $array['reuse'] = true;
        }
        return $array;
    }

    public static function buildMieru($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'name' => $server['name'],
            'type' => 'mieru',
            'server' => $server['host'],
            'port' => $server['port'],
            'username' => $password,
            'password' => $password,
            'transport' => strtoupper(data_get($protocol_settings, 'transport', 'TCP'))
        ];

        // 如果配置了端口范围
        if (isset($server['ports'])) {
            $array['port-range'] = $server['ports'];
        }

        // mieru 客户端多路复用级别（MULTIPLEXING_*）
        if ($multiplexing = data_get($protocol_settings, 'multiplexing')) {
            $array['multiplexing'] = $multiplexing;
        }

        return $array;
    }

    public static function buildShadowQUIC($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'name' => $server['name'],
            'type' => 'shadowquic',
            'server' => $server['host'],
            'port' => $server['port'],
            'username' => $password,
            'password' => $password,
            'udp' => true,
        ];

        if ($sni = data_get($protocol_settings, 'server_name')) {
            $array['sni'] = $sni;
        }
        if ($alpn = data_get($protocol_settings, 'alpn')) {
            $array['alpn'] = is_array($alpn) ? array_values($alpn) : [$alpn];
        } else {
            $array['alpn'] = ['h3'];
        }
        if ($cc = data_get($protocol_settings, 'congestion_control')) {
            $array['congestion-controller'] = $cc;
        }
        $array['zero-rtt'] = (bool) data_get($protocol_settings, 'zero_rtt', true);
        if (data_get($protocol_settings, 'udp_over_stream')) {
            $array['udp-over-stream'] = true;
        }

        return $array;
    }

    public static function buildSudoku($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        // 未开启高级模式时不下发高级参数，由客户端默认值接管
        $advanced = (bool) data_get($protocol_settings, 'advanced', false);
        $array = [
            'name' => $server['name'],
            'type' => 'sudoku',
            'server' => $server['host'],
            'port' => $server['port'],
            'key' => $password,
            'aead-method' => data_get($protocol_settings, 'aead_method', 'chacha20-poly1305'),
        ];

        if ($advanced) {
            $array['padding-min'] = (int) data_get($protocol_settings, 'padding_min', 5);
            $array['padding-max'] = (int) data_get($protocol_settings, 'padding_max', 15);
            $array['table-type'] = data_get($protocol_settings, 'table_type', 'prefer_entropy');
            $array['enable-pure-downlink'] = (bool) data_get($protocol_settings, 'enable_pure_downlink', true);
            if ($custom = data_get($protocol_settings, 'custom_table')) {
                $array['custom-table'] = $custom;
            }
            if ($customs = data_get($protocol_settings, 'custom_tables')) {
                if (is_array($customs) && count($customs) > 0) {
                    $array['custom-tables'] = array_values($customs);
                }
            }
        }
        if ($mux = data_get($protocol_settings, 'multiplex')) {
            // 兼容旧对象式 multiplex（历史表单 bug 存过 {enabled,...}）：sudoku 语义为 off/auto/on 三态字符串
            if (is_array($mux)) {
                $mux = !empty($mux['enabled']) ? 'on' : 'off';
            }
            $array['multiplex'] = $mux;
        }

        $httpmask = [
            'disable' => (bool) data_get($protocol_settings, 'httpmask.disable', false),
            'mode' => data_get($protocol_settings, 'httpmask.mode', 'legacy'),
            // 默认启用 TLS，并把 Host/SNI 指向域名
            'tls' => (bool) (data_get($protocol_settings, 'httpmask.tls') ?? true),
        ];
        $host = data_get($protocol_settings, 'httpmask.host');
        if (!$host) {
            $host = data_get($server, 'host');
        }
        if ($host) {
            $httpmask['host'] = $host;
        }
        // mihomo 仅允许单段 [A-Za-z0-9_-]；非法值省略，避免订阅导入报
        // invalid http-mask-path-root: contains invalid character '.'
        $pathRoot = SudokuKey::normalizeHttpMaskPathRoot(
            data_get($protocol_settings, 'httpmask.path_root')
        );
        if ($pathRoot !== null) {
            $httpmask['path-root'] = $pathRoot;
        }
        $array['httpmask'] = $httpmask;

        return $array;
    }

    /**
     * mihomo trusttunnel 代理（官方 TrustTunnel 协议，兼容本面板 Xray 内核
     * proxy/trusttunnel 及官方 trusttunnel_endpoint）。
     * 字段依据 TrustTunnelOption（username/password/sni/alpn/skip-cert-verify
     * /udp/health-check/quic）：https://wiki.metacubex.one/en/config/proxies/trusttunnel/
     * client_random_prefix/auth_key/dns_upstreams/anti_dpi 仅官方客户端
     * 支持（tt:// 订阅），mihomo 无对应字段，此处省略。
     */
    public static function buildTrustTunnel($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []) ?: [];
        $password = (string) $password;
        $array = [
            'name' => $server['name'],
            'type' => 'trusttunnel',
            'server' => $server['host'],
            'port' => (int) $server['port'],
            'username' => $password,
            'password' => $password,
            'udp' => true,
            'health-check' => true,
        ];

        if ($sni = data_get($protocol_settings, 'custom_sni', data_get($protocol_settings, 'hostname'))) {
            $array['sni'] = (string) $sni;
        }
        $upstream = data_get($protocol_settings, 'upstream_protocol', 'http2');
        if ($upstream === 'http3') {
            $array['quic'] = true;
            $array['alpn'] = ['h3'];
        } else {
            $array['alpn'] = ['h2'];
        }
        if (data_get($protocol_settings, 'skip_verification')) {
            $array['skip-cert-verify'] = true;
        }

        return $array;
    }

    /**
     * mihomo masque 代理（usque/WARP 兼容模式，非 sing-box CONNECT-IP）。
     * 字段依据 MasqueOption：server/port/private-key/public-key/ip/ipv6/
     * mtu/udp。认证靠端点公钥 pin + 设备证书，静态 IP 由面板按 userId
     * 在隧道前缀内确定性分配。实例方法：需要订阅用户私钥与 userId。
     */
    public function buildMasque($server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []) ?: [];
        $user = $this->user;
        $privKey = (string) data_get($user, 'usque_device_private', '');
        $userId = (int) data_get($user, 'id', 0);
        $endpointPubPem = (string) data_get($protocol_settings, 'endpoint_public_key', '');
        // mihomo private-key 必须是 SEC1 DER：历史数据若为 PKCS#8 则用
        // 存储的公钥组装转换（ensureSec1DerBase64）。
        $privKey = Helper::ensureSec1DerBase64($privKey, data_get($user, 'usque_device_public')) ?? $privKey;
        $endpointPubKey = Helper::pemToDerBase64($endpointPubPem);
        if ($privKey === '' || $endpointPubKey === null || $userId <= 0) {
            return null;
        }
        $prefixes = data_get($protocol_settings, 'addresses', []);
        if (!is_array($prefixes)) {
            $prefixes = [$prefixes];
        }
        $ips = Helper::usqueStaticIPs(array_values(array_filter($prefixes)), $userId);
        if ($ips['ip'] === null && $ips['ipv6'] === null) {
            return null;
        }
        $array = [
            'name' => $server['name'],
            'type' => 'masque',
            'server' => $server['host'],
            'port' => (int) $server['port'],
            'private-key' => $privKey,
            'public-key' => $endpointPubKey,
            'mtu' => (int) data_get($protocol_settings, 'mtu', 1280),
            'udp' => true,
        ];
        if ($ips['ip'] !== null) {
            $array['ip'] = $ips['ip'];
        }
        if ($ips['ipv6'] !== null) {
            $array['ipv6'] = $ips['ipv6'];
        }

        return $array;
    }

    public static function buildSocks5($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $array = [];
        $array['name'] = $server['name'];
        $array['type'] = 'socks5';
        $array['server'] = $server['host'];
        $array['port'] = $server['port'];
        $array['udp'] = true;

        $array['username'] = $password;
        $array['password'] = $password;

        // TLS 配置
        if (data_get($protocol_settings, 'tls')) {
            $array['tls'] = true;
            $array['skip-cert-verify'] = (bool) data_get($protocol_settings, 'tls_settings.allow_insecure', false);
        }

        return $array;
    }

    public static function buildHttp($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $array = [];
        $array['name'] = $server['name'];
        $array['type'] = 'http';
        $array['server'] = $server['host'];
        $array['port'] = $server['port'];

        $array['username'] = $password;
        $array['password'] = $password;

        // TLS 配置
        if (data_get($protocol_settings, 'tls')) {
            $array['tls'] = true;
            $array['skip-cert-verify'] = (bool) data_get($protocol_settings, 'tls_settings.allow_insecure', false);
        }

        return $array;
    }

    private function isMatch($exp, $str)
    {
        try {
            return preg_match($exp, $str) === 1;
        } catch (\Exception $e) {
            return false;
        }
    }

    private function isRegex($exp)
    {
        if (empty($exp)) {
            return false;
        }
        try {
            return preg_match($exp, '') !== false;
        } catch (\Exception $e) {
            return false;
        }
    }

    protected static function appendMultiplex(&$array, $protocol_settings)
    {
        if ($multiplex = data_get($protocol_settings, 'multiplex')) {
            if (data_get($multiplex, 'enabled')) {
                $array['smux'] = array_filter([
                    'enabled' => true,
                    'protocol' => data_get($multiplex, 'protocol', 'yamux'),
                    'max-connections' => data_get($multiplex, 'max_connections'),
                    // 'min-streams' => data_get($multiplex, 'min_streams'),
                    // 'max-streams' => data_get($multiplex, 'max_streams'),
                    'padding' => data_get($multiplex, 'padding') ? true : null,
                ]);

                if (data_get($multiplex, 'brutal.enabled')) {
                    $array['smux']['brutal-opts'] = [
                        'enabled' => true,
                        'up' => data_get($multiplex, 'brutal.up_mbps'),
                        'down' => data_get($multiplex, 'brutal.down_mbps'),
                    ];
                }
            }
        }
    }

    protected static function appendUtls(&$array, $protocol_settings)
    {
        if ($utls = data_get($protocol_settings, 'utls')) {
            if (data_get($utls, 'enabled')) {
                $array['client-fingerprint'] = Helper::getTlsFingerprint($utls);
            }
        }
    }

    /**
     * Reality 节点的 X25519MLKEM768 开关：仅当节点显式开启时下发，
     * 旧内核节点保持默认值（不下发），避免破坏其握手。
     */
    protected static function appendMlkem(&$array, $server): void
    {
        // $server 是订阅服务器数组；reality_mlkem 由 ServerService 综合
        // 手动开关 + fboard-node 版本自动判断得出，未知版本保守为 false。
        if ((bool) data_get($server, 'reality_mlkem', false)) {
            $array['reality-opts']['support-x25519mlkem768'] = true;
        }
    }

    protected static function appendEch(&$array, $ech): void
    {
        if ($normalized = Helper::normalizeEchSettings($ech)) {
            $array['ech-opts'] = array_filter([
                'enable' => true,
                'config' => Helper::toMihomoEchConfig(data_get($normalized, 'config')),
                'query-server-name' => data_get($normalized, 'query_server_name'),
            ], fn($value) => $value !== null);
        }
    }
}
