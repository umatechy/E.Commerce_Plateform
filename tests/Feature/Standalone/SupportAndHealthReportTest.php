<?php

declare(strict_types=1);

namespace Tests\Feature\Standalone;

use App\Domain\Identity\Models\InvitationStatus;
use App\Domain\Identity\Models\StoreInvitation;
use App\Domain\Identity\Models\User;
use App\Domain\Licensing\Services\InstalledLicence;
use App\Domain\Licensing\Services\LicenceIssuer;
use App\Domain\Licensing\Services\LicenceSigner;
use App\Domain\Packages\Models\Package;
use App\Domain\Packages\Models\Subscription;
use App\Domain\Packages\Models\SubscriptionStatus;
use App\Domain\Standalone\Models\InstallationReport;
use App\Domain\Standalone\Models\StandaloneInstallation;
use App\Domain\Standalone\Models\SupportAccessGrant;
use App\Domain\Standalone\Services\HealthReporter;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\Support\TenantContext;
use Database\Seeders\PackageSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * ADR-006 §3.7 (Phase X5b) — on a store's own server the owner lets the
 * Umar Techy team in and out (D3) and decides on the daily health report
 * (D9); the platform receives the reports.
 */
final class SupportAndHealthReportTest extends TestCase
{
    use RefreshDatabase;

    private const SUPPORT = 'support@umartechy.example';

    private string $licencePath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, PackageSeeder::class]);
        $pair = sodium_crypto_sign_keypair();
        $public = sodium_crypto_sign_publickey($pair);
        config([
            'licence.signing_key' => base64_encode(sodium_crypto_sign_secretkey($pair)),
            'licence.public_keys' => [LicenceSigner::keyId($public) => base64_encode($public)],
            'licence.path' => $this->licencePath = storage_path('framework/testing/licence-'.bin2hex(random_bytes(4)).'.json'),
            'edition.support_email' => self::SUPPORT,
        ]);
        InstalledLicence::forget();
    }

    protected function tearDown(): void
    {
        @unlink($this->licencePath);
        InstalledLicence::forget();
        parent::tearDown();
    }

    private function store(): Store
    {
        $store = Store::factory()->create(['name' => 'Ali Traders']);
        Subscription::factory()->for($store)->for(Package::query()->where('code', 'basic')->firstOrFail())->create(['status' => SubscriptionStatus::Active]);

        return $store;
    }

    private function member(Store $store, string $role, ?string $email = null): User
    {
        $user = User::factory()->create($email ? ['email' => $email] : []);
        $store->users()->attach($user, ['role_id' => $this->systemRole($store, $role)->id, 'status' => 'active']);

        return $user;
    }

    private function single(Store $store): void
    {
        config(['edition.mode' => 'single', 'edition.store_id' => $store->id]);
        $this->app->make(TenantContext::class)->resolveToStore($store->id);
    }

    public function test_the_owner_lets_the_team_in_and_out_and_the_time_runs_out(): void
    {
        $store = $this->store();
        $owner = $this->member($store, 'owner');
        $manager = $this->member($store, 'administrator');

        // The platform has no such screen.
        $this->actingAs($owner)->getJson('/api/v1/store/support-access')->assertNotFound()->assertJsonPath('code', 'not_in_this_edition');

        $this->single($store);
        $this->actingAs($owner)->getJson('/api/v1/store/support-access')->assertOk()
            ->assertJsonPath('data.available', true)->assertJsonPath('data.on', false)->assertJsonPath('data.email', self::SUPPORT)->assertJsonPath('data.can_change', true);

        // Only the owner decides.
        $this->actingAs($manager)->getJson('/api/v1/store/support-access')->assertOk()->assertJsonPath('data.can_change', false);
        $this->actingAs($manager)->postJson('/api/v1/store/support-access', ['hours' => 24])->assertForbidden()->assertJsonPath('code', 'owner_only');
        $this->actingAs($owner)->postJson('/api/v1/store/support-access', ['hours' => 5])->assertStatus(422);

        // On: the team's address is invited as Administrator; it takes no seat.
        $this->actingAs($owner)->postJson('/api/v1/store/support-access', ['hours' => 24])->assertOk()
            ->assertJsonPath('data.on', true)->assertJsonPath('data.account', 'invited');
        $invitation = StoreInvitation::query()->withoutTenantScope()->where('pending_email', self::SUPPORT)->sole();
        $this->assertSame('administrator', $invitation->role->slug);
        $this->assertDatabaseHas('audit_logs', ['action' => 'store.support_access_granted', 'store_id' => $store->id]);

        // Off: the invitation is revoked.
        $this->actingAs($owner)->deleteJson('/api/v1/store/support-access')->assertOk()->assertJsonPath('data.on', false);
        $this->assertSame(InvitationStatus::Revoked, $invitation->fresh()->status);
        $this->assertSame('turned_off', SupportAccessGrant::query()->sole()->ended_reason);

        // The team has its account by now (it accepted an earlier invitation); on again, it is simply active.
        $support = $this->member($store, 'administrator', self::SUPPORT);
        DB::table('store_user')->where('user_id', $support->id)->update(['status' => 'suspended']);
        $this->actingAs($owner)->postJson('/api/v1/store/support-access', ['hours' => 72])->assertOk()->assertJsonPath('data.account', 'ready');
        $this->assertSame('active', DB::table('store_user')->where('user_id', $support->id)->value('status'));
        $this->assertSame(1, StoreInvitation::query()->withoutTenantScope()->where('email', self::SUPPORT)->count());

        // On again while on: longer, not a second grant.
        $this->actingAs($owner)->postJson('/api/v1/store/support-access', ['hours' => 168])->assertOk();
        $this->assertSame(1, SupportAccessGrant::query()->whereNull('ended_at')->count());

        // The time runs out: suspended and signed out.
        DB::table('user_sessions')->insert(['public_id' => (string) Str::ulid(), 'user_id' => $support->id, 'session_hash' => str_repeat('a', 64), 'created_at' => now(), 'last_seen_at' => now()]);
        $this->travel(169)->hours();
        $this->artisan('support-access:expire')->expectsOutputToContain('Support access ended: 1')->assertSuccessful();
        $this->assertSame('suspended', DB::table('store_user')->where('user_id', $support->id)->value('status'));
        $this->assertNotNull(DB::table('user_sessions')->where('user_id', $support->id)->value('revoked_at'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'store.support_access_expired', 'store_id' => $store->id]);
    }

    public function test_without_a_support_address_the_switch_is_off(): void
    {
        $store = $this->store();
        $owner = $this->member($store, 'owner');
        config(['edition.support_email' => null]);
        $this->single($store);

        $this->actingAs($owner)->getJson('/api/v1/store/support-access')->assertOk()->assertJsonPath('data.available', false);
        $this->actingAs($owner)->postJson('/api/v1/store/support-access', ['hours' => 24])->assertStatus(422)->assertJsonPath('code', 'support_access_not_possible');
    }

    public function test_the_support_account_takes_no_seat(): void
    {
        $store = $this->store();
        $owner = $this->member($store, 'owner');
        foreach (range(1, 5) as $_) {
            $this->member($store, 'staff'); // Basic: 5 seats, all taken
        }
        $this->single($store);

        $this->actingAs($owner)->postJson('/api/v1/store/support-access', ['hours' => 24])->assertOk()->assertJsonPath('data.on', true);
        $this->actingAs($owner)->getJson('/api/v1/team/summary')->assertOk()->assertJsonPath('data.seats.used', 5);
    }

    public function test_the_health_report_is_sent_only_with_the_owners_consent_and_has_no_personal_data(): void
    {
        $store = $this->store();
        $owner = $this->member($store, 'owner');
        $manager = $this->member($store, 'administrator');
        $licence = $this->app->make(LicenceIssuer::class)->issue($store, 'Ali Traders', 'basic', [], ['alitraders.pk'], null, null)->document;
        $this->single($store);
        $this->app->make(InstalledLicence::class)->install($licence);
        config(['edition.report_url' => 'https://platform.example/api/v1/public/installation-reports', 'edition.release' => 'v1.2.0']);
        // The platform takes the first report, then is busy.
        Http::fake(['platform.example/*' => Http::sequence()->push(['data' => ['received' => true]], 202)->push(['message' => 'Busy'], 503)]);

        // Not agreed: nothing leaves.
        $this->artisan('standalone:health-report')->expectsOutputToContain('Skipped')->assertSuccessful();
        Http::assertNothingSent();

        // What would be sent is shown first; the manager may look but not decide.
        $preview = $this->actingAs($manager)->getJson('/api/v1/store/health-report')->assertOk()
            ->assertJsonPath('data.consent', false)->assertJsonPath('data.configured', true)->assertJsonPath('data.can_change', false)->json('data.preview');
        $this->assertSame($store->id, $preview['store_id']);
        $this->assertSame('v1.2.0', $preview['release']);
        $text = json_encode($preview);
        foreach ([$owner->email, $manager->email, 'Ali Traders', 'alitraders.pk'] as $personal) {
            $this->assertStringNotContainsString($personal, (string) $text);
        }
        $this->actingAs($manager)->putJson('/api/v1/store/health-report', ['consent' => true])->assertForbidden();

        $this->actingAs($owner)->putJson('/api/v1/store/health-report', ['consent' => true])->assertOk()->assertJsonPath('data.consent', true);
        $this->assertDatabaseHas('audit_logs', ['action' => 'store.health_report_agreed', 'store_id' => $store->id]);
        $this->artisan('standalone:health-report')->expectsOutputToContain('Sent')->assertSuccessful();
        Http::assertSent(fn (ClientRequest $r) => $r->url() === 'https://platform.example/api/v1/public/installation-reports'
            && $r['report']['store_id'] === $store->id && $r['licence']['licence']['store_id'] === $store->id);
        $this->assertSame('sent', StandaloneInstallation::forStore($store->id)->last_report_result);

        // The platform answers an error: recorded, shown to the owner.
        $this->actingAs($owner)->postJson('/api/v1/store/health-report/send')->assertStatus(422)->assertJsonPath('data.result', 'failed');
        $this->actingAs($owner)->getJson('/api/v1/store/health-report')->assertJsonPath('data.last_report_result', 'failed');

        // Stopped again.
        $this->actingAs($owner)->putJson('/api/v1/store/health-report', ['consent' => false])->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'store.health_report_stopped']);
    }

    public function test_the_platform_keeps_a_report_only_from_a_licensed_store(): void
    {
        $store = $this->store();
        $licence = json_decode($this->app->make(LicenceIssuer::class)->issue($store, 'Ali Traders', 'basic', [], [], null, null)->document, true);
        $report = ['format' => 1, 'store_id' => $store->id, 'release' => 'v1.2.0', 'overall' => 'warning', 'checks' => ['backups' => 'warning', 'domains' => 'ok', 'Bad Key!' => 'ok'],
            'backup_age_hours' => 30, 'failed_jobs' => 2, 'log_errors_24h' => 4, 'disk_free_bytes' => 5_000_000_000, 'customer_email' => 'x@example.com'];

        $this->postJson('/api/v1/public/installation-reports', ['licence' => $licence, 'report' => $report])->assertStatus(202);
        $kept = InstallationReport::query()->sole();
        $this->assertSame('warning', $kept->overall_status);
        $this->assertSame(['backups' => 'warning', 'domains' => 'ok'], $kept->payload['checks']);
        $this->assertArrayNotHasKey('customer_email', $kept->payload); // only the known fields are kept

        // A changed licence, another store's report, a store the platform does not know.
        $changed = $licence;
        $changed['licence']['package'] = 'premium';
        $this->postJson('/api/v1/public/installation-reports', ['licence' => $changed, 'report' => $report])->assertStatus(422)->assertJsonPath('code', 'licence_bad_signature');
        $this->postJson('/api/v1/public/installation-reports', ['licence' => $licence, 'report' => [...$report, 'store_id' => $store->id + 1]])->assertStatus(422)->assertJsonPath('code', 'licence_other_store');
        $this->postJson('/api/v1/public/installation-reports', ['licence' => $licence, 'report' => [...$report, 'overall' => 'fine']])->assertStatus(422);

        // Super Admin sees the newest report beside the licence.
        $admin = User::factory()->create(['platform_role' => 'super_admin']);
        $this->actingAs($admin)->getJson("/api/v1/super-admin/stores/{$store->id}/licences")->assertOk()
            ->assertJsonPath('data.report.overall', 'warning')->assertJsonPath('data.report.failed_jobs', 2);

        // Reports are kept for a while, then removed.
        $this->travel(InstallationReport::KEEP_DAYS + 1)->days();
        $this->artisan('installations:prune-reports')->assertSuccessful();
        $this->assertSame(0, InstallationReport::query()->count());

        // A store's own server has no such address.
        config(['edition.mode' => 'single', 'edition.store_id' => $store->id]);
        $this->postJson('/api/v1/public/installation-reports', ['licence' => $licence, 'report' => $report])->assertNotFound();
    }

    public function test_the_report_builds_on_a_fresh_server(): void
    {
        $store = $this->store();
        $this->single($store);
        $report = $this->app->make(HealthReporter::class)->build();

        $this->assertSame(1, $report['format']);
        $this->assertContains($report['overall'], ['ok', 'warning', 'critical']);
        $this->assertNull($report['licence_id']);
        $this->assertSame('missing', $report['licence_status']);
        $this->assertNull($report['backup_age_hours']);
    }
}
