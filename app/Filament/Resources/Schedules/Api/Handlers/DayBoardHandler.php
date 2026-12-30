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

class DayBoardHandler extends ApprovedHandler
{
    use HandlesDayBoard;

    public static string | null $uri = '/board/{typeId}/{date}';
    public static string | null $resource = ScheduleResource::class;
    protected static string $permission = 'view_schedule';

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * A day board
     *
     * The shared board of a type on one day (types with `shared_day_messages`, e.g. the shelter):
     * the notices covering that day and the day's messages, oldest first. For whoever sees the
     * shared agenda or is on one of that day's schedules; otherwise not found.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function handler(Request $request)
    {
        $actor = $request->user();
        $day = DayBoard::parseDay($request->route('date'));
        $type = $this->boardType($actor, $request->route('typeId'), $day);

        if (! $type) {
            return static::sendNotFoundResponse();
        }

        $notices = DayNotice::query()->covering($type->id, $day)
            ->with(DayNoticeTransformer::RELATIONS)
            ->orderBy('date')->orderBy('id')
            ->get()
            ->each->setRelation('schedule_type', $type);

        $messages = $type->day_messages()
            ->withTrashed()
            ->whereDate('date', $day)
            ->with(DayMessageTransformer::RELATIONS)
            ->oldest()->orderBy('id')
            ->get()
            ->each->setRelation('schedule_type', $type);

        return response()->json([
            'data' => [
                'type' => ['id' => $type->id, 'name' => $type->name, 'color' => $type->color],
                'date' => $day,
                // a notice is left from today on; the form starts on the next day
                'today' => DayBoard::today(),
                'notice_max_days' => DayBoard::noticeMaxDays(),
                'notices' => DayNoticeTransformer::collection($notices),
                'messages' => DayMessageTransformer::collection($messages),
            ],
        ]);
    }
}
