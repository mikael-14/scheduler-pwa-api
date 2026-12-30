<?php
namespace App\Filament\Resources\Schedules\Api\Handlers;

use App\Filament\Resources\Schedules\Api\Transformers\DayMessageTransformer;
use App\Filament\Resources\Schedules\Api\Transformers\DayNoticeTransformer;
use App\Filament\Resources\Schedules\ScheduleResource;
use App\Http\Handlers\ApprovedHandler;
use App\Http\Handlers\Concerns\HandlesDayBoard;
use App\Models\DayNotice;
use App\Models\ScheduleMessage;
use App\Services\DayBoard;
use Illuminate\Http\Request;
use Rupadana\ApiService\Http\Handlers;

class DeleteDayMessageHandler extends ApprovedHandler
{
    use HandlesDayBoard;

    public static string | null $uri = '/board/{typeId}/{date}/messages/{messageId}';
    public static string | null $resource = ScheduleResource::class;
    protected static string $permission = 'view_schedule';

    public static function getMethod()
    {
        return Handlers::DELETE;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Delete a day board message
     *
     * Its author, for a while after posting it; staff of the type, any time. The board keeps its
     * place, shown as deleted.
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

        if (! $message) {
            return static::sendNotFoundResponse();
        }

        if (! $message->canDelete($actor)) {
            return $this->messageForbidden(
                __('Messages can only be deleted by their author, up to :minutes minutes after posting.', ['minutes' => ScheduleMessage::editMinutes()]),
                'cannot_delete_message'
            );
        }

        $message->delete();
        $message->load(DayMessageTransformer::RELATIONS);

        return static::sendSuccessResponse(new DayMessageTransformer($message), 'Message deleted');
    }
}
