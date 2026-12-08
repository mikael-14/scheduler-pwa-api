<?php

namespace App\Providers;

use App\Policies\AuditPolicy;
use Coolsam\Flatpickr\Forms\Components\Flatpickr;
use Filament\Forms\Components\Field;
use Filament\Infolists\Components\Entry;
use Filament\Tables\Columns\Column;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Event;
use CraftForge\FilamentLanguageSwitcher\Events\LocaleChanged;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Tapp\FilamentAuditing\Models\Audit;
use Illuminate\Notifications\DatabaseNotification;
use App\Observers\FilamentNotificationObserver;
use App\Notifications\DeliveryLog;
use App\Notifications\PwaWebPushNotification;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Stored notifications also record their sender and whether an email copy is on its way
        $this->app->bind(
            \Illuminate\Notifications\Channels\DatabaseChannel::class,
            \App\Notifications\Channels\DatabaseChannel::class
        );

        // A subscription the push service dropped is marked expired, not deleted (App\Models\PushSubscription)
        $this->app->bind(
            \NotificationChannels\WebPush\ReportHandler::class,
            \App\Notifications\ExpiringReportHandler::class
        );

        // "All notifications": remembers what was booked in this request / job only
        $this->app->scoped(\App\Services\ScheduleActivityFeed::class);

        // Who manages which schedule type: looked up once per request / job (ScheduleTypeScope)
        $this->app->scoped(\App\Services\ScheduleTypeScope::CACHE, fn() => new \ArrayObject());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        DatabaseNotification::observe(FilamentNotificationObserver::class);
        $this->trackNotificationDelivery();
        $this->configureRateLimits();
        // Permission names as they have always been, "affix_subject" in snake case (view_any_schedule).
        // Shield 4.3+ no longer accepts "_" as the configured separator with snake case (it is ":" in
        // config/filament-shield.php), so the "_" is put here. Custom permissions (no affix) are left
        // to Shield's own formatting.
        \BezhanSalleh\FilamentShield\Facades\FilamentShield::buildPermissionKeyUsing(
            fn(?string $affix, string $subject, string $case): ?string => $affix === null
                ? null
                : \BezhanSalleh\FilamentShield\Facades\FilamentShield::defaultPermissionKeyBuilder($affix, '_', $subject, $case)
        );
        Gate::policy(Audit::class, AuditPolicy::class);
        Gate::policy(\Croustibat\FilamentJobsMonitor\Models\QueueMonitor::class, \App\Policies\QueueMonitorPolicy::class);
        Gate::policy(\Rappasoft\LaravelAuthenticationLog\Models\AuthenticationLog::class, \App\Policies\AuthenticationLogPolicy::class);
        // the API plugin registers its own token policy (it asks for permissions Shield does not
        // declare here, e.g. delete_any_token); the app's follows the declared ones
        Gate::policy(\Rupadana\ApiService\Models\Token::class, \App\Policies\TokenPolicy::class);
        // The panel switcher's language holds for the session only: App\Listeners\SessionLocaleChoice
        // (auto-discovered) and App\Http\Middleware\ApplyUserLocale.

        // Generated labels ("Schedule type id", "Internal note", ...) are looked up in lang/pt.json
        Field::configureUsing(fn(Field $component) => $component->translateLabel());
        Column::configureUsing(fn(Column $column) => $column->translateLabel());
        Entry::configureUsing(fn(Entry $entry) => $entry->translateLabel());

        // Date pickers follow the language of the signed-in user (they are English otherwise)
        Flatpickr::configureUsing(fn(Flatpickr $picker) => $picker->locale(fn() => app()->getLocale()));
        // Wait until all third-party packages are fully loaded...
        $this->app->booted(function () {
            // Overwrite the package's broken gate definitions
            Gate::define('restoreAudit', function ($user, $audit = null) {
                // 1. When Filament does its structural check, $audit is null.
                // We return true here so the button can safely render without crashing.
                if ($audit === null) {
                    return true; 
                }

                // 2. When a user actually clicks 'Restore' on a specific row, $audit is passed.
                // We forward the check directly to your Shield permission!
                return $user->can('restore_audit');
            });

        });
    }

    /**
     * Request limits (429 when reached), so nobody can flood the server, the mailbox or the push
     * service. Signed-in requests count per account, the others per IP address.
     *
     * - api:      every API route (bootstrap/app.php), generous: the PWA loads several lists at once
     * - writes:   anything that changes data through the generated API handlers (ApprovedHandler):
     *             each booking or change may email and push to many people
     * - login:    per IP, and per email so a botnet cannot guess one account's password
     * - register: per IP, per minute and per day
     * - verification: (re)sending and checking email verification links
     */
    private function configureRateLimits(): void
    {
        $byUserOrIp = fn(Request $request): string => $request->user()?->id
            ? 'user:' . $request->user()->id
            : 'ip:' . $request->ip();

        RateLimiter::for('api', fn(Request $request) => Limit::perMinute(120)->by($byUserOrIp($request)));

        RateLimiter::for('writes', fn(Request $request) => Limit::perMinute(20)->by($byUserOrIp($request)));

        RateLimiter::for('login', fn(Request $request) => [
            Limit::perMinute(10)->by('ip:' . $request->ip()),
            Limit::perHour(30)->by('email:' . Str::lower(trim((string) $request->input('email')))),
        ]);

        RateLimiter::for('register', fn(Request $request) => [
            Limit::perMinute(3)->by('ip:' . $request->ip()),
            Limit::perDay(20)->by('ip-day:' . $request->ip()),
        ]);

        RateLimiter::for('verification', fn(Request $request) => Limit::perMinute(6)->by($byUserOrIp($request)));
    }

    /** Email and push outcomes, written on the stored notification (see App\Notifications\DeliveryLog). */
    private function trackNotificationDelivery(): void
    {
        Event::listen(function (\Illuminate\Notifications\Events\NotificationSent $event) {
            if ($event->channel === 'mail' && $event->notification->id) {
                DeliveryLog::mailSent($event->notification->id);
            }

            // the push channel finished without any device reporting back (e.g. all were removed)
            if ($event->notification instanceof PwaWebPushNotification) {
                DeliveryLog::pushNotSent($event->notification->storedId(), __('No subscribed device received it.'));
            }
        });

        Event::listen(function (\NotificationChannels\WebPush\Events\NotificationSent $event) {
            if ($id = $event->message->toArray()['tag'] ?? null) {
                DeliveryLog::pushSent($id);
            }
        });

        Event::listen(function (\NotificationChannels\WebPush\Events\NotificationFailed $event) {
            if ($id = $event->message->toArray()['tag'] ?? null) {
                // 404/410: the push service dropped the subscription; it is marked expired until the
                // device swaps it (ExpiringReportHandler)
                DeliveryLog::pushFailed($id, $event->report->isSubscriptionExpired()
                    ? __('The device is no longer subscribed to notifications; it will subscribe again when it next checks in.')
                    : $event->report->getReason());
            }
        });
    }
}
