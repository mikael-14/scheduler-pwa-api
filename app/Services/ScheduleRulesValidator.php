<?php

namespace App\Services;

use App\Models\Schedule;
use App\Services\ScheduleTypeScope;
use Carbon\CarbonInterface;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Validation\ValidationException;

/**
 * Enforces the rules of a schedule type (date window, daily hours, range, all-day, active)
 * and the "no past schedules" rule on the model, so the admin panel, the calendar
 * modals and the API all obey them, not just the Filament form.
 *
 * Only runs when something that affects the slot changes, so approving or
 * annotating an old schedule is never blocked.
 */
class ScheduleRulesValidator
{
    private const SLOT_FIELDS = ['start', 'end', 'all_day', 'schedule_type_id', 'schedule_type_slot_id'];

    /**
     * Called from the model's `saving` hook.
     * In the admin panel (Livewire) the problem is shown as a notification and the save is halted;
     * everywhere else a ValidationException (HTTP 422 on the API) is thrown.
     */
    public static function enforce(Schedule $schedule): void
    {
        // its slot's times were changed by a manager (checked then against the type)
        if (ScheduleSlots::following()) {
            return;
        }

        try {
            static::validate($schedule);
        } catch (ValidationException $e) {
            if (request()->hasHeader('X-Livewire') && class_exists(Halt::class)) {
                Notification::make()
                    ->title(__('This schedule breaks the rules of its type'))
                    ->body(collect($e->errors())->flatten()->implode("\n"))
                    ->danger()
                    ->send();

                throw new Halt();
            }

            throw $e;
        }
    }

    /** @throws ValidationException */
    public static function validate(Schedule $schedule): void
    {
        if ($schedule->exists && ! $schedule->isDirty(self::SLOT_FIELDS) && ! ($schedule->all_day && $schedule->isDirty('user_id'))) {
            return;
        }

        $errors = [];
        $tz = config('app.timezone');
        $start = $schedule->start?->copy()->setTimezone($tz);
        $end = $schedule->end?->copy()->setTimezone($tz);

        if (! $start) {
            return; // the required-field rules report this
        }

        if ($end && $end->lt($start)) {
            $errors['end'][] = __('The end must be after the start.');
        }

        // Past schedules need the dedicated permission
        $actor = auth()->user();
        $startChanged = ! $schedule->exists || $schedule->isDirty('start');
        if ($actor && $startChanged && $start->lt(now($tz)->startOfDay()) && ! ScheduleTypeScope::can($actor, 'update_past_schedule', $schedule)) {
            $errors['start'][] = __('You cannot schedule or move a schedule to a past date.');
        }

        // Whole-day schedules: only for people allowed to give no hours (AllDayRule)
        if ($schedule->all_day && (! $schedule->exists || $schedule->isDirty('all_day') || $schedule->isDirty('user_id'))) {
            $owner = $schedule->user_id ? \App\Models\User::find($schedule->user_id) : null;

            if ($actor && ! AllDayRule::mayBook($actor)) {
                $errors['all_day'][] = __('You may not book whole-day schedules: please give a start time.');
            } elseif ($owner && ! AllDayRule::mayBook($owner)) {
                $errors['all_day'][] = __(':name may not have whole-day schedules: please give a start time.', ['name' => $owner->name]);
            }
        }

        $rules = ScheduleTypeRules::for($schedule->schedule_type_id);

        if ($rules) {
            static::validateAgainstType($schedule, $rules, $start, $end, $errors);
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** The type's rules (see ScheduleTypeRules). */
    private static function validateAgainstType(
        Schedule $schedule,
        ScheduleTypeRules $rules,
        CarbonInterface $start,
        ?CarbonInterface $end,
        array &$errors,
    ): void {
        $typeChanged = ! $schedule->exists || $schedule->isDirty('schedule_type_id');

        if (! $rules->isActive() && $typeChanged) {
            $errors['schedule_type_id'][] = __('This schedule type is not active.');
        }

        // Types with slots (shifts): exactly the times of one of its slots (ScheduleSlots). The slot
        // was checked against the type's window and hours when it was defined.
        if ($rules->usesSlots() || $schedule->schedule_type_slot_id) {
            static::validateSlot($schedule, $rules, $start, $end, $errors);

            return;
        }

        if ($rules->requiresEnd() && ! $end) {
            $errors['end'][] = __('This schedule type requires an end time.');
        }

        if ($schedule->all_day && ! $rules->allowsAllDay()) {
            $errors['all_day'][] = __('This schedule type does not allow all-day schedules.');
        }

        // When schedules of the type may exist: from its start to its end
        $windowStart = $rules->windowStart();
        $windowEnd = $rules->windowEnd();
        $last = $end ?? $start;

        if ($windowStart && $start->lt($windowStart)) {
            $errors['start'][] = __('This schedule type is only available from :date.', [
                'date' => $windowStart->format(config('app.date_time_format')),
            ]);
        }
        if ($windowEnd && $last->gt($windowEnd)) {
            $errors['end'][] = __('This schedule type is only available until :date.', [
                'date' => $windowEnd->format(config('app.date_time_format')),
            ]);
        }

        // Its daily hours (min_time / max_time): the calendar shows only those, so nothing outside
        // them could be seen. Whole-day schedules have no hours.
        if (! $schedule->all_day && $problem = $rules->hoursProblem($start, $end)) {
            $errors[$problem['field']][] = $problem['message'];
        }
    }

    private static function validateSlot(
        Schedule $schedule,
        ScheduleTypeRules $rules,
        CarbonInterface $start,
        ?CarbonInterface $end,
        array &$errors,
    ): void {
        $slot = $schedule->schedule_type_slot_id ? \App\Models\ScheduleTypeSlot::find($schedule->schedule_type_slot_id) : null;

        if (! $rules->usesSlots() || ! $slot || $slot->schedule_type_id !== (int) $schedule->schedule_type_id) {
            $errors['schedule_type_slot_id'][] = $rules->usesSlots()
                ? __('Pick one of the slots of :type.', ['type' => $rules->type->name])
                : __('This slot belongs to another schedule type.');

            return;
        }

        // booked on it or moved onto it: once per person, and within the slot's maximum of people
        if ((! $schedule->exists || $schedule->isDirty('schedule_type_slot_id'))
            && in_array($schedule->status, [\App\Enums\ScheduleStatus::Pending, \App\Enums\ScheduleStatus::Approved], true)) {
            if (ScheduleSlots::scheduleOf($schedule->user_id, $slot->id, $schedule)) {
                $errors['schedule_type_slot_id'][] = __('This person is already on this slot.');

                return;
            }

            $room = $slot->roomLeft($schedule);
            if ($room !== null && \App\Models\ScheduleTypeSlot::peopleOn($schedule) > $room) {
                $errors['schedule_type_slot_id'][] = __('This slot is full.');

                return;
            }
        }

        if ($schedule->all_day || ! $end || ! $start->equalTo($slot->start) || ! $end->equalTo($slot->end)) {
            $errors['start'][] = __('A schedule of :type keeps the times of its slot.', ['type' => $rules->type->name]);
        }
    }
}
