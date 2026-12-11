<?php
namespace App\Filament\Resources\Schedules\Api\Handlers;

use App\Enums\ScheduleStatus;
use App\Filament\Resources\Schedules\Api\Transformers\ScheduleTransformer;
use App\Filament\Resources\Schedules\ScheduleResource;
use App\Http\Handlers\ApprovedHandler;
use App\Http\Handlers\Concerns\WritesSchedules;
use App\Services\PrimaryScheduleRule;
use App\Services\ScheduleAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Rupadana\ApiService\Http\Handlers;

class UpdateHandler extends ApprovedHandler
{
    use WritesSchedules;

    public static string | null $uri = '/{id}';
    public static string | null $resource = ScheduleResource::class;
    // update_schedule edits content; update_status_schedule may change just the status of any schedule
    protected static string $permission = 'update_schedule|update_status_schedule';

    /** PATCH only validates the fields that are sent. */
    protected bool $partial = false;

    public static function getMethod()
    {
        return Handlers::PUT;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Update Schedule
     *
     * Only the owner (or someone with `update_any_schedule`) can change a schedule, until it starts.
     * After that only `description` (and staff's `internal_note`) may be sent, while it is pending or
     * approved; it keeps its status. `update_past_schedule` lifts the start limit.
     * Types with slots: `schedule_type_slot_id` moves it to another slot of its type, with that
     * slot's times (not onto a full slot, nor one the owner is already on).
     * Changing the slot of an approved schedule sends it back to `pending` unless the caller can approve.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function handler(Request $request)
    {
        $schedule = static::getModel()::with('schedule_users')->find($request->route('id'));

        if (! $schedule) {
            return static::sendNotFoundResponse();
        }

        $actor = $request->user();

        // A request that only carries `status` is a status change, governed by update_status_schedule
        $statusOnly = array_keys($request->all()) === ['status'];
        $mayEditContent = $actor->can('update_schedule') && ScheduleAccess::canUpdate($actor, $schedule);
        // started: the description (and the staff's internal note) and nothing else
        $descriptionOnly = ! $mayEditContent && $actor->can('update_schedule')
            && ScheduleAccess::canUpdateDescription($actor, $schedule)
            && array_diff(array_keys($request->all()), ['description', 'internal_note']) === [];

        if (! ($statusOnly && ScheduleAccess::canSetAnyStatus($actor, $schedule)) && ! $mayEditContent && ! $descriptionOnly) {
            return ScheduleAccess::onlyDescription($actor, $schedule) && $actor->can('update_schedule')
                ? $this->forbidden(__('This schedule has already started: only its description can be changed.'))
                : $this->forbidden(__('You can only change your own schedules.'));
        }

        // moved to another slot (shift): the slot's times (checked on save: same type, room, once per person)
        $slot = $request->filled('schedule_type_slot_id')
            ? \App\Models\ScheduleTypeSlot::find($request->input('schedule_type_slot_id'))
            : null;
        if ($slot) {
            $request->merge(['start' => $slot->start->toIso8601String(), 'end' => $slot->end->toIso8601String(), 'all_day' => false]);
        }

        // a description-only change is validated as a partial one, also through PUT
        $data = $request->validate($this->scheduleRules($this->partial || $descriptionOnly) + [
            'schedule_type_slot_id' => 'sometimes|nullable|integer|exists:schedule_type_slots,id',
        ]);
        // staff of the schedule's type (ScheduleTypeScope); moving it to another type is checked on save
        $staff = ScheduleAccess::isStaff($actor, $schedule);
        $mayHandOver = ScheduleAccess::maySetOwner($actor, $schedule);

        // handed over / new participants: active, approved people (the ones already on it stay)
        $this->refuseUnselectablePeople(
            $data,
            array_key_exists('user_id', $data) && $data['user_id'] && $mayHandOver ? (int) $data['user_id'] : null,
            $schedule,
        );

        return DB::transaction(function () use ($data, $actor, $schedule, $staff, $mayHandOver, $slot) {
            // one change at a time per slot (as CreateHandler): two people moving onto its last place at
            // once; the room is checked on save (ScheduleRulesValidator), now with the slot locked
            $lockSlotId = $slot?->id ?? $schedule->schedule_type_slot_id;
            if ($lockSlotId) {
                \App\Models\ScheduleTypeSlot::query()->whereKey($lockSlotId)->lockForUpdate()->first();
            }

            $originalStatus = $schedule->status;

            $schedule->fill(Arr::only($data, ['start', 'end', 'all_day', 'description', 'schedule_type_id']));
            if (! empty($data['schedule_type_slot_id'])) {
                $schedule->schedule_type_slot_id = (int) $data['schedule_type_slot_id'];
            }

            if (array_key_exists('user_id', $data) && $data['user_id'] && $mayHandOver) {
                $schedule->user_id = (int) $data['user_id'];
            }

            if ($staff && array_key_exists('internal_note', $data)) {
                $schedule->internal_note = $data['internal_note'];
            }

            if (array_key_exists('status', $data) && $data['status'] !== null) {
                $schedule->status = ScheduleAccess::resolveStatus($actor, $data['status'], $originalStatus, $schedule);
            }
            // an approved schedule moved by someone who may not approve it goes back to pending on
            // save (ScheduleAccess::resetApprovalWhenMoved), also from the admin panel

            // participants are stored after the schedule; the primary rule counts them already
            PrimaryScheduleRule::withCompanions(
                array_column($data['schedule_users'] ?? [], 'user_id'),
                fn() => $schedule->save()
            );

            // participants follow the schedule's status by themselves (Schedule::shareStatusWithParticipants)
            if (array_key_exists('schedule_users', $data) && $data['schedule_users'] !== null) {
                $this->syncParticipants($schedule, $data['schedule_users'], $actor, true);
            }

            return static::sendSuccessResponse(
                new ScheduleTransformer($schedule->fresh('schedule_users')),
                'Successfully Update Resource'
            );
        });
    }
}
