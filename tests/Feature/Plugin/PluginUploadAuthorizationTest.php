<?php

namespace Tests\Feature\Plugin;

use App\Models\Plugin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 插件管理接口的权限回归测试。
 *
 * 背景：插件管理接口限超级管理员访问，判定为 id=1 或 is_admin=1；
 * 普通用户与非管理员一律 403。用户提权/敏感配置仍限 id=1，不受此影响。
 */
class PluginUploadAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> 测试落盘的插件目录，tearDown 清理 */
    private array $createdDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->createdDirs as $dir) {
            if (is_dir($dir)) {
                File::deleteDirectory($dir);
            }
        }
        parent::tearDown();
    }

    private function makeUser(array $extra = []): User
    {
        return User::create(array_merge([
            'email' => 'plugin-auth-' . Str::random(8) . '@example.com',
            'password' => bcrypt('secret123'),
            'uuid' => (string) Str::uuid(),
            'token' => md5(Str::random(16)),
        ], $extra));
    }

    private function prefix(): string
    {
        return admin_setting(
            'secure_path',
            admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))
        );
    }

    private function pluginUrl(string $endpoint): string
    {
        return "/api/v2/{$this->prefix()}/plugin/{$endpoint}";
    }

    /**
     * 构造一个最小合法的插件 zip 包。
     */
    private function uploadPayload(string $code, string $version = '1.0.0'): UploadedFile
    {
        $zipPath = tempnam(sys_get_temp_dir(), 'fboard-plugin-');
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('plugin/config.json', json_encode([
            'name' => 'Test Plugin',
            'code' => $code,
            'version' => $version,
            'description' => 'test plugin',
            'author' => 'tester',
        ], JSON_UNESCAPED_UNICODE));
        $zip->addFromString('plugin/Plugin.php', "<?php\n\nnamespace Plugin\\" . Str::studly($code) . ";\n\nclass Plugin {}\n");
        $zip->close();

        return new UploadedFile($zipPath, 'plugin.zip', 'application/zip', null, true);
    }

    private function randomCode(): string
    {
        return 'auth_test_' . bin2hex(random_bytes(4));
    }

    public function test_non_admin_cannot_upload_plugin(): void
    {
        $this->makeUser(['is_admin' => true]); // id=1 超级管理员
        $user = $this->makeUser(['is_admin' => false]); // id=2 普通用户

        $res = $this->actingAs($user, 'sanctum')->post(
            $this->pluginUrl('upload'),
            ['file' => $this->uploadPayload($this->randomCode())]
        );

        // 非管理员先被 admin 中间件拦截（Unauthorized），到不了 super.admin
        $res->assertStatus(403);
    }

    public function test_non_admin_cannot_mutate_plugins(): void
    {
        $this->makeUser(['is_admin' => true]); // id=1
        $user = $this->makeUser(['is_admin' => false]); // id=2

        $cases = [
            ['install', ['code' => 'some_plugin']],
            ['uninstall', ['code' => 'some_plugin']],
            ['enable', ['code' => 'some_plugin']],
            ['disable', ['code' => 'some_plugin']],
            ['delete', ['code' => 'some_plugin']],
            ['upgrade', ['code' => 'some_plugin']],
            ['config', ['code' => 'some_plugin', 'config' => []]],
            ['action', ['code' => 'some_plugin', 'action' => 'do_something']],
        ];

        foreach ($cases as [$endpoint, $payload]) {
            $res = $this->actingAs($user, 'sanctum')->postJson(
                $this->pluginUrl($endpoint),
                $payload
            );
            $res->assertStatus(403, "普通用户不应能调用 plugin/{$endpoint}");
        }

        // 读取配置同样含插件密钥，限制为超管
        $res = $this->actingAs($user, 'sanctum')->getJson(
            $this->pluginUrl('config') . '?code=some_plugin'
        );
        $res->assertStatus(403);
    }

    public function test_admin_can_manage_plugins(): void
    {
        $this->makeUser(['is_admin' => true]); // id=1
        $admin = $this->makeUser(['is_admin' => true]); // id=2，is_admin=1

        // 插件配置读写：is_admin=1 的管理员应通过权限校验
        $res = $this->actingAs($admin, 'sanctum')->getJson(
            $this->pluginUrl('config') . '?code=some_plugin'
        );
        $res->assertOk();

        $res = $this->actingAs($admin, 'sanctum')->postJson(
            $this->pluginUrl('config'),
            ['code' => 'some_plugin', 'config' => ['key' => 'value']]
        );
        $res->assertStatus(400); // 插件配置结构不存在，业务报错而非 403
        $this->assertStringNotContainsString('仅超级管理员', (string) $res->json('message'));
    }

    public function test_banned_admin_cannot_manage_plugins(): void
    {
        $admin = $this->makeUser(['is_admin' => true, 'banned' => true]);

        $res = $this->actingAs($admin, 'sanctum')->getJson(
            $this->pluginUrl('config') . '?code=some_plugin'
        );
        $res->assertStatus(403);
    }

    public function test_super_admin_can_upload_plugin(): void
    {
        $super = $this->makeUser(['is_admin' => true]); // id=1
        $code = $this->randomCode();
        $this->createdDirs[] = base_path('plugins/' . Str::studly($code));

        $res = $this->actingAs($super, 'sanctum')->post(
            $this->pluginUrl('upload'),
            ['file' => $this->uploadPayload($code)]
        );

        $res->assertOk();
        $this->assertDirectoryExists(base_path('plugins/' . Str::studly($code)));
    }

    public function test_upload_rejects_protected_plugin_code(): void
    {
        $super = $this->makeUser(['is_admin' => true]);

        foreach (['epay', 'telegram', 'alipay_f2f'] as $code) {
            $res = $this->actingAs($super, 'sanctum')->post(
                $this->pluginUrl('upload'),
                ['file' => $this->uploadPayload($code, '99.0.0')]
            );
            $res->assertStatus(400);
            $this->assertStringContainsString('受保护插件', (string) $res->json('message'));
        }
    }

    public function test_upload_rejects_studly_collision(): void
    {
        $super = $this->makeUser(['is_admin' => true]);

        Plugin::create([
            'code' => 'my_plugin',
            'name' => 'Original',
            'version' => '1.0.0',
            'type' => Plugin::TYPE_FEATURE,
            'is_enabled' => false,
            'config' => '{}',
        ]);

        // my__plugin 与 my_plugin 经 Str::studly 均映射为 MyPlugin
        $res = $this->actingAs($super, 'sanctum')->post(
            $this->pluginUrl('upload'),
            ['file' => $this->uploadPayload('my__plugin', '99.0.0')]
        );

        $res->assertStatus(400);
        $this->assertStringContainsString('冲突', (string) $res->json('message'));
    }

    public function test_code_parameter_is_format_validated(): void
    {
        $super = $this->makeUser(['is_admin' => true]);

        $res = $this->actingAs($super, 'sanctum')->postJson(
            $this->pluginUrl('install'),
            ['code' => '../../etc']
        );

        $res->assertStatus(422);
    }
}
