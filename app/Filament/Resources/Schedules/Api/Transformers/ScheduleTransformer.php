<?php
namespace App\Filament\Resources\Schedules\Api\Transformers;

use App\Enums\ScheduleStatus;
use App\Models\Schedule;
use App\Models\User;
use App\Services\PrimaryScheduleRule;
use App\Services\ScheduleAccess;
use App\Services\ScheduleParticipation;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property Schedule $resource
 */
class ScheduleTransformer extends JsonResource
{
    /** Relations the transformer reads; load them with the query to avoid one query per row. */
    public const RELATIONS = [
        // status: `inactive` (deactivated or rejected accounts are marked in the app)
        'schedule_users.user:id,name,avatar_url,status',
        'cancelled_schedule_users.user:id,name,avatar_url,status',
        'schedule_type:id,name,color,all_day,range,uses_slots,shared_day_messages,status',
        'user:id,name,avatar_url,status',
        'slot',
        'description_author:id,name,status',
    ];

    /**
     * Transform the resource into an array.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function toArray($request)
    {
        $this->resource->loadMissing(self::RELATIONS);
        $data = $this->resource->toArray();

        // The internal note is for staff only, never for the people on the shared agenda
        $user = $request->user();
        if (! $user || ! ScheduleAccess::isStaff($user, $this->resource)) {
            unset($data['internal_note']);
        }

        // Names and colours, so an app can show the schedule without looking anything else up
        $type = $this->resource->schedule_type;
        $data['schedule_type'] = $type ? $type->only(['id', 'name', 'color', 'all_day', 'range', 'uses_slots', 'shared_day_messages']) : null;
        // its type shares a day board (DayBoard): {type_id, date}, where the app finds it
        $data['day_board'] = \App\Services\DayBoard::forSchedule($this->resource);
        $owner = $this->resource->user;
        $data['user'] = $owner
            ? ['id' => $owner->id, 'name' => $owner->name, 'avatar_url' => $this->avatarUrl($owner), 'inactive' => $owner->isInactive()]
            : null;

        // who last wrote the description, and when (stored on the schedule: audits get archived)
        unset($data['description_author']);
        $author = $this->resource->description_author;
        $data['description_by'] = $author && filled($this->resource->description)
            ? ['id' => $author->id, 'name' => $author->name, 'inactive' => $author->isInactive()]
            : null;
        $data['description_at'] = filled($this->resource->description)
            ? $this->resource->description_updated_at?->toIso8601String()
            : null;

        $approver = $user && ScheduleAccess::canApprove($user, $this->resource);

        // participants have the schedule's status: nobody decides on them one by one
        $data['schedule_users'] = $this->resource->schedule_users->map(function ($scheduleUser) use ($user) {
            return [
                'id' => $scheduleUser->id,
                'user_id' => $scheduleUser->user_id,
                'name' => $scheduleUser->user?->name,
                'avatar_url' => $scheduleUser->user ? $this->avatarUrl($scheduleUser->user) : null,
                'inactive' => (bool) $scheduleUser->user?->isInactive(),
                'status' => $scheduleUser->status,
                // the owner (or update_status_schedule), once it started: this person did not come
                'can_mark_not_shown' => $user
                    && ScheduleAccess::canMarkParticipantNotShown($user, $this->resource, $scheduleUser),
            ];
        });

        // who cancelled their participation (or was taken off): shown as cancelled, never counted.
        // Separate from schedule_users, so older apps keep counting only the people going.
        unset($data['cancelled_schedule_users']);
        $data['cancelled_users'] = $this->resource->cancelled_schedule_users->map(fn($scheduleUser) => [
            'id' => $scheduleUser->id,
            'user_id' => $scheduleUser->user_id,
            'name' => $scheduleUser->user?->name,
            'avatar_url' => $scheduleUser->user ? $this->avatarUrl($scheduleUser->user) : null,
            'inactive' => (bool) $scheduleUser->user?->isInactive(),
            'cancelled_at' => $scheduleUser->cancelled_at?->toIso8601String(),
            // taken off when it went back to pending: back on once it is approved again
            'back_when_approved' => $scheduleUser->cancel_reason === \App\Models\ScheduleUser::CANCELLED_NOT_APPROVED,
        ])->values();

        // booked on a slot (shift): its comment and how many people it has / takes
        unset($data['slot']);
        $data['slot'] = \App\Services\ScheduleSlots::summary($this->resource);

        $data['can'] = $user ? $this->abilities($user) : [];

        // who would take it over if its owner cancelled (ScheduleParticipation::handOver), for whoever
        // may cancel it; null: cancelling cancels it for everyone
        $successor = ($data['can']['cancel'] ?? false) ? ScheduleParticipation::successor($this->resource) : null;
        $data['hand_over_to'] = $successor?->user ? ['user_id' => $successor->user_id, 'name' => $successor->user->name] : null;

        // everyone: waiting for someone who may go alone (an Experiente) to join (calendar ⚠️, notice)
        $data['needs_independent'] = PrimaryScheduleRule::needsSomeoneWhoMayGoAlone($this->resource);

        // approvers: why this pending schedule cannot be approved yet (primary rule), or null
        if ($approver && $this->resource->status === ScheduleStatus::Pending) {
            $data['approval_problem'] = PrimaryScheduleRule::scheduleProblem($this->resource);
        }

        return $data;
    }

    /** A person's photo as a full URL (null = the app shows their initials). */
    private function avatarUrl(User $person): ?string
    {
        $avatar = $person->getFilamentAvatarUrl();

        return $avatar ? asset($avatar) : null;
    }

    /**
     * What the signed-in user may do with this schedule, by the same rules the API enforces,
     * so an app only offers the actions that will work.
     */
    private function abilities($user): array
    {
        $schedule = $this->resource;
        $status = $schedule->status;
        $update = $user->can('update_schedule') && ScheduleAccess::canUpdate($user, $schedule);

        return [
            'update' => $update,
            // started: only the staff's internal note can still change (the description is fixed:
            // updates go in its messages)
            'update_note' => $user->can('update_schedule') && ScheduleAccess::canUpdateNoteOnly($user, $schedule),
            // its creator, before it starts (deleting is only done in the admin panel)
            'cancel' => ScheduleAccess::canCancel($user, $schedule),
            'approve' => ScheduleAccess::canApprove($user, $schedule) && $status === ScheduleStatus::Pending,
            // update_status_schedule, once it started: its owner did not come
            'not_shown' => ScheduleAccess::canMarkNotShown($user, $schedule),
            // join / leave someone else's schedule (participate_schedule / cancel_participation_schedule)
            'join' => ScheduleAccess::canJoin($user, $schedule),
            'leave' => ScheduleAccess::canLeave($user, $schedule),
            // its owner puts their cancelled schedule back on (ScheduleReopen)
            'reopen' => \App\Services\ScheduleReopen::can($user, $schedule),
            // the app's status sheet (its badge): admins and the type's managers, to undo a decision
            'statuses' => $this->statusChoices($user, $update),
        ];
    }

    /**
     * The statuses the edit form offers (the current one first), by the rules UpdateHandler and
     * ScheduleAccess::mayChangeStatus apply: `update_status_schedule` on the type changes it at
     * any time; an approver (`approve_schedule`) only while they may edit the schedule. Empty:
     * no choice is offered. Never completed (schedules:complete sets it), unless it already is.
     *
     * @return list<string>
     */
    private function statusChoices($user, bool $update): array
    {
        $schedule = $this->resource;
        $current = $schedule->status;

        if (! ScheduleAccess::canSetAnyStatus($user, $schedule)
            && ! (ScheduleAccess::canApprove($user, $schedule) && $update)) {
            // its owner, cancelled before it starts: back to pending (UpdateHandler reopens it)
            return \App\Services\ScheduleReopen::can($user, $schedule)
                ? [ScheduleStatus::Cancelled->value, ScheduleStatus::Pending->value]
                : [];
        }

        return collect([$current, ...ScheduleAccess::assignableStatuses($user, $current, $schedule)])
            ->filter(fn(?ScheduleStatus $status) => $status !== null
                && ($status === $current || ScheduleAccess::mayChangeStatus($user, $schedule, $current, $status)))
            ->unique(fn(ScheduleStatus $status) => $status->value)
            ->map(fn(ScheduleStatus $status) => $status->value)
            ->values()
            ->all();
    }
}
