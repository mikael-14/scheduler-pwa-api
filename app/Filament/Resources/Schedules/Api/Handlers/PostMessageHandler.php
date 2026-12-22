<?php
namespace App\Filament\Resources\Schedules\Api\Handlers;

use App\Filament\Resources\Schedules\Api\Transformers\ScheduleMessageTransformer;
use App\Filament\Resources\Schedules\ScheduleResource;
use App\Http\Handlers\ApprovedHandler;
use App\Http\Handlers\Concerns\HandlesScheduleMessages;
use App\Services\ScheduleMessages;
use Illuminate\Http\Request;
use Rupadana\ApiService\Http\Handlers;

class PostMessageHandler extends ApprovedHandler
{
    use HandlesScheduleMessages;

    public static string | null $uri = '/{id}/messages';
    public static string | null $resource = ScheduleResource::class;
    protected static string $permission = 'view_schedule';

    public static function getMethod()
    {
        return Handlers::POST;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Post a message on a schedule
     *
     * Anyone who can see the schedule writes on it, whatever its status. Its owner and the people
     * on it are told (not the author).
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function handler(Request $request)
    {
        $actor = $request->user();
        $schedule = $this->visibleSchedule($actor, $request->route('id'));

        if (! $schedule) {
            return static::sendNotFoundResponse();
        }

        $message = ScheduleMessages::post($schedule, $actor, $this->validatedBody($request));
        $message->setRelation('schedule', $schedule)->load(ScheduleMessageTransformer::RELATIONS);

        return response()->json([
            'message' => 'Message posted',
            'data' => new ScheduleMessageTransformer($message),
        ], 201);
    }
}
