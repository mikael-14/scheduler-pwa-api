<?php
namespace App\Filament\Resources\Schedules\Api\Handlers;

use App\Enums\ScheduleStatus;
use App\Filament\Resources\Schedules\Api\Transformers\ScheduleTransformer;
use App\Filament\Resources\Schedules\ScheduleResource;
use App\Http\Handlers\ApprovedHandler;
use App\Http\Handlers\Concerns\WritesSchedules;
use App\Services\PrimaryScheduleRule;
use App\Services\ScheduleAccess;
use App\Services\ScheduleParticipation;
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
     * After that only staff's `internal_note` may be sent, while it is pending or approved; it keeps
     * its status, and its description is fixed (updates go in its messages).
     * `update_past_schedule` lifts the start limit.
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
        // (`everyone` goes with a cancel: see below)
        $statusOnly = array_keys(Arr::except($request->all(), ['everyone', 'message', 'post_message'])) === ['status'];

        // A status change may carry a message (why): posted in the schedule's messages by whoever
        // changed it (unless post_message is false) and, by staff, added to its internal note
        $cancelling = $statusOnly && $request->input('status') === ScheduleStatus::Cancelled->value;
        $statusMessage = null;
        if ($statusOnly) {
            $statusMessage = $request->validate([
                'message' => ['nullable', 'string', 'max:' . config('schedule_messages.max_length', 2000)],
                'post_message' => ['sometimes', 'boolean'],
            ])['message'] ?? null;
        }
        $postMessage = $request->boolean('post_message', true);
        $cancelMessage = $cancelling ? $statusMessage : null;

        // Cancelled while other people are on it: its owner only cancels their own place and the
        // first participant to join takes it over (ScheduleParticipation::handOver). Someone else
        // cancelling it (update_any_schedule) does that with `everyone: false`; by default, or when
        // nobody can take it over, it is cancelled for everyone.
        if ($cancelling && ScheduleAccess::canCancel($actor, $schedule)) {
            $request->validate(['everyone' => 'sometimes|boolean']);

            $wasOwner = $schedule->user_id === $actor->id;
            if (($wasOwner || ! $request->boolean('everyone', true))
                && \App\Services\ScheduleMessages::announcing($cancelMessage, fn() => ScheduleParticipation::handOver($schedule))) {
                // the schedule goes on: the notice that the old owner left quotes the message, so
                // posting it tells nobody again; without one, that they left shows as an event (only
                // when it was them: staff handing over someone else's place did not leave)
                if ($postMessage && ($wasOwner || filled($cancelMessage))) {
                    \App\Services\ScheduleMessages::record($schedule, $actor, $cancelMessage, \App\Models\ScheduleMessage::KIND_LEFT);
                }

                return static::sendSuccessResponse(
                    new ScheduleTransformer($schedule->fresh(ScheduleTransformer::RELATIONS)),
                    'Handed over'
                );
            }
        }
        // its owner puts their cancelled schedule back to pending from the edit form: the same as
        // reopening it (checked again as a new booking, the people cancelled with it are told)
        if ($statusOnly && $request->input('status') === ScheduleStatus::Pending->value
            && \App\Services\ScheduleReopen::can($actor, $schedule)) {
            \App\Services\ScheduleReopen::reopen($actor, $schedule, $statusMessage);

            return static::sendSuccessResponse(
                new ScheduleTransformer($schedule->fresh(ScheduleTransformer::RELATIONS)),
                'Reopened'
            );
        }

        $mayEditContent = $actor->can('update_schedule') && ScheduleAccess::canUpdate($actor, $schedule);
        // started: the staff's internal note and nothing else (updates go in its messages)
        $noteOnly = ! $mayEditContent && $actor->can('update_schedule')
            && ScheduleAccess::canUpdateNoteOnly($actor, $schedule)
            && array_keys($request->all()) === ['internal_note'];

        if (! ($statusOnly && ScheduleAccess::canSetAnyStatus($actor, $schedule)) && ! $mayEditContent && ! $noteOnly) {
            return ScheduleAccess::startedLimits($actor, $schedule) && $actor->can('update_schedule')
                ? $this->forbidden(__('This schedule has already started: it can no longer be changed. Post updates in its messages.'))
                : $this->forbidden(__('You can only change your own schedules.'));
        }

        // moved to another slot (shift): the slot's times (checked on save: same type, room, once per person)
        $slot = $request->filled('schedule_type_slot_id')
            ? \App\Models\ScheduleTypeSlot::find($request->input('schedule_type_slot_id'))
            : null;
        if ($slot) {
            $request->merge(['start' => $slot->start->toIso8601String(), 'end' => $slot->end->toIso8601String(), 'all_day' => false]);
        }

        // a note-only change is validated as a partial one, also through PUT
        $data = $request->validate($this->scheduleRules($this->partial || $noteOnly) + [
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

        // a status change with a message: in the messages, and quoted by its notice (one notice);
        // back to pending has no such notice for the people on it, so the message tells them
        $messageNotifies = $statusOnly && $request->input('status') === ScheduleStatus::Pending->value;

        return \App\Services\ScheduleMessages::withDecision($schedule, $actor, $statusMessage, $postMessage, fn() => DB::transaction(function () use ($data, $actor, $schedule, $staff, $mayHandOver, $slot, $statusOnly, $statusMessage) {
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
            // staff changing the status with a reason: in its internal note, as a decision is
            // ("[date] Ana · Approved: text")
            if ($statusOnly && $schedule->isDirty('status') && $staff) {
                $schedule->fill($schedule->noteWith($statusMessage, (string) $schedule->status->getLabel()));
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
        }), $messageNotifies);
    }
}
