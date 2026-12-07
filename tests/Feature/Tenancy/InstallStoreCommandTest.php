<?php

declare(strict_types=1);

namespace Tests\Feature\Tenancy;

use App\Domain\Tenancy\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR-006, Phase X3 — `store:install` stops before touching anything when
 * the installation is not ready for it. The whole path (release ZIP,
 * install.sh, a real empty database, the shop served) is tested end to end
 * by deploy/standalone/install-test.sh in CI, on MySQL 8 and MariaDB 11.8.
 */
final class InstallStoreCommandTest extends TestCase
{
    use RefreshDatabase;

    private function bundle(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'utsb');
        file_put_contents($path, 'not used: every refusal comes first');

        return $path;
    }

    public function test_it_runs_only_on_a_stores_own_installation(): void
    {
        $this->artisan('store:install', ['bundle' => $this->bundle(), '--key' => 'x'])
            ->expectsOutputToContain('set PLATFORM_MODE=single')
            ->assertFailed();
    }

    public function test_it_needs_the_bundle_and_an_app_key(): void
    {
        config(['edition.mode' => 'single', 'edition.store_id' => 42]);
        $this->artisan('store:install', ['bundle' => '/no/such/file.utbundle', '--key' => 'x'])
            ->expectsOutputToContain('No bundle at')
            ->assertFailed();

        config(['app.key' => '']);
        $this->artisan('store:install', ['bundle' => $this->bundle(), '--key' => 'x'])
            ->expectsOutputToContain('APP_KEY is empty')
            ->assertFailed();
    }

    public function test_an_installed_server_is_never_installed_over(): void
    {
        $store = Store::factory()->create();
        config(['edition.mode' => 'single', 'edition.store_id' => $store->id]);

        $this->artisan('store:install', ['bundle' => $this->bundle(), '--key' => 'x'])
            ->expectsOutputToContain('already holds a store')
            ->assertFailed();
        $this->assertSame(1, Store::query()->withoutGlobalScopes()->count());
    }
}
