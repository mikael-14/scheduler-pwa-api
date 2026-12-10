<?php

namespace App\Http\Handlers\Concerns;

use App\Enums\ScheduleStatus;
use App\Models\Schedule;
use App\Models\ScheduleUser;
use App\Models\User;
use App\Services\ScheduleAccess;

/**
 * Shared by the create / update / patch handlers.
 */
trait WritesSchedules
{
    /** Most people one request may put on a schedule. */
    public const MAX_PARTICIPANTS = 50;

    /**
     * Validation rules for the schedule and its participants.
     * Participants are created through the schedule, so the schedule id is never client supplied.
     */
    protected function scheduleRules(bool $partial = false): array
    {
        $rules = Schedule::getValidationRules();

        // capped: each person added is told by email and push
        $rules['schedule_users'] = 'nullable|array|max:' . self::MAX_PARTICIPANTS;
        foreach (ScheduleUser::getValidationRules() as $key => $rule) {
            if ($key === 'schedule_id') {
                continue;
            }
            $rules["schedule_users.*.$key"] = $rule;
        }
        // Accepted from older apps and ignored: participants have the schedule's status
        $rules['schedule_users.*.status'] = ['nullable', \Illuminate\Validation\Rule::enum(ScheduleStatus::class)];

        if ($partial) {
            $rules = array_map(
                fn($rule) => is_array($rule) ? ['sometimes', ...$rule] : 'sometimes|' . $rule,
                $rules
            );
        }

        return $rules;
    }

    /**
     * Create or update the participants of a schedule. Their status is the schedule's (see
     * ScheduleUser): a status sent per participant is ignored.
     *
     * @param array<int, array<string, mixed>> $incoming
     */
    protected function syncParticipants(Schedule $schedule, array $incoming, User $actor, bool $removeMissing): void
    {
        $kept = [];

        foreach ($incoming as $row) {
            $userId = (int) $row['user_id'];

            // The owner is never their own participant
            if ($userId === (int) $schedule->user_id || isset($kept[$userId])) {
                continue;
            }

            $existing = $schedule->schedule_users()->where('user_id', $userId)->first();

            $record = $schedule->schedule_users()->updateOrCreate(
                ['user_id' => $userId],
                ['description' => $row['description'] ?? $existing?->description]
            );

            $kept[$userId] = $record->id;
        }

        if ($removeMissing) {
            // one by one, not a bulk delete: each removal is audited and the person is told
            $schedule->schedule_users()->whereNotIn('id', array_values($kept))->get()->each->delete();
        }

        // on a slot (shift) with a maximum: everyone on it, on all its schedules (the caller's
        // transaction undoes the save)
        $slot = $schedule->schedule_type_slot_id ? $schedule->slot()->first() : null;
        if ($slot && $slot->capacity !== null && $slot->peopleCount() > $slot->capacity) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'schedule_users' => [__('This slot is full.')],
            ]);
        }
    }

    /**
     * The people an app may put on a schedule are the ones it is offered (FormOptionsHandler,
     * ScheduleAccess::scopeSelectablePeople): active and approved. Not deactivated or rejected
     * accounts (RejectUserAction), nor those still waiting. People already on $schedule stay,
     * even if inactive now. Checked before anything is saved: a refused request tells nobody.
     * Throws a 422 on user_id / schedule_users.
     *
     * @param array<string, mixed> $data the validated request
     */
    protected function refuseUnselectablePeople(array $data, ?int $newOwnerId, ?Schedule $schedule = null): void
    {
        $current = $schedule ? $schedule->schedule_users()->pluck('user_id')->map(fn($id) => (int) $id)->all() : [];
        $currentOwner = $schedule ? (int) $schedule->user_id : null;

        if ($newOwnerId !== null && $newOwnerId !== $currentOwner && ! $this->selectable($newOwnerId)) {
            $this->refuse('user_id');
        }

        $owner = $newOwnerId ?? $currentOwner;
        foreach (array_column($data['schedule_users'] ?? [], 'user_id') as $userId) {
            $userId = (int) $userId;
            if ($userId !== $owner && ! in_array($userId, $current, true) && ! $this->selectable($userId)) {
                $this->refuse('schedule_users');
            }
        }
    }

    private function selectable(int $userId): bool
    {
        return ScheduleAccess::scopeSelectablePeople(User::query())->whereKey($userId)->exists();
    }

    private function refuse(string $field): never
    {
        throw \Illuminate\Validation\ValidationException::withMessages([
            $field => [__('This person is inactive or not approved and cannot be put on a schedule.')],
        ]);
    }

    protected function forbidden(string $message)
    {
        return response()->json(['message' => $message, 'code' => 'forbidden'], 403);
    }
}
