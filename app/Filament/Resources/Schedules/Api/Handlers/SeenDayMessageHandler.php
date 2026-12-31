<?php
namespace App\Filament\Resources\Schedules\Api\Handlers;

use App\Filament\Resources\Schedules\Api\Transformers\DayMessageTransformer;
use App\Filament\Resources\Schedules\ScheduleResource;
use App\Http\Handlers\ApprovedHandler;
use App\Http\Handlers\Concerns\HandlesDayBoard;
use App\Models\DayMessage;
use App\Services\DayBoard;
use Illuminate\Http\Request;
use Rupadana\ApiService\Http\Handlers;

class SeenDayMessageHandler extends ApprovedHandler
{
    use HandlesDayBoard;

    public static string | null $uri = '/board/{typeId}/{date}/messages/{messageId}/seen';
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
     * "Got it"
     *
     * The signed-in user read a pinned message: they show in its `seen_by`. `{date}` is any day the
     * pin is on top of (the board it was read on).
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function handler(Request $request)
    {
        $actor = $request->user();
        $day = DayBoard::parseDay($request->route('date'));
        $type = $this->boardType($actor, $request->route('typeId'), $day);
        $pin = $type && is_numeric($request->route('messageId'))
            ? DayMessage::query()->pinnedOn($type->id, $day)->whereKey((int) $request->route('messageId'))->first()
            : null;

        if (! $pin) {
            return static::sendNotFoundResponse();
        }

        $pin->setRelation('schedule_type', $type);
        DayBoard::markSeen($pin, $actor);
        $pin->load(DayMessageTransformer::RELATIONS);

        return static::sendSuccessResponse(new DayMessageTransformer($pin), 'Pin seen');
    }
}
