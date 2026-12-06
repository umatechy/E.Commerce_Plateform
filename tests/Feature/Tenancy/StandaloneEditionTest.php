<?php

declare(strict_types=1);

namespace Tests\Feature\Tenancy;

use App\Domain\Identity\Models\User;
use App\Domain\Storefront\Services\StorefrontSetupService;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\Support\Edition;
use App\Domain\Tenancy\Support\TenantContext;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * ADR-006, Phase X1 — the Standalone Edition (PLATFORM_MODE=single): one
 * store, and none of the platform's own surfaces. The SaaS is unchanged.
 */
final class StandaloneEditionTest extends TestCase
{
    use RefreshDatabase;

    private function single(Store $store): void
    {
        config(['edition.mode' => 'single', 'edition.store_id' => $store->id]);
    }

    private function owner(Store $store): User
    {
        $user = User::factory()->create();
        $store->users()->attach($user, ['role_id' => $this->systemRole($store, 'owner')->id, 'status' => 'active']);

        return $user;
    }

    public function test_the_platform_is_the_default_edition(): void
    {
        $this->assertSame('platform', Edition::mode());
        $this->assertTrue(Edition::isPlatform());
        $this->assertFalse(Edition::isSingleStore());
    }

    public function test_an_unknown_edition_fails_loudly(): void
    {
        config(['edition.mode' => 'solo']);

        $this->expectException(InvalidArgumentException::class);
        Edition::mode();
    }

    public function test_the_single_edition_must_name_its_store(): void
    {
        config(['edition.mode' => 'single', 'edition.store_id' => null]);

        $this->expectException(RuntimeException::class);
        Edition::storeId();
    }

    public function test_the_store_keeps_the_id_it_had_on_the_platform(): void
    {
        $store = Store::factory()->create();
        $this->single($store);

        $this->assertSame($store->id, Edition::storeId());
    }

    /** @return array<string, array{string, string}> */
    public static function platformApi(): array
    {
        return [
            'super admin' => ['GET', '/api/v1/super-admin/stores'],
            'sign-up' => ['POST', '/api/v1/auth/register'],
            'store requests' => ['POST', '/api/v1/public/store-requests'],
            'certificates' => ['GET', '/api/v1/public/tls-allowed?domain=example.com'],
            'partner apply' => ['POST', '/api/v1/partner/applications'],
            'partner portal' => ['GET', '/api/v1/partner/overview'],
            'store switch' => ['POST', '/api/v1/store/switch'],
            'billing' => ['GET', '/api/v1/billing'],
            'billing invoices' => ['GET', '/api/v1/billing/invoices'],
            'marketplace' => ['GET', '/api/v1/apps'],
        ];
    }

    #[DataProvider('platformApi')]
    public function test_the_platforms_api_does_not_exist_in_the_single_edition(string $method, string $uri): void
    {
        $store = Store::factory()->create();
        $this->single($store);

        $this->actingAs($this->owner($store))->json($method, $uri)
            ->assertNotFound()
            ->assertJsonPath('code', 'not_in_this_edition');
    }

    #[DataProvider('platformApi')]
    public function test_the_platform_edition_keeps_its_api(string $method, string $uri): void
    {
        $response = $this->json($method, $uri);

        $this->assertNotSame('not_in_this_edition', json_decode((string) $response->getContent(), true)['code'] ?? null);
    }

    public function test_the_store_api_works_in_the_single_edition(): void
    {
        $store = Store::factory()->create();
        $this->single($store);
        $owner = $this->owner($store);

        $this->actingAs($owner)->getJson('/api/v1/products')->assertOk();
        $this->actingAs($owner)->getJson('/api/v1/auth/me')->assertOk();
        // A path that only starts like a platform one is not caught.
        $this->actingAs($owner)->getJson('/api/v1/storefront/setup')->assertOk();
    }

    public function test_the_platforms_admin_pages_do_not_exist_in_the_single_edition(): void
    {
        $store = Store::factory()->create();
        $this->single($store);
        $owner = $this->owner($store);

        foreach (['/super-admin', '/super-admin/stores', '/billing', '/apps', '/partner'] as $page) {
            $this->actingAs($owner)->get($page)->assertNotFound();
        }
        $this->get('/partners')->assertNotFound();
    }

    public function test_the_admin_host_opens_on_sign_in_without_sign_up(): void
    {
        $store = Store::factory()->create();
        $this->single($store);
        $this->withoutVite(); // CI runs the PHP tests without a frontend build

        $this->get('/')->assertRedirect('/login');
        $this->get('/register')->assertNotFound();
        $this->get('/login')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Auth/Login')->where('auth.edition', 'single'));
    }

    public function test_the_platform_edition_still_shows_its_home_page(): void
    {
        $this->withoutVite()->get('/')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Welcome')->where('auth.edition', 'platform'));
    }

    public function test_platform_schedules_do_not_run_in_the_single_edition(): void
    {
        $platformOnly = ['billing:run', 'stores:lifecycle', 'resellers:follow-up', 'store-health:snapshot', 'domains:check-connections'];
        $events = collect(app(Schedule::class)->events());
        $due = fn (string $command): bool => $events
            ->filter(fn (Event $event) => str_contains((string) $event->command, $command))
            ->every(fn (Event $event) => $event->filtersPass($this->app));

        foreach ($platformOnly as $command) {
            $this->assertTrue($events->contains(fn (Event $event) => str_contains((string) $event->command, $command)), "{$command} is scheduled");
            $this->assertTrue($due($command), "{$command} runs on the platform");
        }

        $store = Store::factory()->create();
        $this->single($store);

        foreach ($platformOnly as $command) {
            $this->assertFalse($due($command), "{$command} does not run in the single edition");
        }
        // The store's own work still runs.
        $this->assertTrue($due('outbox:publish'));
        $this->assertTrue($due('backups:run-scheduled'));
    }

    public function test_a_standalone_store_launches_without_a_payment_to_umar_techy(): void
    {
        $store = Store::factory()->create();
        DB::table('platform_settings')->updateOrInsert(['key' => 'platform.launch_requires_payment'], ['value' => json_encode([true]), 'created_at' => now(), 'updated_at' => now()]);
        \Illuminate\Support\Facades\Cache::flush();
        $keys = fn (): array => app(TenantContext::class)->asStore($store->id, fn () => array_column(app(StorefrontSetupService::class)->checklist($store), 'key'));

        $this->assertTrue(app(StorefrontSetupService::class)->launchRequiresPayment());
        $this->assertContains('payment', $keys());

        $this->single($store);

        $this->assertFalse(app(StorefrontSetupService::class)->launchRequiresPayment());
        $this->assertNotContains('payment', $keys());
    }
}
