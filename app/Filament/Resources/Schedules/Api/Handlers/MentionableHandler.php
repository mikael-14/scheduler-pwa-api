<?php
namespace App\Filament\Resources\Schedules\Api\Handlers;

use App\Filament\Resources\Schedules\ScheduleResource;
use App\Http\Handlers\ApprovedHandler;
use App\Http\Handlers\Concerns\HandlesDayBoard;
use App\Services\DayBoard;
use App\Services\Mentions;
use App\Services\ScheduleMessages;
use App\Services\ScheduleTypeScope;
use Illuminate\Http\Request;

class MentionableHandler extends ApprovedHandler
{
    use HandlesDayBoard;

    public static string | null $uri = '/mentionable';
    public static string | null $resource = ScheduleResource::class;
    protected static string $permission = 'view_schedule';

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * People to mention
     *
     * For the @ picker: active, approved people whose name has `q`, who may see where the message
     * goes: a schedule (`schedule_id`) or a day board (`type_id` and `date`). The people on it
     * come first (`here`), then the type's managers. Without `q`, only those. `token` is what
     * goes in the text: @[Name](id).
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function handler(Request $request)
    {
        $actor = $request->user();
        $search = mb_substr((string) $request->query('q', ''), 0, 60);

        if ($request->filled('schedule_id')) {
            $schedule = $this->visibleSchedule($actor, $request->query('schedule_id'));
            if (! $schedule) {
                return static::sendNotFoundResponse();
            }

            $schedule->loadMissing(['schedule_users']);
            $onIt = collect([(int) $schedule->user_id])->merge($schedule->schedule_users->pluck('user_id'))->map(fn($id) => (int) $id)->filter()->values()->all();
            $typeId = (int) $schedule->schedule_type_id;
            $maySee = ScheduleMessages::mayBeMentioned($schedule);
        } else {
            $day = DayBoard::parseDay($request->query('date'));
            $type = $this->boardType($actor, $request->query('type_id'), $day);
            if (! $type) {
                return static::sendNotFoundResponse();
            }

            $onIt = DayBoard::peopleIds($type->id, $day);
            $typeId = $type->id;
            $maySee = DayBoard::mayBeMentioned($type, $day);
        }

        $first = array_values(array_unique([...$onIt, ...($typeId ? ScheduleTypeScope::managerIds($typeId) : [])]));

        $people = Mentions::candidates($search, $maySee, $first, except: $actor->id)
            ->map(fn($person) => Mentions::forPicker($person, $onIt));

        return response()->json(['data' => $people->values()]);
    }
}
