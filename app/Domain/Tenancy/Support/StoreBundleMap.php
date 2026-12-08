<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Support;

/**
 * ADR-006 §3.4 (Phase X2) — which of a store's tables travel in a store
 * bundle, the package a store takes from the platform to its own server.
 *
 * Every table with a store_id column is in exactly one list; a test
 * (StoreBundleMapTest) fails when a table is added without a decision, as
 * StoreDataMap does for deletion.
 *
 * - CONFIG:      what the team prepared — catalogue, look, settings, team,
 *                payment and delivery setup. In both modes (`new`, `move`).
 * - OPERATIONAL: what the running store did — customers, orders, payments,
 *                returns, messages. Only when a running store is moved.
 * - EXCLUDED:    never: Umar Techy's own billing and partner records, logs,
 *                short-lived tokens and caches, the marketplace (not in the
 *                Standalone Edition) and links that point at the platform.
 *
 * Module 20 §51: a move preserves the Store ID, domain mapping, products,
 * orders, customers, inventory, theme, content and subscription.
 */
final class StoreBundleMap
{
    public const MODE_NEW = 'new';

    public const MODE_MOVE = 'move';

    public const CONFIG = [
        // Catalogue (Modules 06–07).
        'attribute_sets', 'attributes', 'badges', 'brands', 'categories', 'category_attributes', 'collections',
        'product_attribute_values', 'product_images', 'product_relations', 'product_variants', 'products', 'tags',
        // Stock as prepared (Module 08); its history moves only with a running store.
        'inventories', 'warehouses', 'pickup_locations',
        // Look and content (Modules 05, 16–18).
        'content_pages', 'content_translations', 'redirects', 'seo_settings', 'store_media',
        'store_theme_publications', 'store_themes', 'starter_template_applications',
        // Settings, tax, delivery, payments, messages (Modules 11–14, 21).
        'store_settings', 'setting_revisions', 'tax_classes', 'tax_rates',
        'shipping_methods', 'shipping_rates', 'shipping_zones', 'courier_accounts',
        'payment_provider_accounts', 'messaging_accounts', 'messaging_templates', 'notification_templates',
        // Selling tools as configured (Modules 09, 15, 28).
        'promotions', 'promotion_targets', 'coupons', 'customer_groups', 'customer_tags',
        'marketing_automations', 'marketing_segments', 'loyalty_programs',
        'affiliate_programs', 'affiliate_program_versions',
        // Team, address, package and history.
        'roles', 'store_user', 'domains', 'subscriptions', 'store_lifecycle_events', 'audit_logs',
        // The store's own API integrations (Module 31).
        'developer_applications', 'api_keys', 'webhook_subscriptions',
    ];

    public const OPERATIONAL = [
        'customers', 'customer_addresses', 'customer_notes', 'customer_tag_assignments', 'customer_merges', 'wishlist_items',
        'carts', 'cart_items',
        'orders', 'order_items', 'order_promotions', 'order_timeline_events', 'order_number_sequences', 'promotion_usages',
        'payments', 'payment_attempts', 'payment_transactions', 'payment_reconciliation_items',
        'shipments', 'shipment_items', 'shipment_tracking_events',
        'return_requests', 'return_request_items', 'return_request_photos', 'return_guest_links',
        'stock_movements', 'stock_reservations', 'stock_receipts', 'stock_receipt_lines', 'stock_transfers', 'stock_transfer_lines',
        'store_credit_accounts', 'store_credit_entries', 'store_credit_lots',
        'loyalty_accounts', 'loyalty_entries', 'loyalty_order_awards',
        'affiliates', 'affiliate_clicks', 'affiliate_commissions', 'affiliate_adjustments', 'affiliate_payouts',
        'campaigns', 'campaign_recipients', 'marketing_automation_sends',
        // Unsubscribes must follow the customers, or the store would message people who said no.
        'notification_suppressions', 'notification_messages',
        'product_reviews', 'support_tickets', 'support_messages',
        'pwa_push_subscriptions', 'pwa_daily_stats', 'usage_counters',
    ];

    public const EXCLUDED = [
        // Umar Techy's billing of the store and its partner program (Module 29, 28).
        'invoices', 'invoice_payments', 'credit_notes', 'billing_credits', 'payment_notices',
        'reseller_commissions', 'reseller_stores',
        // The marketplace registry lives on the platform (ADR-006 §3.3).
        'app_installations', 'app_authorization_codes',
        // Platform records about the store.
        'backups', 'store_bundle_exports', 'store_licences', 'installation_reports', 'store_deletions', 'store_requests', 'store_health_snapshots', 'security_events', 'help_feedback',
        // The Installations register: the platform's own record of the store's server (Phase X6).
        'installations', 'installation_events', 'installation_fees',
        // The own server's choices, made there by its owner (Phase X5b).
        'support_access_grants', 'standalone_installations',
        // Logs, caches and in-flight work, rebuilt by the new installation.
        'api_request_logs', 'client_errors', 'idempotency_keys', 'outbox_events', 'report_exports',
        'notification_delivery_attempts', 'webhook_delivery_attempts', 'payment_webhook_events', 'shipment_webhook_events',
        // Short-lived links whose tokens were sent from the platform.
        'store_invitations', 'customer_password_resets', 'customer_email_verifications',
    ];

    /**
     * Rows of a listed table that are not the store's own: Umar Techy's
     * billing attempts, tickets the store opened with Umar Techy support,
     * the store's own audit chain only, and the current subscription only.
     *
     * @var array<string, list<array{0: string, 1: string, 2?: mixed}>>
     */
    public const ROW_FILTERS = [
        'payment_attempts' => [['invoice_id', 'null'], ['platform_account_id', 'null']],
        'support_tickets' => [['desk', '=', 'store']],
    ];

    /**
     * Counters on prepared rows that summarise what a running store did. A
     * new store starts without its trial orders, reviews and coupon uses,
     * so they start at zero: table => [column => value].
     *
     * @var array<string, array<string, int>>
     */
    public const NEW_STORE_RESETS = [
        'coupons' => ['used_count' => 0],
        'promotions' => ['used_count' => 0],
        'products' => ['rating_total' => 0, 'review_count' => 0],
        'inventories' => ['reserved' => 0],
    ];

    /**
     * Tables without store_id that belong to the store through a parent row:
     * table => [column, parent table]. They follow their parent's list.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const CHILDREN = [
        'attribute_set_items' => ['attribute_set_id', 'attribute_sets'],
        'attribute_values' => ['attribute_id', 'attributes'],
        'collection_product' => ['collection_id', 'collections'],
        'permission_role' => ['role_id', 'roles'],
        'product_badge' => ['product_id', 'products'],
        'product_category' => ['product_id', 'products'],
        'product_tag' => ['product_id', 'products'],
    ];

    /**
     * Platform reference rows the store points to. They exist on every
     * installation (seeded with the release), with IDs of their own, so the
     * bundle names them by a natural key and the import maps the IDs:
     * table => [natural key, [[referring table, column], ...]].
     *
     * @var array<string, array{0: string, 1: list<array{0: string, 1: string}>}>
     */
    public const REFERENCES = [
        'permissions' => ['key', [['permission_role', 'permission_id']]],
        'themes' => ['key', [['store_themes', 'theme_id']]],
        'packages' => ['code', [['subscriptions', 'package_id'], ['subscriptions', 'scheduled_package_id']]],
    ];

    /** The tables a bundle of this mode carries (store_id tables, children excluded). */
    public static function tablesFor(string $mode): array
    {
        return match ($mode) {
            self::MODE_NEW => self::CONFIG,
            self::MODE_MOVE => [...self::CONFIG, ...self::OPERATIONAL],
            default => throw new \InvalidArgumentException("A bundle is \"new\" or \"move\", not \"{$mode}\"."),
        };
    }

    /** @return list<string> */
    public static function childrenFor(string $mode): array
    {
        $tables = self::tablesFor($mode);

        return array_keys(array_filter(self::CHILDREN, fn (array $child) => in_array($child[1], $tables, true)));
    }
}
