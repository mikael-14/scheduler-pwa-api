<?php
namespace App\Filament\Resources\Schedules\Api\Handlers;

use App\Filament\Resources\Schedules\Api\Transformers\DayMessageTransformer;
use App\Filament\Resources\Schedules\ScheduleResource;
use App\Http\Handlers\ApprovedHandler;
use App\Http\Handlers\Concerns\HandlesDayBoard;
use App\Services\DayBoard;
use Illuminate\Http\Request;
use Rupadana\ApiService\Http\Handlers;

class PinDayMessageHandler extends ApprovedHandler
{
    use HandlesDayBoard;

    public static string | null $uri = '/board/{typeId}/{date}/messages/{messageId}/pin';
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
     * Pin a day board message, or unpin it
     *
     * `pinned_until`: the last day it stays on top (its own day for that day only, at most
     * `pin_max_days` days in all, and at least until today), or null to unpin it. People
     * confirmed for a day it now covers are told, once. Its author or staff of the type; not a
     * report.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function handler(Request $request)
    {
        $actor = $request->user();
        $day = DayBoard::parseDay($request->route('date'));
        $type = $this->boardType($actor, $request->route('typeId'), $day);
        $message = $type ? $this->dayMessage($type, $day, $request->route('messageId')) : null;

        if (! $message || $message->trashed()) {
            return static::sendNotFoundResponse();
        }

        if (! $message->canPin($actor)) {
            return $this->messageForbidden(__('Only its author or a coordinator can pin or unpin this message.'), 'cannot_pin_message');
        }

        DayBoard::pin($message, $this->validatedPinUntil($request, $message))->load(DayMessageTransformer::RELATIONS);

        return static::sendSuccessResponse(new DayMessageTransformer($message), 'Message pinned');
    }
}
