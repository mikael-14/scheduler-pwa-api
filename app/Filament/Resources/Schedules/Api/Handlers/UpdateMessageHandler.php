<?php
namespace App\Filament\Resources\Schedules\Api\Handlers;

use App\Filament\Resources\Schedules\Api\Transformers\ScheduleMessageTransformer;
use App\Filament\Resources\Schedules\ScheduleResource;
use App\Http\Handlers\ApprovedHandler;
use App\Http\Handlers\Concerns\HandlesScheduleMessages;
use App\Models\ScheduleMessage;
use App\Services\ScheduleMessages;
use Illuminate\Http\Request;
use Rupadana\ApiService\Http\Handlers;

class UpdateMessageHandler extends ApprovedHandler
{
    use HandlesScheduleMessages;

    public static string | null $uri = '/{id}/messages/{messageId}';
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
     * Edit a message
     *
     * Only its author, and only for a while after posting it (`editable_until`). It is then
     * marked as edited; nobody is told again.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function handler(Request $request)
    {
        $actor = $request->user();
        $schedule = $this->visibleSchedule($actor, $request->route('id'));
        $message = $schedule ? $this->scheduleMessage($schedule, $request->route('messageId')) : null;

        if (! $message) {
            return static::sendNotFoundResponse();
        }

        if (! $message->canEdit($actor)) {
            return $this->messageForbidden(
                __('Messages can only be edited by their author, up to :minutes minutes after posting.', ['minutes' => ScheduleMessage::editMinutes()]),
                'cannot_edit_message'
            );
        }

        ScheduleMessages::edit($message, $this->validatedBody($request))->load(ScheduleMessageTransformer::RELATIONS);

        return static::sendSuccessResponse(new ScheduleMessageTransformer($message), 'Message updated');
    }
}
