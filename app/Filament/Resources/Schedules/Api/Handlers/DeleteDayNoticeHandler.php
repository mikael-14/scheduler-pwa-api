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

class DeleteDayNoticeHandler extends ApprovedHandler
{
    use HandlesDayBoard;

    public static string | null $uri = '/board/{typeId}/notices/{noticeId}';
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
     * Delete a notice
     *
     * Its author or staff of the type, any time. It no longer shows anywhere.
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

        if (! $notice->canDelete($actor)) {
            return $this->messageForbidden(__('Only its author or the staff can delete a notice.'), 'cannot_delete_notice');
        }

        $notice->delete();

        return response()->json(['message' => 'Notice deleted', 'data' => ['id' => $notice->id]]);
    }
}
