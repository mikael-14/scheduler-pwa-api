<?php
namespace App\Filament\Resources\Schedules\Api\Handlers;

use App\Filament\Resources\Schedules\Api\Transformers\ScheduleMessageTransformer;
use App\Filament\Resources\Schedules\ScheduleResource;
use App\Http\Handlers\ApprovedHandler;
use App\Http\Handlers\Concerns\HandlesScheduleMessages;
use Illuminate\Http\Request;

class MessagesHandler extends ApprovedHandler
{
    use HandlesScheduleMessages;

    public static string | null $uri = '/{id}/messages';
    public static string | null $resource = ScheduleResource::class;
    protected static string $permission = 'view_schedule';

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Messages of a schedule
     *
     * The schedule's message thread, oldest first, for whoever can see the schedule. Deleted
     * messages keep their place without their text (`deleted`). `can.edit` / `can.delete`: what
     * the signed-in user may still do with each one.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function handler(Request $request)
    {
        $schedule = $this->visibleSchedule($request->user(), $request->route('id'));

        if (! $schedule) {
            return static::sendNotFoundResponse();
        }

        $messages = $schedule->messages()
            ->withTrashed()
            ->with(ScheduleMessageTransformer::RELATIONS)
            ->oldest()
            ->orderBy('id')
            ->get()
            ->each->setRelation('schedule', $schedule);

        return static::sendSuccessResponse(ScheduleMessageTransformer::collection($messages));
    }
}
