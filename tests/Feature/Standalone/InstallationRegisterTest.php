<?php

declare(strict_types=1);

namespace Tests\Feature\Standalone;

use App\Domain\Identity\Models\User;
use App\Domain\Monitoring\Services\CriticalAlertNotifier;
use App\Domain\Standalone\Models\Installation;
use App\Domain\Standalone\Models\InstallationReport;
use App\Domain\Tenancy\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * ADR-006 §3.8 (Phase X6) — Super Admin's Installations register: each
 * store on its own server, what the team did there, its fees (decision D7)
 * and the alerts when its health report says critical or stops.
 */
final class InstallationRegisterTest extends TestCase
{
    use RefreshDatabase;

    private function admin(string $role = 'super_admin'): User
    {
        return User::factory()->create(['platform_role' => $role]);
    }

    private function registered(Store $store, array $extra = []): Installation
    {
        $this->actingAs($this->admin())->postJson("/api/v1/super-admin/stores/{$store->id}/installation", [
            'customer_name' => 'Ali Traders', 'shop_domain' => 'alitraders.pk', 'hosting' => 'customer', 'hosting_provider' => 'Hostinger', ...$extra,
        ])->assertCreated();

        return Installation::query()->where('store_id', $store->id)->sole();
    }

    private function report(Store $store, string $overall, array $checks = []): void
    {
        InstallationReport::query()->create([
            'store_id' => $store->id, 'licence_id' => '01JLICENCE00000000000000AB', 'release' => 'v1.2.0', 'overall_status' => $overall,
            'payload' => ['overall' => $overall, 'checks' => $checks, 'failed_jobs' => 0], 'received_at' => now(),
        ]);
    }

    public function test_the_team_registers_a_store_and_records_what_it_did_there(): void
    {
        $store = Store::factory()->create(['name' => 'Ali Traders']);
        $admin = $this->admin();

        $this->actingAs($admin)->getJson("/api/v1/super-admin/stores/{$store->id}/installation")->assertOk()
            ->assertJsonPath('data.installation', null)->assertJsonPath('data.defaults.customer_name', 'Ali Traders');

        // Only a host name for the shop; https only for the admin.
        $this->actingAs($admin)->postJson("/api/v1/super-admin/stores/{$store->id}/installation", ['customer_name' => 'Ali Traders', 'shop_domain' => 'alitraders.pk/shop', 'hosting' => 'customer'])
            ->assertStatus(422)->assertJsonValidationErrors('shop_domain');
        $this->actingAs($admin)->postJson("/api/v1/super-admin/stores/{$store->id}/installation", ['customer_name' => 'Ali Traders', 'shop_domain' => 'alitraders.pk', 'admin_url' => 'http://admin.alitraders.pk', 'hosting' => 'customer'])
            ->assertStatus(422)->assertJsonValidationErrors('admin_url');

        $this->actingAs($admin)->postJson("/api/v1/super-admin/stores/{$store->id}/installation", [
            'customer_name' => 'Ali Traders', 'shop_domain' => 'https://AliTraders.pk/', 'admin_url' => 'https://admin.alitraders.pk', 'hosting' => 'customer', 'hosting_provider' => 'Hostinger',
        ])->assertCreated()->assertJsonPath('data.installation.status', 'preparing')->assertJsonPath('data.installation.shop_domain', 'alitraders.pk');
        $this->actingAs($admin)->postJson("/api/v1/super-admin/stores/{$store->id}/installation", ['customer_name' => 'X', 'shop_domain' => 'x.pk', 'hosting' => 'customer'])
            ->assertStatus(409);
        $this->assertDatabaseHas('audit_logs', ['action' => 'super_admin.installation.registered', 'store_id' => $store->id]);

        // An update needs the release; a note needs words.
        $events = "/api/v1/super-admin/stores/{$store->id}/installation/events";
        $this->actingAs($admin)->postJson($events, ['kind' => 'installed'])->assertStatus(422)->assertJsonPath('code', 'installation_event_refused');
        $this->actingAs($admin)->postJson($events, ['kind' => 'note'])->assertStatus(422);

        $this->actingAs($admin)->postJson($events, ['kind' => 'installed', 'release' => 'v1.1.0', 'happened_at' => now()->subDays(3)->toIso8601String()])->assertOk()
            ->assertJsonPath('data.installation.status', 'live')->assertJsonPath('data.installation.release', 'v1.1.0');
        $this->actingAs($admin)->postJson($events, ['kind' => 'updated', 'release' => 'v1.2.0'])->assertOk()->assertJsonPath('data.installation.release', 'v1.2.0');
        $this->actingAs($admin)->postJson($events, ['kind' => 'rolled_back', 'release' => 'v1.1.0', 'note' => 'Checkout broke on their PHP'])->assertOk()
            ->assertJsonPath('data.installation.release', 'v1.1.0')
            ->assertJsonPath('data.events.0.kind', 'rolled_back')->assertJsonPath('data.events.0.by', $admin->name)
            ->assertJsonCount(3, 'data.events');
        $installation = Installation::query()->sole();
        $this->assertTrue($installation->installed_at->lt(now()->subDays(2)));
        $this->assertDatabaseHas('audit_logs', ['action' => 'super_admin.installation.updated', 'store_id' => $store->id]);

        // Changed details; retired, then back.
        $this->actingAs($admin)->putJson("/api/v1/super-admin/stores/{$store->id}/installation", ['hosting' => 'umar_techy', 'hosting_provider' => '', 'expects_reports' => true])->assertOk()
            ->assertJsonPath('data.installation.hosting', 'umar_techy')->assertJsonPath('data.installation.hosting_provider', null)->assertJsonPath('data.installation.expects_reports', true);
        $this->actingAs($admin)->postJson("/api/v1/super-admin/stores/{$store->id}/installation/retire")->assertOk()
            ->assertJsonPath('data.installation.status', 'retired')->assertJsonPath('data.installation.expects_reports', false);
        $this->actingAs($admin)->postJson($events, ['kind' => 'updated', 'release' => 'v1.3.0'])->assertStatus(422);
        $this->actingAs($admin)->postJson("/api/v1/super-admin/stores/{$store->id}/installation/reinstate")->assertOk()->assertJsonPath('data.installation.status', 'live');
    }

    public function test_fees_follow_d7_and_need_the_billing_role(): void
    {
        $store = Store::factory()->create();
        $this->registered($store);
        $fees = "/api/v1/super-admin/stores/{$store->id}/installation/fees";
        $billing = $this->admin('billing_admin');
        $operations = $this->admin('operations_admin');

        // The register is "stores"; fees are "billing".
        $this->actingAs($operations)->postJson($fees, ['kind' => 'one_time', 'description' => 'Store set-up', 'amount_minor' => 15000000])->assertForbidden();
        $this->actingAs($billing)->putJson("/api/v1/super-admin/stores/{$store->id}/installation", ['notes' => 'x'])->assertForbidden();

        // Bug and security fixes are free: there is no fee for an update.
        $this->actingAs($billing)->postJson($fees, ['kind' => 'update', 'description' => 'v1.2.0', 'amount_minor' => 500000])->assertStatus(422)->assertJsonPath('code', 'installation_fee_refused');

        $this->actingAs($billing)->postJson($fees, ['kind' => 'one_time', 'description' => 'Store set-up and installation', 'amount_minor' => 15000000, 'due_on' => '2026-12-31'])->assertCreated()
            ->assertJsonPath('data.fees.0.status', 'due')->assertJsonPath('data.fees.0.currency', strtoupper((string) config('billing.currency')));
        $this->actingAs($billing)->postJson($fees, ['kind' => 'one_time', 'description' => 'Again', 'amount_minor' => 100])->assertStatus(422);
        $this->actingAs($billing)->postJson($fees, ['kind' => 'change', 'description' => 'Wholesale price lists (add-on)', 'amount_minor' => 4000000])->assertCreated();
        $this->actingAs($billing)->postJson($fees, ['kind' => 'change', 'description' => 'Nothing', 'amount_minor' => 0])->assertStatus(422);

        $this->actingAs($billing)->getJson('/api/v1/super-admin/installations?attention=fees_due')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.fees_due.0.amount_minor', 19000000);

        [$change, $oneTime] = $this->actingAs($billing)->getJson("/api/v1/super-admin/stores/{$store->id}/installation")->json('data.fees');
        $this->actingAs($billing)->postJson("{$fees}/{$oneTime['id']}/paid", [])->assertStatus(422);
        $this->actingAs($billing)->postJson("{$fees}/{$oneTime['id']}/paid", ['reference' => 'HBL transfer 88213'])->assertOk()->assertJsonPath('data.fees.1.status', 'paid');
        $this->actingAs($billing)->postJson("{$fees}/{$oneTime['id']}/waive")->assertStatus(422); // already paid
        $this->actingAs($billing)->postJson("{$fees}/{$change['id']}/waive")->assertOk()->assertJsonPath('data.fees.0.status', 'waived');
        $this->assertDatabaseHas('audit_logs', ['action' => 'super_admin.installation.fee_paid', 'store_id' => $store->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'super_admin.installation.fee_waived', 'store_id' => $store->id]);
        $this->actingAs($billing)->getJson('/api/v1/super-admin/installations?attention=fees_due')->assertJsonCount(0, 'data');
    }

    public function test_the_register_lists_every_installation_with_its_report_and_licence(): void
    {
        $ali = Store::factory()->create(['name' => 'Ali Traders']);
        $sara = Store::factory()->create(['name' => 'Sara Fabrics']);
        $this->registered($ali);
        $this->registered($sara, ['customer_name' => 'Sara Fabrics', 'shop_domain' => 'sarafabrics.com', 'hosting' => 'umar_techy']);
        Installation::query()->where('store_id', $ali->id)->update(['status' => 'live', 'release' => 'v1.2.0', 'installed_at' => now()->subDays(10), 'expects_reports' => true]);
        $this->report($ali, 'ok');
        $this->travel(1)->minutes();
        $this->report($ali, 'critical', ['disk' => 'critical', 'backups' => 'ok']);

        $viewer = $this->admin('read_only_auditor');
        $all = $this->actingAs($viewer)->getJson('/api/v1/super-admin/installations')->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('meta.counts.live', 1)->assertJsonPath('meta.counts.preparing', 1)->assertJsonPath('meta.counts.problem', 1)
            ->json('data');
        $this->assertSame('Ali Traders', $all[0]['customer_name']);
        $this->assertSame('critical', $all[0]['report']['overall']);
        $this->assertSame('critical', $all[0]['problem']);
        $this->assertNull($all[1]['report']);

        $this->actingAs($viewer)->getJson('/api/v1/super-admin/installations?hosting=umar_techy')->assertJsonCount(1, 'data')->assertJsonPath('data.0.shop_domain', 'sarafabrics.com');
        $this->actingAs($viewer)->getJson('/api/v1/super-admin/installations?q=fabric')->assertJsonCount(1, 'data');
        $this->actingAs($viewer)->getJson('/api/v1/super-admin/installations?attention=problem')->assertJsonCount(1, 'data')->assertJsonPath('data.0.store_id', $ali->id);
        // Reading only.
        $this->actingAs($viewer)->postJson("/api/v1/super-admin/stores/{$ali->id}/installation/events", ['kind' => 'note', 'note' => 'x'])->assertForbidden();

        // A store's own server has no register.
        config(['edition.mode' => 'single', 'edition.store_id' => $ali->id]);
        $this->actingAs($this->admin())->getJson('/api/v1/super-admin/installations')->assertNotFound();
    }

    public function test_an_alert_when_a_server_reports_critical_or_goes_silent_once_a_day(): void
    {
        $critical = Store::factory()->create();
        $silent = Store::factory()->create();
        $fine = Store::factory()->create();
        $notAsked = Store::factory()->create();
        foreach ([$critical, $silent, $fine, $notAsked] as $store) {
            $this->registered($store, ['shop_domain' => "shop{$store->id}.pk"]);
        }
        Installation::query()->update(['status' => 'live', 'release' => 'v1.2.0', 'installed_at' => now()->subDays(10), 'expects_reports' => true]);
        Installation::query()->where('store_id', $notAsked->id)->update(['expects_reports' => false]);
        $this->report($critical, 'critical', ['disk' => 'critical', 'backups' => 'warning']);
        $this->report($fine, 'warning');
        DB::table('installation_reports')->insert(['store_id' => $silent->id, 'licence_id' => 'x', 'release' => 'v1.2.0', 'overall_status' => 'ok', 'payload' => '{}', 'received_at' => now()->subDays(3)]);

        $this->artisan('installations:watch')->expectsOutputToContain('Installation alerts raised: 2')->assertSuccessful();
        $alerts = DB::table('outbox_events')->where('event_type', 'installation.alert')->pluck('payload')->map(fn ($p) => json_decode((string) $p, true));
        $this->assertCount(2, $alerts);
        $this->assertSame(['Critical: disk.', 'No report since'], [$alerts->firstWhere('summary', 'A store’s own server reports a critical problem')['reason'], substr($alerts->firstWhere('summary', 'A store’s own server stopped sending its health report')['reason'], 0, 15)]);

        // Not again the same day.
        $this->artisan('installations:watch')->expectsOutputToContain('Installation alerts raised: 0')->assertSuccessful();

        // The alert reaches platform staff as a critical alert.
        app(CriticalAlertNotifier::class)->route('installation.alert', $alerts->first());
        $this->assertTrue(DB::table('notification_messages')->where('source_event_type', 'installation.alert')->exists());
    }
}
