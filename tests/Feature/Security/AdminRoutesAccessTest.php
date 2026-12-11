<?php

namespace Tests\Feature\Security;

use App\Models\Schedule;
use App\Models\ScheduleType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Security review, point 1 (/admin): every page of the admin panel checks on the server that
 * someone is signed in, and each screen that is not everyone's checks a permission. Walks every
 * GET route under admin/ that is registered, so a page added later (or by a package) without its
 * check fails here.
 */
class AdminRoutesAccessTest extends TestCase
{
    use RefreshDatabase;

    /** Open to visitors: signing in, signing up, and the links sent by email (signed). */
    private const PUBLIC = [
        'admin/login', 'admin/register', 'admin/password-reset/request', 'admin/password-reset/reset',
        'admin/oauth/{provider}', 'admin/oauth/callback/{provider}',
    ];

    /** Signed links from emails: refused without a valid signature (403), whoever asks. */
    private const SIGNED = [
        'admin/email-verification/verify/{id}/{hash}',
        'admin/email-change-verification/verify/{id}/{email}',
        'admin/email-change-verification/verify/{id}/{email}/block',
    ];

    /**
     * Every signed-in panel user, whatever their roles: the home page (each widget checks its own
     * permission), their own profile, and the screens of their own account's state.
     */
    private const EVERY_PANEL_USER = [
        'admin', 'admin/profile', 'admin/pending-approval', 'admin/email-verification/prompt',
    ];

    /** @return list<string> */
    private function adminGetRoutes(): array
    {
        return collect(Router::getRoutes()->getRoutes())
            ->filter(fn(Route $route) => in_array('GET', $route->methods(), true)
                && ($route->uri() === 'admin' || Str::startsWith($route->uri(), 'admin/')))
            ->map(fn(Route $route) => $route->uri())
            ->reject(fn(string $uri) => in_array($uri, self::PUBLIC, true))
            ->values()
            ->all();
    }

    /** {record} is an existing record of the resource the route belongs to, so the check is reached. */
    private function url(string $uri, array $ids): string
    {
        $record = collect($ids['records'])->first(fn($id, $prefix) => Str::startsWith($uri, $prefix)) ?? 1;

        return '/' . preg_replace_callback('/\{(\w+)\??\}/', fn($m) => $m[1] === 'record' ? $record : ($ids[$m[1]] ?? '1'), $uri);
    }

    private function records(): array
    {
        $owner = User::factory()->create(['approved_at' => now(), 'status' => true]);
        $type = ScheduleType::create(['name' => 'Walks', 'color' => '#123456', 'status' => true, 'range' => true, 'all_day' => false]);
        $schedule = $this->asSystem(fn() => Schedule::create([
            'schedule_type_id' => $type->id, 'user_id' => $owner->id,
            'start' => now()->addDay()->setTime(10, 0), 'end' => now()->addDay()->setTime(11, 0), 'all_day' => false,
        ]));
        $role = Role::firstOrCreate(['name' => 'Volunteer', 'guard_name' => 'web']);
        $owner->notify(new \App\Notifications\CustomNotification('Hello', 'A message'));
        // audits are not recorded from the console (config/audit.php): one made by hand
        $audit = \Tapp\FilamentAuditing\Models\Audit::create([
            'event' => 'updated', 'auditable_type' => User::class, 'auditable_id' => $owner->id,
            'old_values' => [], 'new_values' => [], 'user_type' => User::class, 'user_id' => $owner->id,
        ]);

        return [
            'id' => $owner->id, 'hash' => sha1($owner->email), 'email' => 'x',
            'records' => [
                'admin/users/' => $owner->id,
                'admin/schedules/' => $schedule->id,
                'admin/schedule-types/' => $type->id,
                'admin/shield/roles/' => $role->id,
                'admin/audits/' => $audit->id,
                'admin/notifications/' => \App\Models\NotificationLog::query()->value('id'),
            ],
        ];
    }

    public function test_every_admin_page_sends_visitors_to_the_login(): void
    {
        $ids = $this->records();

        foreach ($this->adminGetRoutes() as $uri) {
            $response = $this->get($this->url($uri, $ids));

            if (in_array($uri, self::SIGNED, true)) {
                $this->assertContains($response->getStatusCode(), [302, 401, 403], "$uri answered {$response->getStatusCode()} to a visitor");
                continue;
            }

            $this->assertTrue(
                $response->isRedirect(route('filament.admin.auth.login')) || in_array($response->getStatusCode(), [401, 403], true),
                "$uri answered {$response->getStatusCode()} to a visitor instead of the login"
            );
        }
    }

    public function test_an_account_without_roles_reaches_only_its_own_pages(): void
    {
        $ids = $this->records();
        $plain = User::factory()->create(['approved_at' => now(), 'status' => true]);
        $this->assertSame([], $plain->getAllPermissions()->all());

        $checked = 0;
        foreach ($this->adminGetRoutes() as $uri) {
            if (in_array($uri, self::EVERY_PANEL_USER, true)) {
                continue;
            }

            $status = $this->actingAs($plain)->get($this->url($uri, $ids))->getStatusCode();
            // a page of one (existing) record may also answer 404: the resource's query leaves out
            // what the person may not see (e.g. UserResource::getEloquentQuery), so it is not found
            $refused = str_contains($uri, '{record}') ? [401, 403, 404] : [401, 403];
            $this->assertContains($status, $refused, "$uri answered $status to an account without roles");
            $checked++;
        }

        $this->assertGreaterThan(20, $checked, 'the admin pages were not found');
    }

    public function test_an_account_without_panel_access_is_refused_every_page(): void
    {
        $ids = $this->records();
        $appOnly = User::factory()->create(['approved_at' => now(), 'status' => true, 'panel_access' => false]);

        foreach (['admin', 'admin/users', 'admin/schedules', 'admin/shield/roles', 'admin/profile'] as $uri) {
            $response = $this->actingAs($appOnly)->get($this->url($uri, $ids));
            $this->assertTrue(
                $response->isRedirect(route('filament.admin.auth.login')) || $response->getStatusCode() === 403,
                "$uri answered {$response->getStatusCode()} to an app-only account"
            );
            $this->assertGuest();
        }
    }
}
