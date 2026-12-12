<?php

declare(strict_types=1);

namespace Tests\Feature\Tenancy;

use App\Domain\Catalog\Models\Product;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Models\Customer;
use App\Domain\Payments\Models\PaymentProviderAccount;
use App\Domain\Tenancy\Bundles\StoreBundleException;
use App\Domain\Tenancy\Bundles\StoreBundleExporter;
use App\Domain\Tenancy\Bundles\StoreBundleImporter;
use App\Domain\Tenancy\Bundles\StoreBundleReadiness;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\Support\StoreBundleMap;
use Database\Seeders\PackageSeeder;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * ADR-006 §3.4, Phase X2 — a store leaves the platform as an encrypted
 * bundle and arrives on its own installation whole: same Store ID, same
 * rows, its files, its payment accounts working under the new server's key.
 */
final class StoreBundleTest extends TestCase
{
    use RefreshDatabase;

    private string $out;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PackageSeeder::class);
        Storage::fake('public');
        $this->out = storage_path('framework/testing/bundles-'.bin2hex(random_bytes(4)));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->out);
        parent::tearDown();
    }

    /** A running demo store: catalogue, pictures, a customer, a domain and a payment account. */
    private function runningStore(): Store
    {
        $this->artisan('demo:store', ['--email' => 'owner.bundle@example.com', '--customer-email' => 'buyer.bundle@example.com', '--name' => 'Bundle Shop'])->assertSuccessful();
        $store = Store::query()->where('name', 'Bundle Shop')->firstOrFail();

        DB::table('domains')->insert([
            'public_id' => (string) str()->ulid(), 'store_id' => $store->id, 'hostname' => 'bundle-shop.example', 'normalized_hostname' => 'bundle-shop.example',
            'domain_type' => 'custom_domain', 'status' => 'verification_required', 'is_primary' => false, 'ssl_status' => 'none', 'created_at' => now(), 'updated_at' => now(),
        ]);
        if (! DB::table('domains')->where('store_id', $store->id)->where('domain_type', 'platform_subdomain')->exists()) {
            DB::table('domains')->insert([
                'public_id' => (string) str()->ulid(), 'store_id' => $store->id, 'hostname' => 'bundle-shop.stores.example', 'normalized_hostname' => 'bundle-shop.stores.example',
                'domain_type' => 'platform_subdomain', 'status' => 'active', 'is_primary' => true, 'ssl_status' => 'active', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        PaymentProviderAccount::query()->withoutGlobalScopes()->create([
            'store_id' => $store->id, 'provider' => 'jazzcash', 'environment' => 'sandbox', 'is_enabled' => true,
            'credentials' => ['merchant_id' => 'MC-TEST-1', 'password' => 'not-a-real-secret'], 'credential_hints' => ['merchant_id' => 'MC-…1'],
        ]);

        return $store;
    }

    /** @return array<string, int> rows per bundled table, for this store */
    private function counts(Store $store, string $mode): array
    {
        $counts = [];
        foreach (StoreBundleMap::tablesFor($mode) as $table) {
            $query = DB::table($table)->where($table === 'audit_logs' ? 'chain_key' : 'store_id', $table === 'audit_logs' ? "store:{$store->id}" : $store->id);
            foreach (StoreBundleMap::ROW_FILTERS[$table] ?? [] as $f) {
                $f[1] === 'null' ? $query->whereNull($f[0]) : $query->where($f[0], $f[1], $f[2]);
            }
            $counts[$table] = $query->count();
        }

        return $counts;
    }

    /** Empties the database of this store, as a fresh installation would be. */
    private function wipe(Store $store): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        foreach ([...StoreBundleMap::CONFIG, ...StoreBundleMap::OPERATIONAL, ...StoreBundleMap::EXCLUDED] as $table) {
            DB::table($table)->delete();
        }
        foreach (array_keys(StoreBundleMap::CHILDREN) as $table) {
            DB::table($table)->delete();
        }
        DB::table('stores')->delete();
        DB::table('users')->delete();
        DB::table('audit_chain_heads')->delete();
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
        Storage::fake('public');
    }

    /** The new server has its own APP_KEY. */
    private function newServerKey(): void
    {
        $key = 'base64:'.base64_encode(Encrypter::generateKey('aes-256-cbc'));
        config(['app.key' => $key]);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
    }

    public function test_every_store_table_has_a_bundle_decision(): void
    {
        $storeTables = collect(Schema::getTables())->pluck('name')
            ->filter(fn (string $t) => Schema::hasColumn($t, 'store_id'))->values()->all();
        $lists = [...StoreBundleMap::CONFIG, ...StoreBundleMap::OPERATIONAL, ...StoreBundleMap::EXCLUDED];

        $this->assertSame([], array_values(array_diff($storeTables, $lists)), 'add the new table to StoreBundleMap');
        $this->assertSame([], array_values(array_diff($lists, $storeTables)), 'StoreBundleMap names a table that does not exist');
        $this->assertCount(count(array_unique($lists)), $lists, 'a table is in two lists');
        foreach (StoreBundleMap::CHILDREN as $child => [$column, $parent]) {
            $this->assertTrue(Schema::hasColumn($child, $column), "{$child}.{$column}");
            $this->assertContains($parent, [...StoreBundleMap::CONFIG, ...StoreBundleMap::OPERATIONAL]);
        }
    }

    public function test_a_store_that_is_not_finished_does_not_leave_the_platform(): void
    {
        $store = Store::factory()->create();
        $check = app(StoreBundleReadiness::class)->check($store);

        $this->assertFalse($check['ready']);
        $missing = collect($check['checks'])->filter(fn ($c) => $c['required'] && ! $c['done'])->pluck('key')->all();
        $this->assertContains('products', $missing);
        $this->assertContains('own_domain', $missing);

        $this->expectException(StoreBundleException::class);
        app(StoreBundleExporter::class)->export($store, 'new', $this->out);
    }

    public function test_a_running_store_moves_whole_to_its_own_installation(): void
    {
        $store = $this->runningStore();
        $before = $this->counts($store, 'move');
        $product = Product::query()->withoutTenantScope()->where('store_id', $store->id)->where('sku', 'DEMO-ATR-001')->firstOrFail();
        $image = DB::table('product_images')->where('product_id', $product->id)->first();
        $picture = Storage::disk('public')->get($image->path);
        // Phase X7: its smaller copies travel with it.
        $copies = collect(json_decode((string) $image->sizes, true))->mapWithKeys(fn ($path) => [$path => Storage::disk('public')->get($path)]);
        $this->assertNotEmpty($copies);
        $owner = User::query()->where('email', 'owner.bundle@example.com')->firstOrFail();
        $ownerHash = $owner->password;
        $creator = $store->created_by_user_id;

        // Module 20 §51: closed on the platform for the move.
        DB::table('stores')->where('id', $store->id)->update(['status' => 'cancelled', 'closed_at' => now()]);
        $result = app(StoreBundleExporter::class)->export($store, 'move', $this->out, skipReadiness: true);
        $this->assertFileExists($result['path']);
        $this->assertStringNotContainsString('not-a-real-secret', (string) file_get_contents($result['path']), 'the bundle is encrypted');

        $this->wipe($store);
        // A new server has none of the files: they must come from the bundle.
        Storage::disk('public')->delete([$image->path, ...$copies->keys()->all()]);
        $this->newServerKey();
        config(['edition.mode' => 'single', 'edition.store_id' => $store->id]);

        $imported = app(StoreBundleImporter::class)->import($result['path'], $result['key']);

        $this->assertSame($store->id, $imported['store']['id']);
        $this->assertSame($before, $this->counts($store, 'move'));
        $this->assertGreaterThan(0, $before['customers']);
        // Open again, on its own server.
        $this->assertDatabaseHas('stores', ['id' => $store->id, 'slug' => $store->slug, 'status' => 'active', 'closed_at' => null]);
        // Pictures and their files.
        $this->assertDatabaseHas('product_images', ['id' => $image->id, 'path' => $image->path]);
        $this->assertSame($picture, Storage::disk('public')->get($image->path));
        foreach ($copies as $path => $bytes) {
            $this->assertSame($bytes, Storage::disk('public')->get($path), $path);
        }
        // The payment account works under the new server's key.
        $account = PaymentProviderAccount::query()->withoutGlobalScopes()->where('store_id', $store->id)->sole();
        $this->assertSame('not-a-real-secret', $account->credentials['password']);
        // The owner keeps the password; two-step sign-in is set up again.
        $owner = User::query()->where('email', 'owner.bundle@example.com')->sole();
        $this->assertSame($ownerHash, $owner->password);
        $this->assertNull($owner->mfa_confirmed_at);
        // The domain is live on its own server; Umar Techy does not bill the store.
        $this->assertDatabaseHas('domains', ['store_id' => $store->id, 'hostname' => 'bundle-shop.example', 'status' => 'active', 'is_primary' => true]);
        // The platform subdomain the store had there is switched off on its own server.
        $this->assertDatabaseMissing('domains', ['store_id' => $store->id, 'domain_type' => 'platform_subdomain', 'status' => 'active']);
        $this->assertDatabaseHas('subscriptions', ['store_id' => $store->id, 'status' => 'active']);
        // The storefront serves it.
        $this->getJson('/api/v1/storefront/products', ['X-Store-Slug' => $store->slug])->assertOk()->assertJsonCount(15, 'data.products');
        if ($creator !== null && $creator !== $owner->id) {
            $this->assertDatabaseHas('users', ['id' => $creator, 'name' => 'Umar Techy team', 'password' => null]);
        }
    }

    public function test_a_new_store_takes_its_catalogue_and_settings_but_no_customers_or_orders(): void
    {
        $store = $this->runningStore();
        $promotion = \App\Domain\Promotions\Models\Promotion::factory()->create(['store_id' => $store->id, 'requires_coupon' => true, 'used_count' => 3]);
        \App\Domain\Promotions\Models\Coupon::factory()->create(['store_id' => $store->id, 'promotion_id' => $promotion->id, 'code' => 'WELCOME', 'code_normalized' => 'WELCOME', 'used_count' => 7]);

        $result = app(StoreBundleExporter::class)->export($store, 'new', $this->out, skipReadiness: true);
        $this->wipe($store);
        config(['edition.mode' => 'single', 'edition.store_id' => $store->id]);
        app(StoreBundleImporter::class)->import($result['path'], $result['key']);

        $this->assertSame(15, Product::query()->withoutTenantScope()->where('store_id', $store->id)->count());
        $this->assertSame(0, Customer::query()->withoutTenantScope()->where('store_id', $store->id)->count());
        $this->assertSame(0, DB::table('orders')->count());
        $this->assertSame(0, (int) DB::table('coupons')->where('code', 'WELCOME')->value('used_count'));
        $this->assertSame(0, (int) DB::table('promotions')->where('id', $promotion->id)->value('used_count'));
        $this->assertTrue(User::query()->where('email', 'owner.bundle@example.com')->exists());
    }

    public function test_a_wrong_key_or_a_changed_file_imports_nothing(): void
    {
        $store = $this->runningStore();
        $result = app(StoreBundleExporter::class)->export($store, 'new', $this->out, skipReadiness: true);
        $this->wipe($store);
        config(['edition.mode' => 'single', 'edition.store_id' => $store->id]);

        try {
            app(StoreBundleImporter::class)->import($result['path'], \App\Domain\Tenancy\Bundles\BundleCipher::newKey());
            $this->fail('A wrong key was accepted.');
        } catch (StoreBundleException $e) {
            $this->assertStringContainsString('key is wrong', $e->getMessage());
        }

        $bytes = (string) file_get_contents($result['path']);
        $bytes[intdiv(strlen($bytes), 2)] = chr(ord($bytes[intdiv(strlen($bytes), 2)]) ^ 1);
        file_put_contents($result['path'], $bytes);
        try {
            app(StoreBundleImporter::class)->import($result['path'], $result['key']);
            $this->fail('A changed file was accepted.');
        } catch (StoreBundleException) {
        }

        $this->assertFalse(DB::table('stores')->exists());
    }

    public function test_the_import_refuses_the_wrong_installation(): void
    {
        $store = $this->runningStore();
        $result = app(StoreBundleExporter::class)->export($store, 'new', $this->out, skipReadiness: true);

        $refused = function (string $expected) use ($result) {
            try {
                app(StoreBundleImporter::class)->import($result['path'], $result['key']);
                $this->fail("Imported where it should say: {$expected}");
            } catch (StoreBundleException $e) {
                $this->assertStringContainsString($expected, $e->getMessage());
            }
        };

        $refused('PLATFORM_MODE=single');
        config(['edition.mode' => 'single', 'edition.store_id' => $store->id + 1]);
        $refused("PLATFORM_STORE_ID={$store->id}");
        config(['edition.store_id' => $store->id]);
        $refused('already holds a store');
    }

    public function test_super_admin_makes_downloads_and_removes_a_bundle_and_the_key_is_never_kept(): void
    {
        $store = $this->runningStore();
        $admin = User::factory()->create(['platform_role' => 'super_admin']);
        $viewer = User::factory()->create(['platform_role' => 'read_only_auditor']);
        \Illuminate\Support\Facades\File::ensureDirectoryExists(\App\Domain\Tenancy\Models\StoreBundleExport::directory());
        $base = "/api/v1/super-admin/stores/{$store->id}/bundles";

        // The demo store has no logo yet: not ready, and the reason is listed.
        $this->actingAs($admin)->getJson($base)->assertOk()
            ->assertJsonPath('data.readiness.ready', false)
            ->assertJsonPath('data.can_move', false);
        $this->actingAs($admin)->postJson($base, ['mode' => 'new'])->assertStatus(422)->assertJsonPath('code', 'bundle_not_possible');

        // Finished: a logo in the published theme and policies.
        $theme = \App\Domain\Theme\Models\StoreTheme::query()->withoutTenantScope()->where('store_id', $store->id)->firstOrFail();
        $config = $theme->published_config;
        $config['branding']['logo_url'] = '/storage/logo.png';
        $theme->forceFill(['published_config' => $config])->save();
        DB::table('content_pages')->insert(['store_id' => $store->id, 'slug' => 'returns', 'title' => 'Returns', 'body' => 'Returns within 7 days.', 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        \Illuminate\Support\Facades\Cache::flush();
        $this->actingAs($admin)->getJson($base)->assertOk()->assertJsonPath('data.readiness.ready', true);

        // A running store does not move while it is open here.
        $this->actingAs($admin)->postJson($base, ['mode' => 'move'])->assertStatus(422)->assertJsonPath('code', 'bundle_not_possible');

        $made = $this->actingAs($admin)->postJson($base, ['mode' => 'new'])->assertCreated()->json('data');
        $this->assertSame(43, strlen($made['key']));
        $export = \App\Domain\Tenancy\Models\StoreBundleExport::query()->where('public_id', $made['export']['id'])->sole();
        $this->assertFileExists($export->path());
        // The key is in that one answer only.
        $this->assertStringNotContainsString($made['key'], (string) json_encode(DB::table('store_bundle_exports')->get()));
        $this->assertStringNotContainsString($made['key'], (string) json_encode(DB::table('audit_logs')->get()));
        $this->assertDatabaseHas('audit_logs', ['action' => 'super_admin.store.bundle_exported', 'store_id' => $store->id]);

        // Support staff may look but not download or make.
        $this->actingAs($viewer)->getJson($base)->assertOk()->assertJsonPath('data.exports.0.id', $export->public_id);
        $this->actingAs($viewer)->get("{$base}/{$export->public_id}/download")->assertForbidden();
        $this->actingAs($viewer)->postJson($base, ['mode' => 'new'])->assertForbidden();

        $this->actingAs($admin)->get("{$base}/{$export->public_id}/download")->assertOk()->assertDownload($export->file_name);
        $this->assertSame(1, $export->refresh()->download_count);

        $this->actingAs($admin)->deleteJson("{$base}/{$export->public_id}")->assertOk()->assertJsonPath('data.available', false);
        $this->assertFileDoesNotExist($export->path());
        $this->actingAs($admin)->get("{$base}/{$export->public_id}/download")->assertStatus(410);
    }

    public function test_a_moved_store_is_kept_on_the_platform_thirty_days_then_archived(): void
    {
        $store = $this->runningStore();
        $admin = User::factory()->create(['platform_role' => 'super_admin']);
        \Illuminate\Support\Facades\File::ensureDirectoryExists(\App\Domain\Tenancy\Models\StoreBundleExport::directory());
        $theme = \App\Domain\Theme\Models\StoreTheme::query()->withoutTenantScope()->where('store_id', $store->id)->firstOrFail();
        $config = $theme->published_config;
        $config['branding']['logo_url'] = '/storage/logo.png';
        $theme->forceFill(['published_config' => $config])->save();
        DB::table('content_pages')->insert(['store_id' => $store->id, 'slug' => 'returns', 'title' => 'Returns', 'body' => 'Returns within 7 days.', 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        \Illuminate\Support\Facades\Cache::flush();
        $lifecycle = app(\App\Domain\Tenancy\Services\StoreLifecycleService::class);
        $lifecycle->close($store, 'moving_platform', null, $admin, true);
        $this->assertTrue($store->refresh()->retention_ends_at->greaterThan(now()->addDays(89)));
        $base = "/api/v1/super-admin/stores/{$store->id}/bundles";

        // A "new" bundle changes nothing: the store does not leave the platform with it.
        $this->actingAs($admin)->getJson($base)->assertOk()->assertJsonPath('data.moved_keep_days', 30);
        $this->actingAs($admin)->postJson($base, ['mode' => 'new'])->assertCreated()->assertJsonPath('data.kept_until', null);
        $this->assertTrue($store->refresh()->retention_ends_at->greaterThan(now()->addDays(89)));

        // The move: its copy here is kept 30 days, with no reminder to the owner (their shop runs on its own server).
        $made = $this->actingAs($admin)->postJson($base, ['mode' => 'move'])->assertCreated()->json('data');
        $store->refresh();
        $this->assertSame($store->retention_ends_at->toIso8601String(), $made['kept_until']);
        $this->assertEqualsWithDelta(now()->addDays(30)->getTimestamp(), $store->retention_ends_at->getTimestamp(), 5);
        $this->assertNotNull($store->retention_reminded_at);
        $this->assertDatabaseHas('store_lifecycle_events', ['store_id' => $store->id, 'action' => 'moved', 'actor_user_id' => $admin->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'store.moved', 'store_id' => $store->id]);

        // A second move bundle never lengthens it.
        $this->travel(5)->days();
        $this->actingAs($admin)->postJson($base, ['mode' => 'move'])->assertCreated()->assertJsonPath('data.kept_until', null);
        $this->assertSame(1, DB::table('store_lifecycle_events')->where('store_id', $store->id)->where('action', 'moved')->count());

        // Still in its period: the owner may reopen here if the move does not go ahead.
        $this->artisan('stores:lifecycle')->assertSuccessful();
        $this->assertSame(\App\Domain\Tenancy\Models\StoreStatus::Cancelled, $store->refresh()->status);

        $this->travel(26)->days();
        $this->artisan('stores:lifecycle')->assertSuccessful();
        $this->assertSame(\App\Domain\Tenancy\Models\StoreStatus::Archived, $store->refresh()->status);
    }

    public function test_a_store_on_legal_hold_keeps_its_full_period_when_moved(): void
    {
        $store = $this->runningStore();
        $admin = User::factory()->create(['platform_role' => 'super_admin']);
        $lifecycle = app(\App\Domain\Tenancy\Services\StoreLifecycleService::class);
        $lifecycle->close($store, 'moving_platform', null, $admin, true);
        $lifecycle->setLegalHold($store, true, 'Court order', $admin);
        $until = $store->refresh()->retention_ends_at->toIso8601String();

        $this->artisan('stores:export', ['store' => (string) $store->id, '--mode' => 'move', '--out' => $this->out, '--force' => true])
            ->doesntExpectOutputToContain('keeps this store')
            ->assertSuccessful();
        $this->assertSame($until, $store->refresh()->retention_ends_at->toIso8601String());
        $this->assertFalse($lifecycle->keepAfterMove($store, null));

        $lifecycle->setLegalHold($store, false, 'Order lifted', $admin);
        $this->artisan('stores:export', ['store' => (string) $store->id, '--mode' => 'move', '--out' => $this->out, '--force' => true])
            ->expectsOutputToContain('keeps this store')
            ->assertSuccessful();
        $this->assertEqualsWithDelta(now()->addDays(30)->getTimestamp(), $store->refresh()->retention_ends_at->getTimestamp(), 5);
    }

    public function test_bundle_files_are_removed_after_their_keeping_time(): void
    {
        $store = $this->runningStore();
        $result = app(StoreBundleExporter::class)->export($store, 'new', \App\Domain\Tenancy\Models\StoreBundleExport::directory(), skipReadiness: true);
        $export = \App\Domain\Tenancy\Models\StoreBundleExport::query()->create([
            'store_id' => $store->id, 'mode' => 'new', 'file_name' => basename($result['path']), 'size_bytes' => 1, 'sha256' => str_repeat('a', 64),
            'row_count' => 1, 'file_count' => 0, 'expires_at' => now()->addDays(7),
        ]);

        $this->artisan('stores:prune-bundles')->assertSuccessful();
        $this->assertFileExists($export->path());

        $this->travel(8)->days();
        $this->artisan('stores:prune-bundles')->assertSuccessful();
        $this->assertFileDoesNotExist($export->path());
        $this->assertNotNull($export->refresh()->file_removed_at);
    }

    public function test_the_commands_export_with_a_key_shown_once_and_import_it(): void
    {
        $store = $this->runningStore();

        $this->artisan('stores:export', ['store' => $store->slug, '--check' => true])->assertFailed();
        $this->artisan('stores:export', ['store' => (string) $store->id, '--mode' => 'move', '--out' => $this->out, '--force' => true])
            ->expectsOutputToContain('Close the store on the platform first')
            ->assertFailed();
        DB::table('stores')->where('id', $store->id)->update(['status' => 'cancelled']);
        $this->artisan('stores:export', ['store' => (string) $store->id, '--mode' => 'move', '--out' => $this->out, '--force' => true])
            ->expectsOutputToContain('Bundle key — shown this once')
            ->assertSuccessful();
        $files = glob($this->out.'/*.utbundle');
        $this->assertCount(1, $files);

        $this->app->detectEnvironment(fn () => 'production');
        $this->artisan('stores:export', ['store' => (string) $store->id, '--out' => $this->out, '--force' => true])->assertFailed();
    }
}
