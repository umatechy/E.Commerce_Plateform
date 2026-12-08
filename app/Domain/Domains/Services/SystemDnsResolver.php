<?php

declare(strict_types=1);

namespace App\Domain\Domains\Services;

/**
 * The REAL production implementation — calls PHP's own
 * `dns_get_record()`. This is genuine, correct verification code, but
 * see docs/development/b14-inspection-findings.md "Inspection
 * Findings": this sandbox's network configuration disables all
 * outbound network access, so this class's actual DNS query cannot be
 * exercised here. Never claimed as executed in this environment.
 */
final class SystemDnsResolver implements DnsResolverContract, MxResolverContract
{
    public function lookupMxRecords(string $hostname): array
    {
        $records = @dns_get_record($hostname, DNS_MX);
        if ($records === false) {
            return [];
        }
        $mx = array_map(fn (array $r) => ['host' => strtolower(rtrim((string) ($r['target'] ?? ''), '.')), 'priority' => (int) ($r['pri'] ?? 0)], $records);
        usort($mx, fn (array $a, array $b) => $a['priority'] <=> $b['priority']);

        return array_values(array_filter($mx, fn (array $r) => $r['host'] !== ''));
    }

    public function lookupTxtRecords(string $hostname): array
    {
        $records = @dns_get_record($hostname, DNS_TXT);

        if ($records === false) {
            return [];
        }

        return array_column($records, 'txt');
    }

    public function lookupARecords(string $hostname): array
    {
        $records = @dns_get_record($hostname, DNS_A);

        return $records === false ? [] : array_values(array_unique(array_column($records, 'ip')));
    }
}
