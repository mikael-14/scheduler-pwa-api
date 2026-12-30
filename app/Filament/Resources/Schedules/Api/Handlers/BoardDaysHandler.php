<?php
namespace App\Filament\Resources\Schedules\Api\Handlers;

use App\Filament\Resources\Schedules\ScheduleResource;
use App\Http\Handlers\ApprovedHandler;
use App\Models\DayNotice;
use App\Models\ScheduleType;
use App\Services\DayBoard;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Http\Request;

class BoardDaysHandler extends ApprovedHandler
{
    public static string | null $uri = '/board-days';
    public static string | null $resource = ScheduleResource::class;
    protected static string $permission = 'view_schedule';

    /** The longest range asked for at once (a month view with its edges). */
    private const MAX_DAYS = 62;

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Day boards in a range
     *
     * For the agenda: the types that share a day board (`types`), and how many notices each
     * of them has on each day from `from` to `to` (`notices`: only the days that have some).
     * Empty for whoever does not see the shared agenda.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function handler(Request $request)
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $from = $data['from'];
        $to = min($data['to'], Carbon::parse($from)->addDays(self::MAX_DAYS - 1)->toDateString());

        if (! $request->user()->can('view_any_schedule')) {
            return response()->json(['data' => ['types' => [], 'notices' => []]]);
        }

        $types = ScheduleType::query()
            ->where('shared_day_messages', true)
            ->where('status', true)
            ->orderBy('name')
            ->get(['id', 'name', 'color']);

        $counts = [];
        DayNotice::query()
            ->whereIn('schedule_type_id', $types->pluck('id'))
            ->whereDate('date', '<=', $to)
            ->whereDate('until_date', '>=', $from)
            ->get(['id', 'schedule_type_id', 'date', 'until_date'])
            ->each(function (DayNotice $notice) use ($from, $to, &$counts) {
                $start = max($notice->date->toDateString(), $from);
                $end = min($notice->until_date->toDateString(), $to);

                foreach (CarbonPeriod::create($start, $end) as $day) {
                    $key = $notice->schedule_type_id . '|' . $day->toDateString();
                    $counts[$key] = ($counts[$key] ?? 0) + 1;
                }
            });

        $notices = collect($counts)->map(function (int $count, string $key) {
            [$typeId, $day] = explode('|', $key);

            return ['type_id' => (int) $typeId, 'date' => $day, 'count' => $count];
        })->values();

        return response()->json(['data' => [
            'types' => $types->map(fn(ScheduleType $type) => $type->only(['id', 'name', 'color']))->values(),
            'notices' => $notices,
            'today' => DayBoard::today(),
        ]]);
    }
}
