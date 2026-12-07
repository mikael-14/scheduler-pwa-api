<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Schedule;
use App\Models\User;
use App\Services\CalendarFeed;
use App\Services\ScheduleAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Schedules in the phone's own calendar (Google Calendar, Apple Calendar...):
 *
 * - a feed per person, at a secret address the calendar subscribes to (no sign-in): it refreshes
 *   on its own, so changes and cancellations follow. One way only: the app is the source.
 * - a single schedule to add once: an .ics file at a short-lived signed address.
 */
class CalendarController extends Controller
{
    /** The feed's addresses, or null while it is off. */
    public function show(Request $request): JsonResponse
    {
        return response()->json(['feed' => $this->links($request->user())]);
    }

    /** Turns the feed on, or gives it a new address (the old one stops working). */
    public function regenerate(Request $request): JsonResponse
    {
        $user = $request->user();
        $user->forceFill(['calendar_token' => Str::random(48)])->saveQuietly();

        return response()->json(['feed' => $this->links($user)]);
    }

    /** Turns the feed off: calendars subscribed to it stop getting schedules. */
    public function destroy(Request $request): JsonResponse
    {
        $request->user()->forceFill(['calendar_token' => null])->saveQuietly();

        return response()->json(['feed' => null]);
    }

    /** The feed itself, read by the calendar apps. Unknown, inactive or unapproved: not found. */
    public function feed(string $token)
    {
        $user = strlen($token) >= 32 ? User::where('calendar_token', $token)->first() : null;

        abort_if(! $user || ! $user->status || ! $user->approved_at, 404);

        App::setLocale($user->preferredLocale());

        return $this->ics(CalendarFeed::feed($user), 'schedules.ics');
    }

    /** A signed address of one schedule's .ics file, valid for an hour, for "Add to calendar". */
    public function scheduleLink(Request $request, int $id): JsonResponse
    {
        $schedule = $this->visibleSchedule($request->user(), $id);
        abort_unless($schedule, 404);

        $path = URL::temporarySignedRoute(
            'calendar.schedule',
            now()->addHour(),
            ['id' => $schedule->id, 'user' => $request->user()->id],
            absolute: false
        );

        return response()->json(['ics_url' => url($path)]);
    }

    /** One schedule's .ics file (signed address from scheduleLink). */
    public function schedule(Request $request, int $id)
    {
        $user = User::find((int) $request->query('user'));
        abort_if(! $user || ! $user->status || ! $user->approved_at, 404);

        $schedule = $this->visibleSchedule($user, $id);
        abort_unless($schedule, 404);

        App::setLocale($user->preferredLocale());

        return $this->ics(CalendarFeed::single($schedule), 'schedule-' . $schedule->id . '.ics');
    }

    private function visibleSchedule(User $user, int $id): ?Schedule
    {
        if (! $user->can('view_schedule')) {
            return null;
        }

        return ScheduleAccess::scopeVisible(Schedule::query(), $user)->whereKey($id)->first();
    }

    /** @return array{https: string, webcal: string, google: string}|null */
    private function links(User $user): ?array
    {
        if (! $user->calendar_token) {
            return null;
        }

        $https = route('calendar.feed', ['token' => $user->calendar_token]);
        $webcal = preg_replace('#^https?://#', 'webcal://', $https);

        return [
            'https' => $https,
            // Apple Calendar (and most others) subscribe straight from this link
            'webcal' => $webcal,
            // Google Calendar's "add by URL" screen, already filled in
            'google' => 'https://calendar.google.com/calendar/render?cid=' . rawurlencode($webcal),
        ];
    }

    private function ics(string $body, string $filename)
    {
        return response($body, 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            // inline: phones offer to add / subscribe instead of only saving a file
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
            'Cache-Control' => 'private, max-age=300',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
