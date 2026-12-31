<?php
namespace App\Filament\Resources\Schedules\Api\Handlers;

use App\Filament\Resources\Schedules\Api\Transformers\DayMessageTransformer;
use App\Filament\Resources\Schedules\ScheduleResource;
use App\Http\Handlers\ApprovedHandler;
use App\Http\Handlers\Concerns\HandlesDayBoard;
use App\Models\ScheduleMessage;
use App\Services\DayBoard;
use Illuminate\Http\Request;
use Rupadana\ApiService\Http\Handlers;

class PostDayMessageHandler extends ApprovedHandler
{
    use HandlesDayBoard;

    public static string | null $uri = '/board/{typeId}/{date}/messages';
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
     * Write on a day board
     *
     * Everyone on that day's pending and approved schedules of the type is told (not the author),
     * and whoever wrote there before; whoever it mentions (@[Name](id)) gets "mentioned you"
     * instead. `pinned`: on top of that day (from today on), and sent to the people confirmed for
     * it, also later. `report`: how the day went, for everyone who reads the board (only once the
     * author's own schedule that day has started).
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function handler(Request $request)
    {
        $actor = $request->user();
        $day = DayBoard::parseDay($request->route('date'));
        $type = $this->boardType($actor, $request->route('typeId'), $day);

        if (! $type) {
            return static::sendNotFoundResponse();
        }

        $data = $this->validatedPost($request, $type, $day);
        $message = DayBoard::postMessage($type, $day, $actor, $data['body'], $data['pinned'], $data['report']);
        $message->setRelation('schedule_type', $type)->load(DayMessageTransformer::RELATIONS);

        return response()->json([
            'message' => 'Message posted',
            'data' => new DayMessageTransformer($message),
        ], 201);
    }
}
