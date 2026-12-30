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

class UpdateDayMessageHandler extends ApprovedHandler
{
    use HandlesDayBoard;

    public static string | null $uri = '/board/{typeId}/{date}/messages/{messageId}';
    public static string | null $resource = ScheduleResource::class;
    protected static string $permission = 'view_schedule';

    public static function getMethod()
    {
        return Handlers::PATCH;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Edit a day board message
     *
     * Only its author, for a while after posting it (`editable_until`). People it now mentions
     * anew are told; nobody else.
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

        if (! $message->canEdit($actor)) {
            return $this->messageForbidden(
                __('Messages can only be edited by their author, up to :minutes minutes after posting.', ['minutes' => ScheduleMessage::editMinutes()]),
                'cannot_edit_message'
            );
        }

        DayBoard::editMessage($message, $this->validatedBody($request), $actor)->load(DayMessageTransformer::RELATIONS);

        return static::sendSuccessResponse(new DayMessageTransformer($message), 'Message updated');
    }
}
