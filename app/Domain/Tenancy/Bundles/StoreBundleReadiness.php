<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Bundles;

use App\Domain\Domains\Models\Domain;
use App\Domain\Domains\Models\DomainType;
use App\Domain\Storefront\Services\StorefrontSetupService;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\Support\TenantContext;

/**
 * ADR-006 §3.4 — a store leaves the platform only when it is ready to sell on
 * its own server, so the team never has to finish it there. Built on the
 * store's own setup checklist (StorefrontSetupService), with stricter rules:
 * what is optional for a store on the platform is required for a bundle.
 */
final class StoreBundleReadiness
{
    /** Setup checks that must be done before a bundle is made. */
    private const REQUIRED = ['business_info', 'products', 'subscription', 'categories', 'branding', 'payment_methods', 'policies'];

    /** Shown, not blocking: some stores sell only digital goods, or have their reasons. */
    private const ADVISED = ['shipping', 'warehouse', 'seo'];

    public function __construct(
        private readonly StorefrontSetupService $setup,
        private readonly TenantContext $context,
    ) {}

    /**
     * @return array{ready: bool, checks: list<array{key: string, required: bool, done: bool, message: string}>}
     */
    public function check(Store $store): array
    {
        $checklist = $this->context->asStore($store->id, fn () => $this->setup->checklist($store, exceptOwnDomain: true));
        $byKey = [];
        foreach ($checklist as $check) {
            $byKey[$check['key']] = $check;
        }

        // A store closed here for a move has had its subscription cancelled by the closing (Module 03 §35):
        // that is expected, and on its own server the licence decides what it may use (ADR-006 D11).
        $closedHere = ! $store->isOperational();
        $checks = [];
        foreach ([...self::REQUIRED, ...self::ADVISED] as $key) {
            if (! isset($byKey[$key])) {
                continue;
            }
            $required = in_array($key, self::REQUIRED, true) && ! ($key === 'subscription' && $closedHere);
            $message = $key === 'subscription' && $closedHere
                ? 'Subscription: ended when the store was closed here. On its own server the licence decides its package.'
                : $byKey[$key]['message'];
            $checks[] = ['key' => $key, 'required' => $required, 'done' => (bool) $byKey[$key]['done'], 'message' => $message];
        }

        // The store runs on the customer's own domain (ADR-006 §3.2): it must be known before the bundle is made.
        $checks[] = [
            'key' => 'own_domain',
            'required' => true,
            'done' => Domain::query()->withoutTenantScope()->where('store_id', $store->id)->where('domain_type', DomainType::CustomDomain->value)->exists(),
            'message' => 'The customer’s own domain, added under Settings → Domains (it goes live on the store’s own server).',
        ];

        return [
            'ready' => collect($checks)->every(fn (array $check) => ! $check['required'] || $check['done']),
            'checks' => $checks,
        ];
    }
}
