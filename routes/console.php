<?php

use App\Domain\Tenancy\Support\Edition;
use Illuminate\Support\Facades\Schedule;

// ADR-006 §3.3: schedules that serve the platform itself do not run in the
// Standalone Edition (no Umar Techy billing, lifecycle, partners, platform
// overview or domain checks against Umar Techy's server address).
$platformOnly = fn (): bool => Edition::isPlatform();

// ADR-004 outbox dispatcher — runs continuously at the interval defined
// in config/outbox.php. everyFiveSeconds() is illustrative; Laravel's
// scheduler has a 1-minute floor, so production deployment must run
// `artisan outbox:publish` via a dedicated supervised worker loop rather
// than cron-based scheduling for the sub-minute interval this platform
// needs — see docs/development/outbox-worker.md.
Schedule::command('outbox:publish')->everyMinute();

// Module 08 §22 "Reservation Expiry".
Schedule::command('inventory:expire-reservations')->everyMinute();

// Module 15 §33-35 "Abandoned Cart Recovery" (Phase B10).
Schedule::command('marketing:detect-abandoned-carts')->everyFifteenMinutes();

// Module 23 (Phase B19 retention; Phase B30 / gap G4 the rest) — all on
// the existing scheduler. Times are UTC and come from config/backup.php.
// withoutOverlapping() stops one server overlapping itself; the commands
// are also safe against a second server (a unique schedule key, locks,
// conditional updates).
// - The daily platform backup (monthly on the 1st). The dump runs in
//   RunBackupJob on the queue.
Schedule::command('backups:run-scheduled')->dailyAt((string) config('backup.schedule.backup_at', '02:00'))->timezone('UTC')->withoutOverlapping();
// - Re-read the newest backup from storage and compare its checksum.
Schedule::command('backups:verify --deep')->dailyAt((string) config('backup.schedule.verify_at', '04:00'))->timezone('UTC')->withoutOverlapping();
// - Overdue backups and repeated failures: one alert a day per condition.
Schedule::command('backups:monitor')->hourly()->withoutOverlapping();
// - The weekly restore rehearsal, into a throw-away database.
Schedule::command('backups:rehearse')->weeklyOn((int) config('backup.schedule.rehearsal_day', 0), (string) config('backup.schedule.rehearsal_at', '05:00'))->timezone('UTC')->withoutOverlapping();
// - Retention.
Schedule::command('backups:expire')->daily()->withoutOverlapping();
// Module 24 (Phase B21): hourly store-health history for the Super Admin
// overview; also prunes snapshots past their retention.
Schedule::command('store-health:snapshot')->hourly()->withoutOverlapping()->when($platformOnly);

// Module 32 (Phase B22): audit retention; chains stay verifiable.
Schedule::command('audit:prune')->dailyAt('03:10')->withoutOverlapping();

// UI-25: browser errors are kept 30 days after they were last seen.
Schedule::command('model:prune', ['--model' => [\App\Domain\Monitoring\Models\ClientError::class]])->dailyAt('03:20')->withoutOverlapping();

// Module 29 (Phase B23): renewal invoices, period roll-over and dunning.
// Hourly so a payment recorded late still renews within the hour; each
// run is idempotent.
Schedule::command('billing:run')->hourly()->withoutOverlapping()->when($platformOnly);

// Module 34 (Phase B26): flag support tickets that missed their service
// level; close resolved tickets once the reopen window has passed.
Schedule::command('support:maintain')->hourly()->withoutOverlapping();

// Module 12 §53–55 (Phase B48): online payments — ask providers about waiting payments, expire
// unfinished ones (the order is cancelled, its stock released) and flag mismatches. Deep re-check
// of the last two days' confirmed payments every six hours.
Schedule::command('payments:reconcile')->everyMinute()->withoutOverlapping();
// Module 13 §54 (Phase B49): read couriers' tracking for parcels on their way (each on its own
// schedule with back-off; a courier notification reads it at once).
Schedule::command('shipping:track')->everyFiveMinutes()->withoutOverlapping();
// Phase B51: reminders before archiving, archiving after the retention period, approved store deletions.
Schedule::command('stores:lifecycle')->hourly()->withoutOverlapping()->when($platformOnly);
// ADR-006 (Phase X2): store bundles are kept a few days, then their files are removed.
Schedule::command('stores:prune-bundles')->dailyAt('03:40')->timezone('UTC')->withoutOverlapping()->when($platformOnly);
// Phase B52: old security events, ended sessions and spent reset links.
Schedule::command('security:prune')->dailyAt('02:15')->timezone('UTC')->withoutOverlapping();
Schedule::command('payments:reconcile --deep')->cron('15 */6 * * *')->withoutOverlapping();

// Module 09 §52 (Phase B35): store credit that reached its expiry date
// (only where the store turned expiry on). Idempotent.
Schedule::command('store-credit:expire')->dailyAt('01:30')->timezone('UTC')->withoutOverlapping();
// Phase B54 (Module 34 §29): help search analytics and handled feedback are not kept forever.
Schedule::command('help:maintain')->dailyAt('02:45')->timezone('UTC')->withoutOverlapping();
// Phase B57 (Module 28 §22–24): affiliate commissions follow their orders (delivery, refunds, cancellations).
Schedule::command('affiliates:follow-up')->hourly()->withoutOverlapping();
// Phase B58 (Module 28 §25): reseller commissions from paid Umar Techy invoices; credit notes taken back; holds ended.
Schedule::command('resellers:follow-up')->hourly()->withoutOverlapping()->when($platformOnly);
// Phase P2: loyalty points follow orders (pending, earned, refunds); birthdays; expiry. Idempotent.
Schedule::command('loyalty:follow-up')->everyFifteenMinutes()->withoutOverlapping();
// Phase P4b: automatic marketing messages that are due (welcome, post-purchase, win-back, birthday). Idempotent.
Schedule::command('marketing:automations')->hourly()->withoutOverlapping();
// Phase S2: customers' domains — ownership, address, certificate; live when ready.
Schedule::command('domains:check-connections')->everyFiveMinutes()->withoutOverlapping()->when($platformOnly);
// Shared hosting: no worker can run forever, so the scheduler empties the queue (config/hosting.php).
Schedule::command('queue:work --queue=outbox,default --stop-when-empty --tries=3 --max-time=50 --memory=256')->everyMinute()->withoutOverlapping(5)->runInBackground()->when(fn () => config('hosting.queue_from_scheduler'));

// ADR-006 §3.7 (Phase X5b). A store's own server: support access whose time is
// up ends; the daily health report, only with the owner's consent (the command
// checks it). The platform: old health reports are removed.
$singleOnly = fn (): bool => Edition::isSingleStore();
Schedule::command('support-access:expire')->everyFiveMinutes()->withoutOverlapping()->when($singleOnly);
Schedule::command('standalone:health-report')->dailyAt('06:15')->timezone('UTC')->withoutOverlapping()->when($singleOnly);
Schedule::command('installations:prune-reports')->dailyAt('03:45')->timezone('UTC')->withoutOverlapping()->when($platformOnly);
// Phase X6: after the morning's reports (06:15 UTC on the servers) have come in.
Schedule::command('installations:watch')->dailyAt('09:00')->timezone('UTC')->withoutOverlapping()->when($platformOnly);
