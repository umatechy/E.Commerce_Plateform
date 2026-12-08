<?php

declare(strict_types=1);

namespace Tests\Feature\Licensing;

use App\Domain\Identity\Models\User;
use App\Domain\Licensing\Models\StoreLicence;
use App\Domain\Licensing\Services\InstalledLicence;
use App\Domain\Licensing\Services\LicenceIssuer;
use App\Domain\Licensing\Services\LicenceSigner;
use App\Domain\Licensing\Services\LicenceVerifier;
use App\Domain\Licensing\Support\Licence;
use App\Domain\Packages\Models\Package;
use App\Domain\Packages\Models\Subscription;
use App\Domain\Packages\Models\SubscriptionStatus;
use App\Domain\Packages\Services\EntitlementService;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\Support\TenantContext;
use Database\Seeders\PackageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * ADR-006 §3.5 (Phase X4) — licences: signed on the platform, checked
 * offline by a store's own server, and what they give (package + add-ons).
 */
final class LicenceTest extends TestCase
{
    use RefreshDatabase;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PackageSeeder::class);
        $pair = sodium_crypto_sign_keypair();
        $public = sodium_crypto_sign_publickey($pair);
        config([
            'licence.signing_key' => base64_encode(sodium_crypto_sign_secretkey($pair)),
            'licence.public_keys' => [LicenceSigner::keyId($public) => base64_encode($public)],
            'licence.path' => $this->path = storage_path('framework/testing/licence-'.bin2hex(random_bytes(4)).'.json'),
        ]);
        InstalledLicence::forget();
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        InstalledLicence::forget();
        parent::tearDown();
    }

    private function store(string $package = 'basic'): Store
    {
        $store = Store::factory()->create(['name' => 'Ali Traders']);
        Subscription::factory()->for($store)->for(Package::query()->where('code', $package)->firstOrFail())->create(['status' => SubscriptionStatus::Active]);

        return $store;
    }

    private function licence(Store $store, string $package = 'business', array $addons = [], array $domains = ['alitraders.pk']): string
    {
        return $this->app->make(LicenceIssuer::class)->issue($store, 'Ali Traders (Pvt) Ltd', $package, $addons, $domains, null, null)->document;
    }

    private function single(Store $store): void
    {
        config(['edition.mode' => 'single', 'edition.store_id' => $store->id]);
        $this->app->make(TenantContext::class)->resolveToStore($store->id);
    }

    private function owner(Store $store): User
    {
        $user = User::factory()->create();
        $store->users()->attach($user, ['role_id' => $this->systemRole($store, 'owner')->id, 'status' => 'active']);

        return $user;
    }

    public function test_a_signed_licence_is_valid_for_its_store_and_nothing_else(): void
    {
        $store = $this->store();
        $json = $this->licence($store, 'business', [['key' => 'max_products', 'value' => 5000]]);
        $verifier = new LicenceVerifier;

        $check = $verifier->verify($json, $store->id);
        $this->assertTrue($check->valid, $check->message);
        $this->assertSame('business', $check->licence?->package);
        $this->assertSame(['alitraders.pk'], $check->licence?->domains);

        $this->assertSame('other_store', $verifier->verify($json, $store->id + 1)->code);

        // One changed letter: the signature no longer matches.
        $tampered = json_decode($json, true);
        $tampered['licence']['package'] = 'premium';
        $this->assertSame('bad_signature', $verifier->verify((string) json_encode($tampered), $store->id)->code);

        // Signed with a key this release does not list.
        $other = sodium_crypto_sign_keypair();
        $public = sodium_crypto_sign_publickey($other);
        config(['licence.public_keys' => [LicenceSigner::keyId($public) => base64_encode($public)]]);
        $this->assertSame('unknown_key', $verifier->verify($json, $store->id)->code);

        // A release without any public key cannot check a licence (none is invented).
        config(['licence.public_keys' => []]);
        $this->assertSame('no_public_key', $verifier->verify($json, $store->id)->code);
        $this->assertSame('invalid', $verifier->verify('not json', $store->id)->code);
    }

    public function test_the_canonical_form_does_not_depend_on_key_order(): void
    {
        $this->assertSame(Licence::canonical(['b' => 1, 'a' => ['y' => 2, 'x' => [3, 1]]]), Licence::canonical(['a' => ['x' => [3, 1], 'y' => 2], 'b' => 1]));
        $this->assertSame('{"a":"ü/"}', Licence::canonical(['a' => 'ü/']));
    }

    public function test_updates_until_compares_release_lines(): void
    {
        $licence = new Licence('01J0000000000000000000000A', 'C', 1, 'S', [], 'basic', [], '1.2', '2026-12-07T00:00:00Z');
        $this->assertTrue($licence->allowsRelease('v1.2.9'));
        $this->assertTrue($licence->allowsRelease('v1.1.0-rc.4-12-gabcdef'));
        $this->assertFalse($licence->allowsRelease('v1.3.0'));
        $this->assertFalse($licence->allowsRelease('2.0.0'));
        $this->assertTrue($licence->allowsRelease('abc1234')); // a commit, not a release line
        $this->assertTrue((new Licence('x', 'C', 1, 'S', [], 'basic', [], null, 'now'))->allowsRelease('v9.9.9'));
    }

    public function test_the_issuer_refuses_what_a_licence_cannot_say(): void
    {
        $store = $this->store();
        $refused = function (string $package, array $addons, array $domains, string $expect) use ($store): void {
            try {
                $this->app->make(LicenceIssuer::class)->issue($store, 'Ali Traders', $package, $addons, $domains, null, null);
                $this->fail('Issued: '.$expect);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($expect, $e->getMessage());
            }
        };

        $refused('gold', [], [], 'no package');
        $refused('basic', [['key' => 'no.such.key', 'value' => true]], [], 'not something a licence can add');
        $refused('basic', [['key' => 'loyalty.points', 'value' => 5]], [], 'is a feature');
        $refused('basic', [['key' => 'max_products', 'value' => 0]], [], 'whole number');
        $refused('basic', [['key' => 'max_products', 'value' => 10], ['key' => 'max_products', 'value' => 20]], [], 'twice');
        $refused('basic', [], ['not a domain!'], 'not a domain name');
        $this->assertSame(0, StoreLicence::query()->count());

        // Clean input: lower case, no scheme or path, sorted add-ons.
        $record = $this->app->make(LicenceIssuer::class)->issue($store, ' Ali Traders ', 'basic', [
            ['key' => 'max_products', 'value' => '2000'], ['key' => 'loyalty.points', 'value' => true],
        ], ['https://AliTraders.PK/shop', 'alitraders.pk', ''], null, null);
        $this->assertSame(['alitraders.pk'], $record->domains);
        $this->assertSame([['key' => 'loyalty.points', 'value' => true], ['key' => 'max_products', 'value' => 2000]], $record->addons);
        $this->assertSame('Ali Traders', $record->customer);
    }

    public function test_signing_needs_the_platform_key(): void
    {
        config(['licence.signing_key' => null]);
        $this->expectException(\RuntimeException::class);
        $this->licence($this->store());
    }

    public function test_a_valid_licence_gives_its_package_and_add_ons_on_a_stores_own_server(): void
    {
        $store = $this->store('basic');
        $this->single($store);
        $entitlements = fn () => $this->app->make(EntitlementService::class);

        // No licence yet: the store keeps the package it came with.
        $this->assertSame(500, $entitlements()->limitFor('max_products'));
        $this->assertFalse($entitlements()->hasFeature('loyalty.points'));

        // Basic + loyalty + 5,000 products (+ a lower staff number, which never lowers the package's 5).
        $json = $this->licence($store, 'basic', [
            ['key' => 'loyalty.points', 'value' => true], ['key' => 'max_products', 'value' => 5000], ['key' => 'max_staff_accounts', 'value' => 2], ['key' => 'max_monthly_orders', 'value' => 'unlimited'],
        ]);
        $this->assertTrue($this->app->make(InstalledLicence::class)->install($json)->valid);
        $this->assertTrue($entitlements()->hasFeature('loyalty.points'));
        $this->assertSame(5000, $entitlements()->limitFor('max_products'));
        $this->assertSame(5, $entitlements()->limitFor('max_staff_accounts'));
        $this->assertTrue($entitlements()->isUnlimited('max_monthly_orders'));
        $this->assertSame(10, $entitlements()->limitFor('max_storage_gb'));

        // A licence for Business: its features; limits Business does not set stay unlimited, even with an add-on.
        $this->assertTrue($this->app->make(InstalledLicence::class)->install($this->licence($store, 'business', [['key' => 'max_products', 'value' => 100]]))->valid);
        $this->assertNull($entitlements()->limitFor('max_products'));
        $this->assertSame(
            (bool) DB::table('package_entitlements')->join('packages', 'packages.id', '=', 'package_entitlements.package_id')->where('packages.code', 'business')->where('key', 'reports.advanced')->value('boolean_value'),
            $entitlements()->hasFeature('reports.advanced'),
        );

        // The file is changed by hand: invalid, so the store is back on its own package (it never goes down).
        file_put_contents($this->path, str_replace('"business"', '"premium"', (string) file_get_contents($this->path)));
        Cache::flush();
        $this->assertSame(500, $entitlements()->limitFor('max_products'));
        $this->assertSame('bad_signature', $this->app->make(InstalledLicence::class)->check()?->code);
    }

    public function test_the_platform_ignores_licence_files(): void
    {
        $store = $this->store('basic');
        $this->app->make(TenantContext::class)->resolveToStore($store->id);
        file_put_contents($this->path, $this->licence($store, 'premium'));

        $this->assertNull($this->app->make(InstalledLicence::class)->check());
        $this->assertSame(500, $this->app->make(EntitlementService::class)->limitFor('max_products'));
    }

    public function test_licence_commands(): void
    {
        $store = $this->store('basic');
        $file = storage_path('framework/testing/issued-'.bin2hex(random_bytes(4)).'.json');

        // Platform: keygen refuses to replace a key without --force; issue writes the file.
        $this->artisan('licence:keygen')->assertFailed();
        $this->artisan('licence:keygen', ['--force' => true])->expectsOutputToContain('LICENCE_SIGNING_KEY=')->assertSuccessful();
        $this->artisan('licence:issue', ['store' => $store->id, '--addon' => ['loyalty.points', 'max_products=900'], '--domain' => ['alitraders.pk'], '--out' => $file])
            ->expectsOutputToContain('Package: basic + loyalty.points, max_products=900')->assertSuccessful();
        $this->assertFileExists($file);
        $this->artisan('licence:issue', ['store' => $store->id, '--addon' => ['nope'], '--out' => $file.'.x'])->assertFailed();
        $this->artisan('licence:install', ['file' => $file])->assertFailed(); // only on a store's own server

        // The store's own server.
        $this->single($store);
        $this->artisan('licence:status')->expectsOutputToContain('no licence yet')->assertFailed();
        $this->artisan('licence:issue', ['store' => $store->id])->assertFailed(); // only on the platform
        config(['app.url' => 'https://shop.other.pk']);
        $this->artisan('licence:install', ['file' => $file])->expectsOutputToContain('installed')->expectsOutputToContain('not one of the licence')->assertSuccessful();
        $this->artisan('licence:status')->expectsOutputToContain('The licence is valid.')->assertSuccessful();
        $this->artisan('licence:install', ['file' => __FILE__])->expectsOutputToContain('Not installed')->assertFailed();
        $this->artisan('licence:status')->assertSuccessful(); // the refused file did not replace it
        @unlink($file);
    }

    public function test_an_update_past_the_licences_updates_is_stopped(): void
    {
        $store = $this->store('basic');
        $json = $this->app->make(LicenceIssuer::class)->issue($store, 'Ali Traders', 'basic', [], [], '1.0', null)->document;
        $this->single($store);
        $this->app->make(InstalledLicence::class)->install($json);

        config(['edition.release' => 'v1.0.7']);
        $this->artisan('licence:status', ['--for-update' => true])->assertSuccessful();
        config(['edition.release' => 'v1.1.0']);
        $this->artisan('licence:status')->expectsOutputToContain('newer than the licence')->assertSuccessful(); // only a warning
        $this->artisan('licence:status', ['--for-update' => true])->expectsOutputToContain('Update stopped')->assertFailed();
        $this->artisan('licence:status', ['--for-update' => true, '--json' => true])->assertFailed();
    }

    public function test_super_admin_issues_and_downloads_a_licence(): void
    {
        $store = $this->store('basic');
        $admin = User::factory()->create(['platform_role' => 'super_admin']);
        $viewer = User::factory()->create(['platform_role' => 'read_only_auditor']);
        $base = "/api/v1/super-admin/stores/{$store->id}/licences";

        $this->actingAs($admin)->getJson($base)->assertOk()
            ->assertJsonPath('data.can_sign', true)
            ->assertJsonPath('data.public_keys', 1)
            ->assertJsonPath('data.defaults.package', 'basic')
            ->assertJsonPath('data.defaults.customer', 'Ali Traders')
            ->assertJsonPath('data.licences', []);

        $this->actingAs($admin)->postJson($base, ['customer' => 'Ali Traders', 'package' => 'basic', 'addons' => [['key' => 'loyalty.points', 'value' => 3]], 'domains' => []])
            ->assertStatus(422)->assertJsonPath('code', 'licence_not_valid');
        $made = $this->actingAs($admin)->postJson($base, [
            'customer' => 'Ali Traders', 'package' => 'business', 'addons' => [['key' => 'loyalty.points', 'value' => true]], 'domains' => ['alitraders.pk'], 'updates_until' => null,
        ])->assertCreated()->assertJsonPath('data.package', 'business')->json('data');
        $this->assertDatabaseHas('audit_logs', ['action' => 'super_admin.store.licence_issued', 'store_id' => $store->id]);

        $this->actingAs($viewer)->getJson($base)->assertOk()->assertJsonPath('data.licences.0.id', $made['id']);
        $this->actingAs($viewer)->get("{$base}/{$made['id']}/download")->assertForbidden();
        $this->actingAs($viewer)->postJson($base, ['customer' => 'X', 'package' => 'basic', 'addons' => [], 'domains' => []])->assertForbidden();

        $file = $this->actingAs($admin)->get("{$base}/{$made['id']}/download")->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertTrue((new LicenceVerifier)->verify((string) $file->getContent(), $store->id)->valid);
        // The signing key is never in the record or the audit log.
        $this->assertStringNotContainsString((string) config('licence.signing_key'), (string) json_encode(DB::table('store_licences')->get()).json_encode(DB::table('audit_logs')->get()));

        config(['licence.signing_key' => null]);
        $this->actingAs($admin)->getJson($base)->assertJsonPath('data.can_sign', false);
        $this->actingAs($admin)->postJson($base, ['customer' => 'Ali Traders', 'package' => 'basic', 'addons' => [], 'domains' => []])
            ->assertStatus(409)->assertJsonPath('code', 'licence_signing_not_set_up');
    }

    public function test_the_store_sees_and_replaces_its_licence_on_its_own_server_only(): void
    {
        $store = $this->store('basic');
        $owner = $this->owner($store);

        // The platform has no such screen.
        $this->actingAs($owner)->getJson('/api/v1/store/licence')->assertNotFound()->assertJsonPath('code', 'not_in_this_edition');
        $this->actingAs($owner)->get('/settings/licence')->assertNotFound();

        $json = $this->licence($store, 'business', [['key' => 'loyalty.points', 'value' => true]]);
        $this->single($store);
        $this->actingAs($owner)->getJson('/api/v1/store/licence')->assertOk()
            ->assertJsonPath('data.valid', false)->assertJsonPath('data.code', 'missing')->assertJsonPath('data.can_install', true);

        $this->actingAs($owner)->post('/api/v1/store/licence', ['file' => UploadedFile::fake()->createWithContent('bad.json', '{"x":1}')], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('code', 'licence_invalid');
        $this->actingAs($owner)->post('/api/v1/store/licence', ['file' => UploadedFile::fake()->createWithContent('licence.json', $json)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.valid', true)->assertJsonPath('data.licence.package', 'business')->assertJsonPath('data.package_name', 'Business');
        $this->assertDatabaseHas('audit_logs', ['action' => 'store.licence_installed', 'store_id' => $store->id]);
        $this->assertFileExists($this->path);

        // The admin's navigation follows the licence (Business + loyalty).
        $this->withoutVite();
        $page = $this->actingAs($owner)->get('/')->assertOk()->viewData('page');
        $this->assertSame('business', $page['props']['auth']['package']['code'] ?? null);
        $this->assertTrue($page['props']['auth']['features']['loyalty.points'] ?? false);
        $this->assertNull($page['props']['auth']['licence_problem']);

        // Staff without settings.manage may look, not replace.
        $viewer = User::factory()->create();
        $store->users()->attach($viewer, ['role_id' => $this->systemRole($store, 'staff')->id, 'status' => 'active']);
        $this->actingAs($viewer)->post('/api/v1/store/licence', ['file' => UploadedFile::fake()->createWithContent('licence.json', $json)], ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_an_invalid_licence_is_shown_to_the_admin_and_the_shop_stays_open(): void
    {
        $store = $this->store('basic');
        $owner = $this->owner($store);
        $this->single($store);
        $this->withoutVite();

        $page = $this->actingAs($owner)->get('/')->assertOk()->viewData('page');
        $this->assertSame('missing', $page['props']['auth']['licence_problem']['code']);
        $this->assertSame('basic', $page['props']['auth']['package']['code']);
    }
}
