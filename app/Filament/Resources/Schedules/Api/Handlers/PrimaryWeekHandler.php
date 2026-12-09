<?php
namespace App\Filament\Resources\Schedules\Api\Handlers;

use App\Filament\Resources\Schedules\ScheduleResource;
use App\Http\Handlers\ApprovedHandler;
use App\Services\AgendaSummary;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

class PrimaryWeekHandler extends ApprovedHandler
{
    public static string | null $uri = '/primary-week';
    public static string | null $resource = ScheduleResource::class;

    /** Every signed-in, active, approved account: only counts are sent, never who. */
    public static function getRouteMiddleware(): array
    {
        return ['auth:sanctum', 'active', 'approved'];
    }

    /** No permission to list (the tokens screen asks every handler for its own). */
    public static function getAbility(): array
    {
        return [];
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * The primary calendar, today and the next 6 days
     *
     * For the PWA's home strip: per day, how many people are approved (`approved`) or only
     * requested (`pending`), how many schedules were `cancelled` or rejected, and the `state`
     * ('approved', 'pending', 'cancelled' or 'empty'). `type` is null when no type is primary.
     * `shows_pending` false: someone who only sees approved schedules of that type (e.g. an
     * Externo) gets no requests, `pending` is 0 and no day is 'pending'; `cancelled` only counts the
     * schedules they were on.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function handler(Request $request)
    {
        $type = AgendaSummary::primaryType();
        // someone who only sees approved schedules there (e.g. an Externo) is not shown requests
        $withPending = ! $type || ! \App\Services\ScheduleAccess::approvedOnly($request->user(), new \App\Models\Schedule(['schedule_type_id' => $type->id]));

        return response()->json(['data' => [
            'type' => $type ? ['id' => $type->id, 'name' => $type->name, 'color' => $type->color] : null,
            'days' => $type ? AgendaSummary::coverage(CarbonImmutable::today(), 7, $type->id, $withPending ? null : $request->user()->id) : [],
            'shows_pending' => $withPending,
        ]]);
    }
}
