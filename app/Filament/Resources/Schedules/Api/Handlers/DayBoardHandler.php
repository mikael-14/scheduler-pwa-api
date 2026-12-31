<?php
namespace App\Filament\Resources\Schedules\Api\Handlers;

use App\Filament\Resources\Schedules\Api\Transformers\DayMessageTransformer;
use App\Filament\Resources\Schedules\ScheduleResource;
use App\Http\Handlers\ApprovedHandler;
use App\Http\Handlers\Concerns\HandlesDayBoard;
use App\Models\DayMessage;
use App\Services\DayBoard;
use Illuminate\Http\Request;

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
     * the pins on top of that day (`pins`, also from earlier days pinned until this one), the day's
     * messages oldest first (its own pins and reports among them), the reports of the day before
     * (`previous_reports`), and who is on that day (`people`, who reads it besides the shared
     * agenda). `can.report`: the viewer may tell how the day went. For whoever sees the shared
     * agenda or is on one of that day's schedules; otherwise not found.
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

        $relations = DayMessageTransformer::RELATIONS;

        $pins = DayMessage::query()->pinnedOn($type->id, $day)
            ->with($relations)
            ->orderBy('date')->orderBy('id')
            ->get()
            ->each->setRelation('schedule_type', $type);

        $messages = $type->day_messages()
            ->withTrashed()
            ->whereDate('date', $day)
            ->with($relations)
            ->oldest()->orderBy('id')
            ->get()
            ->each->setRelation('schedule_type', $type);

        $reports = DayBoard::reportsBefore($type, $day)->load($relations)->each->setRelation('schedule_type', $type);

        $people = DayBoard::people($type->id, [$day], DayBoard::ON_THE_DAY)
            ->map(fn(array $entry) => ['id' => $entry['user']->id, 'name' => $entry['user']->name])
            ->values();

        return response()->json([
            'data' => [
                'type' => ['id' => $type->id, 'name' => $type->name, 'color' => $type->color],
                'date' => $day,
                'today' => DayBoard::today(),
                'pin_max_days' => DayBoard::pinMaxDays(),
                'people' => $people,
                'pins' => DayMessageTransformer::collection($pins),
                'messages' => DayMessageTransformer::collection($messages),
                'previous_reports' => DayMessageTransformer::collection($reports),
                'can' => [
                    'report' => DayBoard::mayReport($actor, $type, $day),
                ],
            ],
        ]);
    }
}
