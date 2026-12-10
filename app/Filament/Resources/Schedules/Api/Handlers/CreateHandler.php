<?php

namespace App\Filament\Resources\Schedules\Api\Handlers;

use App\Filament\Resources\Schedules\Api\Transformers\ScheduleTransformer;
use App\Filament\Resources\Schedules\ScheduleResource;
use App\Http\Handlers\ApprovedHandler;
use App\Http\Handlers\Concerns\WritesSchedules;
use App\Models\Schedule;
use App\Services\PrimaryScheduleRule;
use App\Services\ScheduleAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Rupadana\ApiService\Http\Handlers;

class CreateHandler extends ApprovedHandler
{
    use WritesSchedules;

    public static string | null $uri = '/';
    public static string | null $resource = ScheduleResource::class;
    protected static string $permission = 'create_schedule';

    public static function getMethod()
    {
        return Handlers::POST;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Create Schedule
     *
     * The owner is the authenticated user and the status starts as `pending`,
     * unless the caller has the permissions to book for others / set a status.
     * Types with slots: `schedule_type_slot_id` books that slot, with its times (start / end are
     * not needed); not when it is full or the owner is already on it.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function handler(Request $request)
    {
        // on a slot (shift): the slot's times (checked on save: its type, room, once per person)
        $slot = $request->filled('schedule_type_slot_id')
            ? \App\Models\ScheduleTypeSlot::find($request->input('schedule_type_slot_id'))
            : null;
        if ($slot) {
            $request->merge(['start' => $slot->start->toIso8601String(), 'end' => $slot->end->toIso8601String(), 'all_day' => false]);
        }

        $data = $request->validate($this->scheduleRules() + [
            'schedule_type_slot_id' => 'sometimes|nullable|integer|exists:schedule_type_slots,id',
        ]);
        $actor = $request->user();

        // the owner (when booked for someone else) and participants: active, approved people
        $owner = ScheduleAccess::ownerForCreate($actor, $data['user_id'] ?? null);
        $this->refuseUnselectablePeople($data, $owner === (int) $actor->id ? null : $owner);

        return DB::transaction(function () use ($data, $actor, $slot) {
            // one booking at a time per slot: two people taking its last place at once
            if ($slot) {
                \App\Models\ScheduleTypeSlot::query()->whereKey($slot->id)->lockForUpdate()->first();
            }

            $schedule = new Schedule();
            $schedule->fill(Arr::only($data, ['start', 'end', 'all_day', 'description', 'schedule_type_id']));
            if ($slot) {
                $schedule->schedule_type_slot_id = $slot->id;
            }
            $schedule->user_id = ScheduleAccess::ownerForCreate($actor, $data['user_id'] ?? null);
            $schedule->status = ScheduleAccess::resolveStatus($actor, $data['status'] ?? null, null, $schedule);

            if (ScheduleAccess::isStaff($actor, $schedule) && array_key_exists('internal_note', $data)) {
                $schedule->internal_note = $data['internal_note'];
            }

            // participants are stored after the schedule; the primary rule counts them already
            PrimaryScheduleRule::withCompanions(
                array_column($data['schedule_users'] ?? [], 'user_id'),
                fn() => $schedule->save()
            );

            if (! empty($data['schedule_users'])) {
                $this->syncParticipants($schedule, $data['schedule_users'], $actor, false);
            }

            return static::sendSuccessResponse(
                new ScheduleTransformer($schedule->load('schedule_users')),
                'Successfully Create Resource'
            );
        });
    }
}
