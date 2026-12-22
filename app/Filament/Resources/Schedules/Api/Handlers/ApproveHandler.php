<?php
namespace App\Filament\Resources\Schedules\Api\Handlers;

use App\Enums\ScheduleStatus;
use App\Filament\Resources\Schedules\Api\Transformers\ScheduleTransformer;
use App\Filament\Resources\Schedules\ScheduleResource;
use App\Http\Handlers\ApprovedHandler;
use App\Services\ScheduleAccess;
use App\Services\ScheduleMessages;
use Illuminate\Http\Request;
use Rupadana\ApiService\Http\Handlers;

class ApproveHandler extends ApprovedHandler
{
    public static string | null $uri = '/{id}/approve';
    public static string | null $resource = ScheduleResource::class;
    protected static string $permission = 'approve_schedule|update_status_schedule';

    /** Overridden by RejectHandler. */
    protected ScheduleStatus $target = ScheduleStatus::Approved;

    public static function getMethod()
    {
        return Handlers::POST;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Approve Schedule
     *
     * Needs only `approve_schedule`: the caller can approve a pending schedule (and its pending
     * participants) without being allowed to edit it. Anyone with `update_status_schedule` may also
     * do it on a schedule that is no longer pending. Only on the types the caller manages, unless
     * they have `manage_all_schedule_type`.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function handler(Request $request)
    {
        // Optional reason, appended to the schedule's internal note (staff only) and, unless
        // post_message is false, posted in its messages for the people on it
        $data = $request->validate([
            'message' => ['nullable', 'string', 'max:1000'],
            'post_message' => ['sometimes', 'boolean'],
        ]);

        $schedule = static::getModel()::with('schedule_users')->find($request->route('id'));

        if (! $schedule) {
            return static::sendNotFoundResponse();
        }

        $actor = $request->user();

        // only on the types they manage (ScheduleTypeScope)
        if (! ScheduleAccess::canApprove($actor, $schedule)) {
            return response()->json([
                'message' => __('You can only decide on schedules of the types you manage.'),
                'code' => 'not_managed',
            ], 403);
        }

        if ($schedule->status !== ScheduleStatus::Pending && ! ScheduleAccess::canSetAnyStatus($actor, $schedule)) {
            return response()->json([
                'message' => __('Only pending schedules can be approved or rejected.'),
                'code' => 'not_pending',
            ], 422);
        }

        $message = $data['message'] ?? null;
        ScheduleMessages::withDecision($schedule, $actor, $message, $request->boolean('post_message', true), fn() => $this->target === ScheduleStatus::Approved
            ? $schedule->approve($message)
            : $schedule->reject($message));

        return static::sendSuccessResponse(
            new ScheduleTransformer($schedule->fresh('schedule_users')),
            $this->target === ScheduleStatus::Approved ? 'Schedule approved' : 'Schedule rejected'
        );
    }
}
