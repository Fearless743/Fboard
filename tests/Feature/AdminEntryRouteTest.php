<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminEntryRouteTest extends TestCase
{
    use RefreshDatabase;

    private function securePrefix(): string
    {
        return admin_setting(
            'secure_path',
            admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))
        );
    }

    public function test_admin_entry_and_subpaths_render_shell(): void
    {
        $prefix = $this->securePrefix();

        $this->get("/{$prefix}")->assertOk()->assertSee('id="root"', false);
        $this->get("/{$prefix}/")->assertOk();
        $this->get("/{$prefix}/dashboard")->assertOk()->assertSee('id="root"', false);
        $this->get("/{$prefix}/server/manage")->assertOk()->assertSee('id="root"', false);
    }

    public function test_unrelated_paths_still_404(): void
    {
        $this->get('/definitely-not-admin')->assertNotFound();
    }
}
