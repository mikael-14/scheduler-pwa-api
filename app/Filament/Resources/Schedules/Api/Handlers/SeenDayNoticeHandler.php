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

class SeenDayNoticeHandler extends ApprovedHandler
{
    use HandlesDayBoard;

    public static string | null $uri = '/board/{typeId}/notices/{noticeId}/seen';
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
     * The signed-in user read the notice: they show in its `seen_by`.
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

        DayBoard::markSeen($notice, $actor);
        $notice->load(DayNoticeTransformer::RELATIONS);

        return static::sendSuccessResponse(new DayNoticeTransformer($notice), 'Notice seen');
    }
}
