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

class UpdateDayNoticeHandler extends ApprovedHandler
{
    use HandlesDayBoard;

    public static string | null $uri = '/board/{typeId}/notices/{noticeId}';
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
     * Edit a notice
     *
     * Its author, any time: text and days. People it now mentions anew, and people confirmed
     * for a day it now covers, are told; nobody twice.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function handler(Request $request)
    {
        $actor = $request->user();
        $notice = $this->visibleNotice($actor, $request->route('typeId'), $request->route('noticeId'));

        if (! $notice) {
            return static::sendNotFoundResponse();
        }

        if (! $notice->canEdit($actor)) {
            return $this->messageForbidden(__('Only its author can edit a notice.'), 'cannot_edit_notice');
        }

        $data = $this->validatedNotice($request, $notice);
        DayBoard::editNotice($notice, $actor, $data['date'], $data['until_date'], $data['body']);
        $notice->load(DayNoticeTransformer::RELATIONS);

        return static::sendSuccessResponse(new DayNoticeTransformer($notice), 'Notice updated');
    }
}
