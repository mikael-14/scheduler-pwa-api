<?php
namespace App\Filament\Resources\Schedules\Api;

use Rupadana\ApiService\ApiService;
use App\Filament\Resources\Schedules\ScheduleResource;


class ScheduleApiService extends ApiService
{
    protected static string | null $resource = ScheduleResource::class;

    public static function handlers() : array
    {
        return [
            Handlers\CreateHandler::class,
            Handlers\UpdateHandler::class,
            Handlers\PatchHandler::class,
            Handlers\ApproveHandler::class,
            Handlers\RejectHandler::class,
            Handlers\JoinHandler::class,
            Handlers\LeaveHandler::class,
            Handlers\ReopenHandler::class,
            Handlers\NotShownHandler::class,
            Handlers\ParticipantNotShownHandler::class,
            // the message thread (anyone who can see the schedule)
            Handlers\MessagesHandler::class,
            Handlers\PostMessageHandler::class,
            Handlers\UpdateMessageHandler::class,
            Handlers\DeleteMessageHandler::class,
            // no delete: apps cancel (owner) or reject (approver); deleting is only done in the admin panel
            Handlers\PaginationHandler::class,
            // before DetailHandler, whose `/{id}` would otherwise swallow `/pending`
            Handlers\PendingHandler::class,
            Handlers\ApprovalsHandler::class,
            Handlers\SlotsHandler::class,
            Handlers\PrimaryWeekHandler::class,
            Handlers\TakeSlotHandler::class,
            Handlers\FormOptionsHandler::class,
            Handlers\CalendarOptionsHandler::class,
            Handlers\DetailHandler::class
        ];

    }
}
