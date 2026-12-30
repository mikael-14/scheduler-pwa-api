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

class PostDayNoticeHandler extends ApprovedHandler
{
    use HandlesDayBoard;

    public static string | null $uri = '/board/{typeId}/notices';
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
     * Leave a notice
     *
     * For the people going on the type's schedules from `date` (today or later) to `until_date`
     * (optional: the same day). Whoever is confirmed for one of those days (an approved schedule)
     * is told now; anyone confirmed later is told then, once. Whoever it mentions gets
     * "mentioned you".
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function handler(Request $request)
    {
        $actor = $request->user();
        $day = DayBoard::parseDay($request->input('date'));
        $type = $this->boardType($actor, $request->route('typeId'), $day ?? DayBoard::today());

        if (! $type) {
            return static::sendNotFoundResponse();
        }

        $data = $this->validatedNotice($request);
        $notice = DayBoard::postNotice($type, $actor, $data['date'], $data['until_date'], $data['body']);
        $notice->load(DayNoticeTransformer::RELATIONS);

        return response()->json([
            'message' => 'Notice posted',
            'data' => new DayNoticeTransformer($notice),
        ], 201);
    }
}
