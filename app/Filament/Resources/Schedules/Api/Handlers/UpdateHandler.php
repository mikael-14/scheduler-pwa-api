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

        // a description-only change is validated as a partial one, also through PUT
        $data = $request->validate($this->scheduleRules($this->partial || $descriptionOnly));
        // staff of the schedule's type (ScheduleTypeScope); moving it to another type is checked on save
        $staff = ScheduleAccess::isStaff($actor, $schedule);
        $mayHandOver = ScheduleAccess::maySetOwner($actor, $schedule);

        return DB::transaction(function () use ($data, $actor, $schedule, $staff, $mayHandOver) {
            $originalStatus = $schedule->status;

            $schedule->fill(Arr::only($data, ['start', 'end', 'all_day', 'description', 'schedule_type_id']));

            // may approve it in its (new) type: otherwise a moved approved schedule waits again
            $canApprove = ScheduleAccess::canApprove($actor, $schedule);

            if (array_key_exists('user_id', $data) && $data['user_id'] && $mayHandOver) {
                $schedule->user_id = (int) $data['user_id'];
            }

            if ($staff && array_key_exists('internal_note', $data)) {
                $schedule->internal_note = $data['internal_note'];
            }

            if (array_key_exists('status', $data) && $data['status'] !== null) {
                $schedule->status = ScheduleAccess::resolveStatus($actor, $data['status'], $originalStatus, $schedule);
            } elseif (
                ! $canApprove
                && $originalStatus === ScheduleStatus::Approved
                && $schedule->isDirty(['start', 'end', 'all_day', 'schedule_type_id'])
            ) {
                // The approval was for a different slot
                $schedule->status = ScheduleStatus::Pending;
            }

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
