<?php

declare(strict_types=1);

namespace Tests\Feature\Domains;

use App\Domain\Domains\Services\DnsResolverContract;
use App\Domain\Domains\Services\DomainDnsCheck;
use App\Domain\Domains\Services\MxResolverContract;
use App\Domain\Tenancy\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * ADR-006 §3.6 (Phase X5) — "Check domain and email": the addresses point to
 * this server; SPF, DKIM, DMARC and MX for the shop's email.
 */
final class DomainDnsCheckTest extends TestCase
{
    use RefreshDatabase;

    /** @param array<string, list<string>> $a @param array<string, list<string>> $txt @param array<string, list<array{host: string, priority: int}>> $mx */
    private function dns(array $a, array $txt = [], array $mx = []): void
    {
        $fake = new class($a, $txt, $mx) implements DnsResolverContract, MxResolverContract
        {
            public function __construct(private array $a, private array $txt, private array $mx) {}

            public function lookupTxtRecords(string $hostname): array
            {
                return $this->txt[$hostname] ?? [];
            }

            public function lookupARecords(string $hostname): array
            {
                return $this->a[$hostname] ?? [];
            }

            public function lookupMxRecords(string $hostname): array
            {
                return $this->mx[$hostname] ?? [];
            }
        };
        $this->app->instance(DnsResolverContract::class, $fake);
        $this->app->instance(MxResolverContract::class, $fake);
    }

    /** @return array<string, array{key: string, label: string, state: string, required: bool, detail: string}> */
    private function check(?string $ip = '203.0.113.7', array $selectors = ['default'], ?string $from = 'alitraders.pk'): array
    {
        $rows = $this->app->make(DomainDnsCheck::class)->run('AliTraders.pk', 'admin.alitraders.pk', $ip, $selectors, $from);

        return array_column($rows, null, 'key');
    }

    public function test_a_domain_set_up_well_passes_everything(): void
    {
        $this->dns(
            ['alitraders.pk' => ['203.0.113.7'], 'www.alitraders.pk' => ['203.0.113.7'], 'admin.alitraders.pk' => ['203.0.113.7']],
            ['alitraders.pk' => ['google-site-verification=x', 'v=spf1 include:_spf.mail.example ~all'], 'default._domainkey.alitraders.pk' => ['v=DKIM1; k=rsa; p=MIIB'], '_dmarc.alitraders.pk' => ['v=DMARC1; p=quarantine; rua=mailto:dmarc@alitraders.pk']],
            ['alitraders.pk' => [['host' => 'mx1.mail.example', 'priority' => 10]]],
        );
        $rows = $this->check();

        $this->assertSame(['pass'], array_values(array_unique(array_column($rows, 'state'))));
        $this->assertFalse(DomainDnsCheck::blocks(array_values($rows)));
        $this->assertSame('Policy: quarantine.', $rows['dmarc']['detail']);
    }

    public function test_addresses_that_point_elsewhere_block_and_say_where(): void
    {
        $this->dns(['alitraders.pk' => ['198.51.100.1'], 'www.alitraders.pk' => ['203.0.113.7', '198.51.100.1']]);
        $rows = $this->check();

        $this->assertSame('fail', $rows['shop']['state']);
        $this->assertStringContainsString('198.51.100.1, not to this server (203.0.113.7)', $rows['shop']['detail']);
        $this->assertSame('fail', $rows['admin']['state']);
        $this->assertStringContainsString('No A record', $rows['admin']['detail']);
        $this->assertSame('warn', $rows['www']['state']); // advised, and also points to the old server
        $this->assertFalse($rows['www']['required']);
        $this->assertTrue(DomainDnsCheck::blocks(array_values($rows)));
    }

    public function test_without_the_servers_address_it_lists_where_the_domain_points(): void
    {
        $this->dns(['alitraders.pk' => ['198.51.100.1'], 'admin.alitraders.pk' => ['198.51.100.1']]);
        $rows = $this->check(null, from: null); // mail from another domain: no SPF needed here

        $this->assertSame('warn', $rows['shop']['state']);
        $this->assertFalse(DomainDnsCheck::blocks(array_values($rows)));
    }

    public function test_email_records_that_would_send_mail_to_spam(): void
    {
        $this->dns(
            ['alitraders.pk' => ['203.0.113.7'], 'admin.alitraders.pk' => ['203.0.113.7']],
            ['alitraders.pk' => ['v=spf1 a ~all', 'v=spf1 include:other ~all'], '_dmarc.alitraders.pk' => ['v=DMARC1; rua=mailto:x@alitraders.pk']],
        );
        $rows = $this->check();
        $this->assertSame('fail', $rows['spf']['state']);
        $this->assertStringContainsString('2 SPF records', $rows['spf']['detail']);
        $this->assertTrue($rows['spf']['required']); // the shop sends from this domain
        $this->assertSame('warn', $rows['dkim']['state']);
        $this->assertSame('warn', $rows['dmarc']['state']);
        $this->assertSame('warn', $rows['mx']['state']);

        $this->dns(['alitraders.pk' => ['203.0.113.7']], ['alitraders.pk' => ['v=spf1 +all']]);
        $this->assertStringContainsString('anyone may send', $this->check()['spf']['detail']);
        $this->dns(['alitraders.pk' => ['203.0.113.7']], ['alitraders.pk' => ['v=spf1 a all']]);
        $this->assertSame('fail', $this->check()['spf']['state']);

        // Mail sent from another domain: SPF here is only advice; DKIM unchecked without a selector.
        $this->dns(['alitraders.pk' => ['203.0.113.7']]);
        $rows = $this->check(selectors: [], from: 'mailer.example');
        $this->assertSame('warn', $rows['spf']['state']);
        $this->assertFalse($rows['spf']['required']);
        $this->assertSame('skip', $rows['dkim']['state']);
    }

    public function test_the_command_takes_the_stores_own_domain_and_exits_1_when_not_ready(): void
    {
        $this->dns(['shop.alitraders.pk' => ['203.0.113.7'], 'admin.shop.alitraders.pk' => ['203.0.113.7']], ['shop.alitraders.pk' => ['v=spf1 mx ~all']]);
        $store = Store::factory()->create();
        DB::table('domains')->insert([
            'public_id' => (string) str()->ulid(), 'store_id' => $store->id, 'hostname' => 'shop.alitraders.pk', 'normalized_hostname' => 'shop.alitraders.pk',
            'domain_type' => 'custom_domain', 'status' => 'active', 'is_primary' => true, 'ssl_status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->artisan('domains:check-dns')->expectsOutputToContain('Give the shop')->assertFailed(); // the platform has no "the store"
        config(['edition.mode' => 'single', 'edition.store_id' => $store->id, 'app.url' => 'https://admin.shop.alitraders.pk']);
        $this->artisan('domains:check-dns', ['--ip' => '203.0.113.7'])->expectsOutputToContain('The addresses are ready.')->assertSuccessful();
        $this->artisan('domains:check-dns', ['--ip' => '198.51.100.9'])->expectsOutputToContain('Not ready')->assertFailed();
        $this->artisan('domains:check-dns', ['--ip' => 'not-an-ip'])->assertFailed();
        $this->artisan('domains:check-dns', ['domain' => 'shop.alitraders.pk', '--json' => true, '--ip' => '203.0.113.7'])->expectsOutputToContain('"ok": true')->assertSuccessful();
    }

    public function test_the_database_commands_only_run_on_a_stores_own_server(): void
    {
        $this->artisan('store:db-snapshot', ['file' => storage_path('framework/testing/x.sql')])->assertFailed();
        $this->artisan('store:db-restore', ['file' => storage_path('framework/testing/x.sql'), '--force' => true])->assertFailed();

        $store = Store::factory()->create();
        config(['edition.mode' => 'single', 'edition.store_id' => $store->id]);
        // A file that is not a finished dump is never loaded; nothing runs without --force.
        $file = storage_path('framework/testing/half-'.bin2hex(random_bytes(3)).'.sql');
        file_put_contents($file, "CREATE TABLE x (id int);\n");
        $this->artisan('store:db-restore', ['file' => $file, '--force' => true])->expectsOutputToContain('No complete database file')->assertFailed();
        file_put_contents($file, "-- Dump completed on 2026-12-08\n");
        $this->artisan('store:db-restore', ['file' => $file])->expectsOutputToContain('--force')->assertFailed();
        @unlink($file);
        $this->assertTrue(Schema::hasTable('stores'));
    }
}
