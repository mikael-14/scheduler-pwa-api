<?php
namespace App\Filament\Resources\Schedules\Api\Handlers;

use App\Filament\Resources\Schedules\Api\Transformers\ScheduleTransformer;
use App\Filament\Resources\Schedules\ScheduleResource;
use App\Http\Handlers\ApprovedHandler;
use App\Services\ScheduleReopen;
use Illuminate\Http\Request;
use Rupadana\ApiService\Http\Handlers;

class ReopenHandler extends ApprovedHandler
{
    public static string | null $uri = '/{id}/reopen';
    public static string | null $resource = ScheduleResource::class;
    protected static string $permission = 'update_schedule';

    public static function getMethod()
    {
        return Handlers::POST;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Reopen a cancelled schedule
     *
     * Its owner puts their cancelled schedule back on, before it starts: pending again, waiting for
     * a decision (the approvers are told). Checked as a new booking (type active, room on its
     * slot). The people cancelled together with it are not put back: they are told they can join
     * again. An optional `message` (why) is posted in its messages and quoted in that notice.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function handler(Request $request)
    {
        $actor = $request->user();
        $schedule = static::getModel()::find($request->route('id'));

        if (! $schedule) {
            return static::sendNotFoundResponse();
        }

        if (! ScheduleReopen::can($actor, $schedule)) {
            return response()->json([
                'message' => __('You cannot reopen this schedule.'),
                'code' => 'cannot_reopen',
            ], 422);
        }

        $message = $request->validate([
            'message' => ['nullable', 'string', 'max:' . config('schedule_messages.max_length', 2000)],
        ])['message'] ?? null;

        ScheduleReopen::reopen($actor, $schedule, $message);

        return static::sendSuccessResponse(
            new ScheduleTransformer($schedule->fresh(ScheduleTransformer::RELATIONS)),
            'Reopened'
        );
    }
}
