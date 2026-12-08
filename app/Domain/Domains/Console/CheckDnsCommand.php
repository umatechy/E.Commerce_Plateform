<?php

declare(strict_types=1);

namespace App\Domain\Domains\Console;

use App\Domain\Domains\Models\DomainStatus;
use App\Domain\Domains\Models\DomainType;
use App\Domain\Domains\Services\DomainDnsCheck;
use App\Domain\Tenancy\Support\Edition;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * ADR-006 §3.6 (Phase X5) — "Check domain and email" for a store's own
 * server (the team's VS Code task runs it on the server):
 *
 *   php artisan domains:check-dns [alitraders.pk] --ip=1.2.3.4 --dkim-selector=default
 *
 * Without a domain it takes the store's primary own domain (Standalone
 * Edition). The server's address comes from --ip, else SHOP_PUBLIC_IPV4.
 * Exit 1 when a required record is wrong (the shop or admin address).
 */
final class CheckDnsCommand extends Command
{
    protected $signature = 'domains:check-dns
        {domain? : The shop\'s domain (default: the store\'s own domain)}
        {--ip= : This server\'s public IPv4 (default: SHOP_PUBLIC_IPV4)}
        {--admin= : The admin address (default: the host of APP_URL)}
        {--dkim-selector=* : DKIM selector(s) the mail provider shows}
        {--json : As JSON, for scripts}';

    protected $description = 'Check that a shop\'s domain points to this server and its email records (SPF, DKIM, DMARC, MX)';

    public function handle(DomainDnsCheck $check): int
    {
        $domain = $this->argument('domain') ?: $this->storeDomain();
        if ($domain === null || $domain === '') {
            $this->error('Give the shop\'s domain: php artisan domains:check-dns <domain>.');

            return self::FAILURE;
        }
        $ip = $this->option('ip') ?: config('domains.shop_ipv4');
        if ($ip !== null && $ip !== '' && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            $this->error("\"{$ip}\" is not an IPv4 address.");

            return self::FAILURE;
        }
        $admin = $this->option('admin') ?: $this->adminHost($domain);
        $from = strtolower((string) substr((string) strrchr((string) config('mail.from.address'), '@'), 1)) ?: null;

        $rows = $check->run((string) $domain, $admin, $ip ?: null, (array) $this->option('dkim-selector'), $from);
        $blocks = DomainDnsCheck::blocks($rows);

        if ($this->option('json')) {
            $this->line((string) json_encode(['domain' => $domain, 'admin' => $admin, 'ip' => $ip ?: null, 'ok' => ! $blocks, 'checks' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $blocks ? self::FAILURE : self::SUCCESS;
        }

        $marks = ['pass' => '<fg=green>✓ ok</>', 'fail' => '<fg=red>✗ fix</>', 'warn' => '<fg=yellow>! check</>', 'skip' => '<fg=gray>– skipped</>'];
        $this->line("Domain <options=bold>{$domain}</>".($ip ? ", this server {$ip}" : ''));
        $this->table(['', 'Check', 'Result'], array_map(fn (array $r) => [$marks[$r['state']], $r['label'].($r['required'] ? '' : ' (advised)'), $r['detail']], $rows));
        $blocks
            ? $this->error('Not ready: fix the rows marked "fix". DNS changes can take a few hours to reach everyone.')
            : $this->info('The addresses are ready.'.(collect($rows)->contains('state', 'warn') ? ' Look at the rows marked "check" for email.' : ''));

        return $blocks ? self::FAILURE : self::SUCCESS;
    }

    private function storeDomain(): ?string
    {
        if (! Edition::isSingleStore()) {
            return null;
        }

        return DB::table('domains')->where('store_id', Edition::storeId())
            ->where('domain_type', DomainType::CustomDomain->value)
            ->whereNotIn('status', [DomainStatus::Removed->value, DomainStatus::Disabled->value])
            ->orderByDesc('is_primary')->orderBy('id')->value('normalized_hostname');
    }

    private function adminHost(string $domain): string
    {
        $host = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));

        // Only the admin address of this domain; APP_URL of a developer's machine says nothing about it.
        return $host !== '' && str_ends_with($host, '.'.$domain) ? $host : "admin.{$domain}";
    }
}
