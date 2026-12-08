<?php

declare(strict_types=1);

namespace App\Domain\Domains\Services;

/**
 * ADR-006 §3.6 (Phase X5): mail exchangers of a domain, for the email DNS
 * check. Apart from DnsResolverContract so the fakes of that contract stay
 * as they are.
 */
interface MxResolverContract
{
    /** @return list<array{host: string, priority: int}> sorted by priority */
    public function lookupMxRecords(string $hostname): array;
}
