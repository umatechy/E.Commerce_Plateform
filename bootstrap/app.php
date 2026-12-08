<?php

use App\Http\Middleware\AttemptCustomerAuthentication;
use App\Http\Middleware\EnsureCustomerPrincipal;
use App\Http\Middleware\EnsureStaffPrincipal;
use App\Http\Middleware\EnsureSuperAdminImpersonation;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\ResolveTenantContext;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

// Laravel 12 bootstrap-file style middleware/route registration.
return Application::configure(basePath: dirname(__DIR__))
    ->withCommands([
        // Phase B10 correctness fix: Laravel's default command auto-
        // discovery only scans app/Console/Commands. This codebase
        // places console commands inside their owning domain (Phase
        // B4's ExpireStaleReservations, Phase B10's
        // DetectAbandonedCarts) — neither was actually discoverable by
        // Artisan without this explicit registration, a latent gap
        // since Phase B4 that went unnoticed until this milestone's
        // own command needed it. Both are registered here now.
        app_path('Domain/Inventory/Console'),
        app_path('Domain/Marketing/Console'),
        app_path('Domain/DataProtection/Console'),
        app_path('Domain/Infrastructure/Console'),
        app_path('Domain/Monitoring/Console'),
        app_path('Domain/Compliance/Console'),
        app_path('Domain/Identity/Console'),
        app_path('Domain/Billing/Console'),
        app_path('Domain/Support/Console'),
        app_path('Domain/Tenancy/Console'),
        app_path('Domain/StoreCredit/Console'),
        app_path('Domain/Payments/Console'), // Phase B48: payments:reconcile
        app_path('Domain/Shipping/Console'), // Phase B49: shipping:track
        app_path('Domain/SuperAdmin/Console'), // Phase B52: platform:staff
        app_path('Domain/Security/Console'), // Phase B52: security:prune
        app_path('Domain/DeveloperPlatform/Console'), // Phase B53: api:openapi
        app_path('Domain/Help/Console'), // Phase B54: help:sync, help:check, help:maintain
        app_path('Domain/Pwa/Console'), // Phase B55: pwa:vapid-keys
        app_path('Domain/Affiliates/Console'), // Phase B57: affiliates:follow-up
        app_path('Domain/Licensing/Console'), // Phase X4: licence:keygen, licence:issue, licence:install, licence:status
        app_path('Domain/Standalone/Console'), // Phase X5b: standalone:health-report, support-access:expire, installations:prune-reports, installations:watch
        app_path('Domain/Catalog/Console'), // Phase X7: images:optimize
        app_path('Domain/Resellers/Console'), // Phase B58: resellers:follow-up
        app_path('Domain/Loyalty/Console'), // Phase P2: loyalty:follow-up
        app_path('Domain/Marketing/Console'), // Phase P4b: marketing:automations
        app_path('Domain/Domains/Console'), // Phase S2: domains:check-connections
    ])
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        then: function () {
            \Illuminate\Support\Facades\Route::middleware('api')
                ->prefix('api/v1')
                ->group(base_path('routes/api_v1.php'));

            // Phase B6: storefront customer-facing routes — separate
            // file for a separate authentication boundary (Module 10
            // §3), same /api/v1/... prefix (ADR-005 — this is not a new
            // API version, just a different principal type).
            \Illuminate\Support\Facades\Route::middleware('api')
                ->prefix('api/v1')
                ->group(base_path('routes/api_v1_customer.php'));

            \Illuminate\Support\Facades\Route::middleware('api')
                ->prefix('api/v1/public')
                ->group(base_path('routes/api_v1_public.php'));

            // Phase B7: payment gateway webhooks — deliberately
            // registered with NO auth middleware at all (Module 12
            // Non-Negotiable Rule #13: "Webhooks must not use Sanctum
            // as authentication"). Trust comes entirely from
            // PaymentService's own signature verification.
            \Illuminate\Support\Facades\Route::prefix('api/v1')
                ->group(base_path('routes/api_v1_webhooks.php'));

            // Developer API prefix reserved (ADR-005) but not wired with
            // middleware yet — see routes/api_dev_v1.php docblock.
            \Illuminate\Support\Facades\Route::prefix('api/dev/v1')
                ->group(base_path('routes/api_dev_v1.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        // ADR-002 Surface A: Sanctum's SPA stateful-request middleware MUST
        // run before ResolveTenantContext on the api group — without it,
        // the Inertia SPA's cookie-session requests would not be
        // recognized as "stateful" by Sanctum and auth:sanctum would
        // silently fall back to token-only mode. Fixed in Phase B1 (see
        // docs/security/b1-security-review.md — flagged, then fixed).
        $middleware->prependToGroup('api', EnsureFrontendRequestsAreStateful::class);

        // Module 32 (Phase B22): baseline security headers on every response.
        $middleware->append(\App\Http\Middleware\AddSecurityHeaders::class);
        // Phase B53 (SRS API-010): one error shape for every /api answer.
        $middleware->append(\App\Http\Middleware\NormalizeApiErrors::class);
        // ADR-006 (Phase X1): the Standalone Edition has no platform surfaces; they answer 404.
        $middleware->append(\App\Http\Middleware\EnforceEdition::class);

        // SRS API-011 (Phase B29): one request ID per request, first in line
        // so every later log line and audit entry carries it.
        $middleware->prepend(\App\Http\Middleware\AssignRequestId::class);

        // ADR-001: tenant resolution runs on every web + api request,
        // AFTER auth (so it can read the authenticated user's store
        // membership) and BEFORE any controller/policy/model code runs.
        $middleware->appendToGroup('web', ResolveTenantContext::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\TrackUserSession::class); // Phase B52: ended sessions sign out
        $middleware->appendToGroup('web', HandleInertiaRequests::class);
        $middleware->appendToGroup('api', ResolveTenantContext::class);
        // Phase B38: the storefront's language for cart, checkout and account calls.
        $middleware->appendToGroup('api', \App\Domain\Storefront\Http\Middleware\ResolveStorefrontLocale::class);
        // Phase B25: the web storefront's HttpOnly session cookie becomes a
        // bearer token before any auth middleware runs. After Sanctum's
        // stateful pipeline in the group (which decrypts cookies).
        $middleware->appendToGroup('api', \App\Domain\CustomerAccount\Http\Middleware\UseStorefrontCustomerSession::class);
        $middleware->prependToPriorityList(AuthenticatesRequests::class, \App\Domain\CustomerAccount\Http\Middleware\UseStorefrontCustomerSession::class);

        // Laravel sorts route middleware by a priority list that puts
        // auth before SubstituteBindings; ResolveTenantContext (a group
        // middleware outside that list) therefore ran AFTER route-model
        // binding, so every binding of a tenant-owned model threw
        // TenantContextMissingException (500) — and it ran BEFORE the
        // route's own auth:* middleware had identified the principal.
        // Pinning it into the priority list fixes both: the principal is
        // authenticated first (including the optional customer token),
        // then the tenant is resolved, then bindings run under it.
        $middleware->appendToPriorityList(AuthenticatesRequests::class, AttemptCustomerAuthentication::class);
        $middleware->appendToPriorityList(AttemptCustomerAuthentication::class, ResolveTenantContext::class);

        // Principal-type checks and the Super Admin context switches must
        // also run before route-model binding: a {domain}/{application}
        // bound on a Super Admin route is a tenant-owned model that can
        // only resolve once the impersonated store (or the platform
        // context) is set. Both Super Admin middlewares re-check
        // isPlatformStaff() themselves, so running them ahead of the
        // route's `can:` gate never skips an authorization check.
        $middleware->appendToPriorityList(ResolveTenantContext::class, EnsureStaffPrincipal::class);
        $middleware->appendToPriorityList(ResolveTenantContext::class, \App\Domain\Storefront\Http\Middleware\ResolveStorefrontLocale::class);
        $middleware->appendToPriorityList(EnsureStaffPrincipal::class, EnsureCustomerPrincipal::class);
        // Phase B29: MFA and step-up are checked BEFORE the Super Admin
        // context switches, so a request they refuse never starts (or
        // audits) an impersonation.
        $middleware->appendToPriorityList(EnsureCustomerPrincipal::class, \App\Http\Middleware\EnsureRequiredMfa::class);
        $middleware->appendToPriorityList(\App\Http\Middleware\EnsureRequiredMfa::class, \App\Http\Middleware\EnsurePrivilegedMfa::class);
        $middleware->appendToPriorityList(\App\Http\Middleware\EnsurePrivilegedMfa::class, \App\Http\Middleware\RequireStepUp::class);
        $middleware->appendToPriorityList(\App\Http\Middleware\RequireStepUp::class, \App\Http\Middleware\EnsureSuperAdminPlatformAction::class);
        $middleware->appendToPriorityList(\App\Http\Middleware\EnsureSuperAdminPlatformAction::class, EnsureSuperAdminImpersonation::class);

        // Developer API: an API key lacking the endpoint's scope is refused
        // (403) before any {model} binding is attempted.
        $middleware->prependToPriorityList(SubstituteBindings::class, \App\Http\Middleware\EnsureApiScope::class);

        $middleware->alias([
            'super_admin.impersonate' => EnsureSuperAdminImpersonation::class,
            'super_admin.platform' => \App\Http\Middleware\EnsureSuperAdminPlatformAction::class,
            'api_key.authenticate' => \App\Http\Middleware\EnsureApiKeyAuthenticated::class,
            'api_key.scope' => \App\Http\Middleware\EnsureApiScope::class,
            'api_key.log' => \App\Http\Middleware\LogApiRequest::class,
            'staff.principal' => EnsureStaffPrincipal::class,
            'privileged.mfa' => \App\Http\Middleware\EnsurePrivilegedMfa::class,
            'required.mfa' => \App\Http\Middleware\EnsureRequiredMfa::class,
            'step_up' => \App\Http\Middleware\RequireStepUp::class,
            'reseller' => \App\Http\Middleware\EnsureActiveReseller::class, // Phase B58: the partner portal
            'store.operational' => \App\Http\Middleware\EnsureStoreOperational::class, // Phase B51
            'platform.capability' => \App\Http\Middleware\EnsurePlatformCapability::class, // Phase B52
            'session.track' => \App\Http\Middleware\TrackUserSession::class, // Phase B52
            'idempotent' => \App\Http\Middleware\EnforceIdempotency::class, // Phase B53: Idempotency-Key
            'customer.principal' => EnsureCustomerPrincipal::class,
            'customer.optional' => AttemptCustomerAuthentication::class,
            'storefront.store' => \App\Domain\Storefront\Http\Middleware\ResolveStorefrontStore::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Module 31 §2.23 standard error envelope: NormalizeApiErrors (Phase B53)
        // gives every /api error its code, message, details and requestId.
        // Unhandled exceptions are always answered as JSON under /api.
        $exceptions->shouldRenderJsonWhen(fn (\Illuminate\Http\Request $request) => $request->is('api/*') || $request->expectsJson());

        // Safety net for package-entitlement refusals (Module 04): most
        // controllers catch these and answer 403 themselves, but one that
        // forgets (DomainController did) must still refuse cleanly instead
        // of surfacing a 500. Same body shape as StoreThemeController.
        $exceptions->render(function (\App\Domain\Packages\Exceptions\FeatureNotEntitledException|\App\Domain\Packages\Exceptions\SubscriptionInactiveException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'feature_not_entitled'], 403);
        });
        // Phase B51: a store lifecycle change not allowed now (StoreLifecycleService).
        $exceptions->render(function (\App\Domain\Tenancy\Exceptions\StoreLifecycleException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => $e->errorCode], 422);
        });
    })
    ->create();
