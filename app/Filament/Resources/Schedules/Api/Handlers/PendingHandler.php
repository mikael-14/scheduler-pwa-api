<?php
namespace App\Filament\Resources\Schedules\Api\Handlers;

use App\Enums\ScheduleStatus;
use App\Filament\Resources\Schedules\ScheduleResource;
use App\Http\Handlers\ApprovedHandler;
use App\Services\ApprovalsOverview;
use App\Services\ScheduleTypeScope;
use Illuminate\Http\Request;

class PendingHandler extends ApprovedHandler
{
    public static string | null $uri = '/pending';
    public static string | null $resource = ScheduleResource::class;
    protected static string $permission = 'approve_schedule|update_status_schedule';

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Schedules waiting for a decision
     *
     * The approver's work list, oldest start first. Available to anyone who can approve, so an
     * approve-only role does not need `view_any_schedule` to see what it has to decide.
     * Participants are not decided on their own: they share the schedule's status.
     * Only the types the caller manages (all of them with `manage_all_schedule_type`).
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function handler(Request $request)
    {
        $schedules = ScheduleTypeScope::scope(static::getModel()::query(), $request->user())
            ->where('status', ScheduleStatus::Pending)
            ->with(['user:id,name,avatar_url,status', 'schedule_type:id,name,color', 'schedule_users.user:id,name,avatar_url,status'])
            // its messages (deleted ones and decision events not counted): the card shows the
            // manager there is talk on it
            ->withCount(['messages' => fn($query) => $query->whereNotNull('body')])
            ->orderBy('start')
            ->limit(200)
            ->get();

        return response()->json([
            'data' => $schedules->map(fn($schedule) => ApprovalsOverview::item($schedule, $request->user()))->values(),
        ]);
    }
}
