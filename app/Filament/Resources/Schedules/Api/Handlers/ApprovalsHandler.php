<?php
namespace App\Filament\Resources\Schedules\Api\Handlers;

use App\Filament\Resources\Schedules\ScheduleResource;
use App\Http\Handlers\ApprovedHandler;
use App\Services\ApprovalsOverview;
use Illuminate\Http\Request;

class ApprovalsHandler extends ApprovedHandler
{
    public static string | null $uri = '/approvals';
    public static string | null $resource = ScheduleResource::class;
    protected static string $permission = 'approve_schedule|update_status_schedule';

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * The approvals screen, day by day
     *
     * For approvers, on the types they manage (all of them with `manage_all_schedule_type`):
     * `past` (pending schedules that already started), then `days`: today and the next 13 days,
     * always, plus any later day with something pending. Each day has `approved` (how many
     * approved schedules and people it already has), its `pending` schedules (as GET /pending)
     * and, for types that use slots, its `slots` with their `status` (approved when someone on
     * it is, pending when only waiting, null = nobody yet), `people` (all its schedules),
     * `capacity` and `schedule_id` (only when it has a single schedule). `types`: what the screen can filter on; `types[]` narrows the
     * answer to some of them. `pending_total`: everything pending, whatever the filter.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function handler(Request $request)
    {
        $data = $request->validate([
            'types' => ['sometimes', 'array', 'max:100'],
            'types.*' => ['integer'],
        ]);

        return response()->json([
            'data' => ApprovalsOverview::build($request->user(), array_map('intval', $data['types'] ?? [])),
        ]);
    }
}
