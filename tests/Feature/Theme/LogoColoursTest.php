<?php

declare(strict_types=1);

namespace Tests\Feature\Theme;

use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Theme\Services\BrandPaletteAdvisor;
use App\Domain\Theme\Services\LogoColours;
use App\Domain\Theme\Support\Colour;
use App\Domain\Theme\Support\ThemeCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Phase B59 (Module 17 §5–6) — "Get theme and brand colours": the colours of
 * an uploaded logo, the theme that suits them, and complete storefront colour
 * sets whose text can always be read.
 */
final class LogoColoursTest extends TestCase
{
    use RefreshDatabase;

    private const PREMIUM = ['orders.basic', 'themes.business', 'themes.premium', 'layout.advanced', 'homepage.advanced_sections', 'homepage.reorder', 'animation.advanced', 'animation.premium'];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    /**
     * A logo drawn with GD: a background (or none), and blocks of colour
     * covering the given share of the picture.
     *
     * @param array<string, float> $blocks hex => share of the width
     */
    private function logo(array $blocks, ?string $background = '#FFFFFF', int $w = 400, int $h = 160): string
    {
        $image = imagecreatetruecolor($w, $h);
        imagesavealpha($image, true);
        imagealphablending($image, false);
        $fill = function (string $hex, int $alpha = 0) use ($image): int {
            [$r, $g, $b] = Colour::rgb($hex);

            return (int) imagecolorallocatealpha($image, $r, $g, $b, $alpha);
        };
        imagefilledrectangle($image, 0, 0, $w, $h, $background === null ? $fill('#000000', 127) : $fill($background));
        $x = 20;
        foreach ($blocks as $hex => $share) {
            $width = (int) (($w - 40) * $share);
            imagefilledrectangle($image, $x, 30, $x + $width - 1, $h - 31, $fill($hex));
            $x += $width;
        }
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private function owner(Store $store): User
    {
        $user = User::factory()->create();
        $store->users()->attach($user, ['role_id' => $this->systemRole($store, 'owner')->id, 'status' => 'active']);

        return $user;
    }

    private function upload(User $user, string $bytes): string
    {
        $file = UploadedFile::fake()->createWithContent('logo.png', $bytes);

        return $this->actingAs($user)->post('/api/v1/store/media', ['purpose' => 'logo', 'file' => $file], ['Accept' => 'application/json'])->assertCreated()->json('data.path');
    }

    public function test_colour_arithmetic(): void
    {
        $this->assertEqualsWithDelta(21.0, Colour::contrast('#000000', '#FFFFFF'), 0.01);
        $this->assertSame('#FF0000', Colour::fromHsl(...Colour::hsl('#FF0000')));
        $this->assertGreaterThanOrEqual(4.5, Colour::contrast(Colour::untilContrast('#FACC15', '#FFFFFF'), '#FFFFFF'));
        $this->assertGreaterThanOrEqual(4.5, Colour::contrast(Colour::untilContrast('#1E3A8A', '#0B0B0B'), '#0B0B0B'));
        $this->assertSame('orange', Colour::name('#F97316'));
        $this->assertSame('blue', Colour::name('#2563EB'));
        $this->assertSame('black', Colour::name('#0A0A0A'));
        $this->assertSame('brown', Colour::name('#6B4423'));
        $this->assertSame('navy', Colour::name('#1C2C3C'));
        $this->assertSame('dark green', Colour::name('#14532D'));
        $this->assertTrue(Colour::isNeutral('#F5F5F5'));
        $this->assertFalse(Colour::isNeutral('#F97316'));
    }

    public function test_the_colours_of_a_logo_are_found_and_a_white_background_is_set_aside(): void
    {
        $found = app(LogoColours::class)->extract($this->logo(['#F97316' => 0.6, '#1E3A8A' => 0.4]));

        $this->assertNotNull($found['background']);
        $this->assertCount(2, $found['colours']);
        $this->assertLessThan(6, Colour::distance($found['colours'][0]['hex'], '#F97316'));
        $this->assertLessThan(6, Colour::distance($found['colours'][1]['hex'], '#1E3A8A'));
        $this->assertGreaterThan($found['colours'][1]['share'], $found['colours'][0]['share']);

        // See-through around the mark: only the mark counts.
        $clear = app(LogoColours::class)->extract($this->logo(['#DC2626' => 1.0], null));
        $this->assertNull($clear['background']);
        $this->assertCount(1, $clear['colours']);
        $this->assertSame('red', $clear['colours'][0]['name']);

        // A coloured badge logo: its coloured background is the brand, not something to drop.
        $badge = app(LogoColours::class)->extract($this->logo(['#FFFFFF' => 0.3], '#15803D'));
        $this->assertSame('green', $badge['colours'][0]['name']);
    }

    /** Any logo colour gives colour sets whose text passes WCAG AA everywhere it is checked. */
    public function test_every_suggested_palette_is_readable(): void
    {
        $store = Store::factory()->create(['status' => 'active']);
        $this->entitle($store, ['orders.basic']);
        app(\App\Domain\Tenancy\Support\TenantContext::class)->resolveToStore($store->id);
        $advisor = app(BrandPaletteAdvisor::class);
        foreach (['#FACC15', '#22D3EE', '#F97316', '#1E3A8A', '#DC2626', '#A3E635', '#6B4423', '#0A0A0A', '#F5F5F5', '#EC4899'] as $brand) {
            $advice = $advisor->advise([['hex' => $brand, 'share' => 0.7, 'neutral' => Colour::isNeutral($brand), 'name' => Colour::name($brand)], ['hex' => '#111111', 'share' => 0.3, 'neutral' => true, 'name' => 'black']]);
            $this->assertCount(3, $advice['palettes']);
            foreach ($advice['palettes'] as $palette) {
                foreach ($palette['checks'] as $check) {
                    $this->assertTrue($check['pass'], "{$brand} {$palette['key']}: {$check['label']} is {$check['ratio']}:1");
                }
                $this->assertNotSame($palette['tokens']['primary'], $palette['tokens']['primary_hover'], "{$brand} {$palette['key']}: the hover colour differs");
                foreach ($palette['tokens'] as $key => $hex) {
                    $this->assertMatchesRegularExpression('/^#[0-9A-F]{6}$/', $hex, "{$brand} {$key}");
                }
            }
        }

        // A light brand colour keeps its colour, with dark text on the buttons.
        $yellow = $advisor->advise([['hex' => '#FACC15', 'share' => 1.0, 'neutral' => false, 'name' => 'yellow']])['palettes'][0]['tokens'];
        $this->assertSame('#FACC15', $yellow['primary']);
        $this->assertNotSame('#FFFFFF', $yellow['primary_foreground']);
    }

    public function test_the_theme_suggested_follows_the_logo_and_the_package(): void
    {
        $store = Store::factory()->create(['status' => 'active']);
        $this->entitle($store, self::PREMIUM);
        $this->owner($store);
        app(\App\Domain\Tenancy\Support\TenantContext::class)->resolveToStore($store->id);
        $top = fn (string $hex) => app(BrandPaletteAdvisor::class)->advise([['hex' => $hex, 'share' => 1.0, 'neutral' => Colour::isNeutral($hex), 'name' => Colour::name($hex)]])['recommended_theme'];

        $this->assertSame('minimal', $top('#0A0A0A'));
        $this->assertSame('boutique', $top('#6B4423'));
        $this->assertSame('modern', $top('#2563EB'));
        $this->assertSame('bold', $top('#E11D48'));

        // On Basic, the suggestion is a Basic theme; the better fit is still listed, marked as not included.
        $basic = Store::factory()->create(['status' => 'active']);
        $this->entitle($basic, ['orders.basic']);
        app(\App\Domain\Tenancy\Support\TenantContext::class)->resolveToStore($basic->id);
        $advice = app(BrandPaletteAdvisor::class)->advise([['hex' => '#E11D48', 'share' => 1.0, 'neutral' => false, 'name' => 'red']]);
        $this->assertNull(ThemeCatalog::requiredFeature((string) $advice['recommended_theme']));
        $this->assertSame('bold', $advice['themes'][0]['key']);
        $this->assertFalse($advice['themes'][0]['included']);
    }

    public function test_an_owner_gets_the_advice_for_an_uploaded_logo_and_can_save_it_as_the_draft(): void
    {
        $store = Store::factory()->create(['status' => 'active']);
        $this->entitle($store, self::PREMIUM);
        $owner = $this->owner($store);
        $path = $this->upload($owner, $this->logo(['#2563EB' => 0.7, '#0F172A' => 0.3]));

        $advice = $this->actingAs($owner)->postJson('/api/v1/store/theme/logo-colours', ['logo_url' => $path])->assertOk()
            ->assertJsonCount(3, 'data.palettes')
            ->assertJsonPath('data.recommended_theme', 'modern')
            ->json('data');
        $this->assertSame('blue', $advice['colours'][0]['name']);

        // The full address works too: only its path is used, the file is read from the store's disk.
        $this->actingAs($owner)->postJson('/api/v1/store/theme/logo-colours', ['logo_url' => 'https://shop.example.com'.$path])->assertOk();

        $tokens = $advice['palettes'][1]['tokens'];
        $this->actingAs($owner)->putJson('/api/v1/store/theme/draft', ['config' => ['theme' => 'modern', 'tokens' => $tokens, 'branding' => ['logo_url' => $path]]])
            ->assertOk()
            ->assertJsonPath('data.draft_config.theme', 'modern')
            ->assertJsonPath('data.draft_config.tokens.primary_foreground', $tokens['primary_foreground'])
            ->assertJsonPath('data.draft_config.tokens.primary_hover', $tokens['primary_hover']);
    }

    public function test_only_this_stores_uploads_are_read_and_only_by_theme_editors(): void
    {
        $mine = Store::factory()->create(['status' => 'active']);
        $other = Store::factory()->create(['status' => 'active']);
        $owner = $this->owner($mine);
        $otherPath = $this->upload($this->owner($other), $this->logo(['#DC2626' => 1.0]));
        $this->app['auth']->forgetGuards();

        $this->actingAs($owner)->postJson('/api/v1/store/theme/logo-colours', ['logo_url' => $otherPath])->assertStatus(422)->assertJsonPath('code', 'logo_not_uploaded');
        $this->actingAs($owner)->postJson('/api/v1/store/theme/logo-colours', ['logo_url' => 'https://cdn.example.com/logo.png'])->assertStatus(422)->assertJsonPath('code', 'logo_not_uploaded');
        $this->actingAs($owner)->postJson('/api/v1/store/theme/logo-colours', [])->assertStatus(422);

        $role = Role::factory()->create(['store_id' => $mine->id, 'slug' => 'custom-seo', 'name' => 'SEO']);
        $role->permissions()->attach(\App\Domain\Identity\Models\Permission::query()->firstOrCreate(['key' => 'seo.manage'], ['group' => 'seo', 'description' => 'Manage SEO'])->id);
        $seo = User::factory()->create();
        $mine->users()->attach($seo, ['role_id' => $role->id, 'status' => 'active']);
        $myPath = $this->upload($owner, $this->logo(['#DC2626' => 1.0]));
        $this->app['auth']->forgetGuards();
        $this->actingAs($seo)->postJson('/api/v1/store/theme/logo-colours', ['logo_url' => $myPath])->assertForbidden();
    }
}
