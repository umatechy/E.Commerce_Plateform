<?php

declare(strict_types=1);

namespace App\Domain\Domains\Services;

/**
 * ADR-006 §3.6 (Phase X5) — before and after a store goes live on its own
 * server: do the shop's addresses point to this server, and can the shop
 * send email from its domain without landing in spam (SPF, DKIM, DMARC; MX
 * to receive replies). Read-only: it only looks DNS up.
 *
 * Each row: key, label, state (pass | fail | warn | skip), required, detail.
 * "Required" rows stop a go-live; the others are advice.
 */
final class DomainDnsCheck
{
    public function __construct(
        private readonly DnsResolverContract $dns,
        private readonly MxResolverContract $mx,
    ) {}

    /**
     * @param  string  $domain  the shop's domain, e.g. alitraders.pk
     * @param  string|null  $adminHost  the admin address, e.g. admin.alitraders.pk
     * @param  string|null  $expectedIp  this server's public IPv4, when known
     * @param  list<string>  $dkimSelectors  the DKIM selectors the mail provider shows
     * @param  string|null  $mailFromDomain  the domain of MAIL_FROM_ADDRESS (when it is this domain, SPF is required)
     * @return list<array{key: string, label: string, state: string, required: bool, detail: string}>
     */
    public function run(string $domain, ?string $adminHost, ?string $expectedIp, array $dkimSelectors = [], ?string $mailFromDomain = null): array
    {
        $domain = strtolower(trim($domain, ". \t"));
        $rows = [];

        foreach (array_filter([
            ['shop', 'Shop address', $domain, true],
            ['www', 'www address', "www.{$domain}", false],
            ['admin', 'Admin address', $adminHost !== null ? strtolower($adminHost) : null, true],
        ], fn (array $r) => $r[2] !== null && $r[2] !== '') as [$key, $label, $host, $required]) {
            $rows[] = $this->pointing($key, "{$label} ({$host})", $host, $required, $expectedIp);
        }

        $sendsFromHere = $mailFromDomain !== null && strtolower($mailFromDomain) === $domain;
        $rows[] = $this->spf($domain, $sendsFromHere);
        $rows[] = $this->dkim($domain, $dkimSelectors);
        $rows[] = $this->dmarc($domain);
        $rows[] = $this->mailExchangers($domain);

        return $rows;
    }

    /** Whether any required row failed. @param list<array{state: string, required: bool}> $rows */
    public static function blocks(array $rows): bool
    {
        foreach ($rows as $row) {
            if ($row['required'] && $row['state'] === 'fail') {
                return true;
            }
        }

        return false;
    }

    /** @return array{key: string, label: string, state: string, required: bool, detail: string} */
    private function pointing(string $key, string $label, string $host, bool $required, ?string $expectedIp): array
    {
        $ips = $this->dns->lookupARecords($host);
        if ($ips === []) {
            return $this->row($key, $label, 'fail', $required, "No A record: at the registrar, point {$host} to this server".($expectedIp ? " ({$expectedIp})" : '').'.');
        }
        if ($expectedIp === null) {
            return $this->row($key, $label, 'warn', $required, 'Points to '.implode(', ', $ips).'. Give this server\'s address (--ip) to check it is this server.');
        }
        if (! in_array($expectedIp, $ips, true)) {
            return $this->row($key, $label, 'fail', $required, 'Points to '.implode(', ', $ips).", not to this server ({$expectedIp}).");
        }
        if (count($ips) > 1) {
            return $this->row($key, $label, 'warn', $required, 'Points here and also to '.implode(', ', array_diff($ips, [$expectedIp])).': remove the other address, or some visitors reach the old site.');
        }

        return $this->row($key, $label, 'pass', $required, "Points to this server ({$expectedIp}).");
    }

    /** @return array{key: string, label: string, state: string, required: bool, detail: string} */
    private function spf(string $domain, bool $required): array
    {
        $spf = array_values(array_filter($this->dns->lookupTxtRecords($domain), fn (string $t) => str_starts_with(strtolower(trim($t)), 'v=spf1')));
        $label = 'SPF (who may send email for the domain)';
        if ($spf === []) {
            return $this->row('spf', $label, $required ? 'fail' : 'warn', $required, 'No SPF record. Add the TXT record your mail provider gives (it starts with v=spf1), or order emails may go to spam.');
        }
        if (count($spf) > 1) {
            return $this->row('spf', $label, 'fail', $required, 'There are '.count($spf).' SPF records; mail servers then ignore all of them. Merge them into one.');
        }
        $record = strtolower(trim($spf[0]));
        if (str_contains($record, '+all') || preg_match('/(^|\s)all(\s|$)/', $record)) {
            return $this->row('spf', $label, 'fail', $required, 'The SPF record ends with "+all": anyone may send email as this domain. Use "~all" or "-all".');
        }

        return $this->row('spf', $label, 'pass', $required, $spf[0]);
    }

    /** @param list<string> $selectors @return array{key: string, label: string, state: string, required: bool, detail: string} */
    private function dkim(string $domain, array $selectors): array
    {
        $label = 'DKIM (emails signed for the domain)';
        $selectors = array_values(array_filter(array_map(fn ($s) => strtolower(trim((string) $s)), $selectors)));
        if ($selectors === []) {
            return $this->row('dkim', $label, 'skip', false, 'Not checked: give the DKIM selector your mail provider shows (--dkim-selector).');
        }
        $missing = [];
        foreach ($selectors as $selector) {
            $found = array_filter($this->dns->lookupTxtRecords("{$selector}._domainkey.{$domain}"), fn (string $t) => str_contains(strtolower($t), 'p='));
            if ($found === []) {
                $missing[] = $selector;
            }
        }

        return $missing === []
            ? $this->row('dkim', $label, 'pass', false, 'Found for '.implode(', ', $selectors).'.')
            : $this->row('dkim', $label, 'warn', false, 'No DKIM key at '.implode(', ', array_map(fn ($s) => "{$s}._domainkey.{$domain}", $missing)).'. Add the record your mail provider gives.');
    }

    /** @return array{key: string, label: string, state: string, required: bool, detail: string} */
    private function dmarc(string $domain): array
    {
        $label = 'DMARC (what to do with forged email)';
        $records = array_values(array_filter($this->dns->lookupTxtRecords("_dmarc.{$domain}"), fn (string $t) => str_starts_with(strtolower(trim($t)), 'v=dmarc1')));
        if ($records === []) {
            return $this->row('dmarc', $label, 'warn', false, "No DMARC record. Add a TXT record at _dmarc.{$domain}, for example: v=DMARC1; p=none; rua=mailto:<your address>.");
        }
        preg_match('/(?:^|;)\s*p\s*=\s*(none|quarantine|reject)/i', $records[0], $m);
        $policy = strtolower($m[1] ?? '');

        return $policy === ''
            ? $this->row('dmarc', $label, 'warn', false, 'The DMARC record has no policy (p=none, quarantine or reject).')
            : $this->row('dmarc', $label, 'pass', false, "Policy: {$policy}.");
    }

    /** @return array{key: string, label: string, state: string, required: bool, detail: string} */
    private function mailExchangers(string $domain): array
    {
        $mx = $this->mx->lookupMxRecords($domain);

        return $mx === []
            ? $this->row('mx', 'MX (receiving email)', 'warn', false, 'No MX record: replies from customers to the shop\'s address cannot arrive.')
            : $this->row('mx', 'MX (receiving email)', 'pass', false, 'Mail goes to '.implode(', ', array_column($mx, 'host')).'.');
    }

    /** @return array{key: string, label: string, state: string, required: bool, detail: string} */
    private function row(string $key, string $label, string $state, bool $required, string $detail): array
    {
        return ['key' => $key, 'label' => $label, 'state' => $state, 'required' => $required, 'detail' => $detail];
    }
}
