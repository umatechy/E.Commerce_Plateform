<?php

declare(strict_types=1);

namespace Tests\Feature\Ui;

use App\Domain\Settings\Models\SettingScope;
use App\Domain\Settings\Services\ConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * UI-19 — the admin installs on a phone like an app: a manifest named after
 * the platform (Platform settings), linked from admin pages and sign-in, with
 * no service worker (admin data is never kept offline on the device).
 */
final class AdminAppTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_admin_manifest_is_named_after_the_platform_and_starts_at_the_admin(): void
    {
        $response = $this->get('/admin.webmanifest')->assertOk();

        $this->assertStringStartsWith('application/manifest+json', (string) $response->headers->get('Content-Type'));
        $response->assertJsonPath('name', 'Umar Techy Admin')
            ->assertJsonPath('short_name', 'Umar Techy')
            ->assertJsonPath('start_url', '/')
            ->assertJsonPath('display', 'standalone')
            ->assertJsonPath('icons.0.src', '/brand/ut-icon-192.png');
        foreach ($response->json('icons') as $icon) {
            $this->assertFileExists(public_path(ltrim($icon['src'], '/')));
        }
    }

    public function test_the_sign_in_page_links_the_admin_manifest(): void
    {
        $this->withoutVite()->get('/login')->assertOk()->assertSee('<link rel="manifest" href="/admin.webmanifest">', false);
    }

    /** UT1: with sign-up closed, sign-in asks newcomers to ask for a store instead of linking the closed sign-up. */
    public function test_the_sign_in_page_knows_whether_sign_up_is_open(): void
    {
        $this->withoutVite()->get('/login')->assertOk()->assertInertia(fn ($page) => $page->component('Auth/Login')->where('signupOpen', true));

        app(ConfigService::class)->set('platform.self_signup_enabled', false, SettingScope::Platform, null, 'Owner decision 2026-10-30');
        $this->withoutVite()->get('/login')->assertOk()->assertInertia(fn ($page) => $page->where('signupOpen', false));
    }

    /** UT1: the sign-in pages carry the Umar Techy favicon and theme colour. */
    public function test_the_sign_in_page_has_the_umar_techy_icons(): void
    {
        $this->withoutVite()->get('/login')->assertOk()
            ->assertSee('href="/brand/ut-favicon-48.png"', false)
            ->assertSee('<meta name="theme-color" content="#081627">', false);
        $this->assertFileExists(public_path('brand/ut-favicon-48.png'));
        $this->assertFileExists(public_path('brand/ut-apple-touch.png'));
    }
}
