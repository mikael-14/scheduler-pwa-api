<?php

namespace App\Filament\Resources\Schedules\Api\Transformers;

use App\Models\ScheduleMessage;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A message of a schedule's thread. A deleted one keeps its place, without its text
 * (`deleted`: the app shows "message deleted").
 *
 * @property ScheduleMessage $resource
 */
class ScheduleMessageTransformer extends JsonResource
{
    public const RELATIONS = ['user:id,name,avatar_url,status'];

    public function toArray($request)
    {
        $message = $this->resource;
        $author = $message->user;
        $viewer = $request->user();
        $deleted = $message->trashed();
        $avatar = $author?->getFilamentAvatarUrl();
        $canDelete = $viewer ? $message->canDelete($viewer) : false;
        // staff delete any time; an author only within the window
        $staff = $viewer && $message->schedule && \App\Services\ScheduleAccess::isStaff($viewer, $message->schedule);

        return [
            'id' => $message->id,
            // this schedule's own thread; "day": a day board's (DayMessageTransformer)
            'scope' => 'schedule',
            'schedule_id' => $message->schedule_id,
            'user' => $author ? [
                'id' => $author->id,
                'name' => $author->name,
                'avatar_url' => $avatar ? asset($avatar) : null,
                'inactive' => $author->isInactive(),
            ] : null,
            'body' => $deleted ? null : $message->body,
            // the decision it was posted with (approved, cancelled, left, reopened...); null: plain
            'kind' => $deleted ? null : $message->kind,
            'deleted' => $deleted,
            // a decision without a message (`body` null, `kind` set): the app shows a one-line event
            'event' => ! $deleted && $message->isEvent(),
            'edited' => ! $deleted && $message->edited_at !== null,
            'created_at' => $message->created_at?->toIso8601String(),
            'edited_at' => $deleted ? null : $message->edited_at?->toIso8601String(),
            // the author may edit / delete it until then (null: deleted)
            'editable_until' => $deleted ? null : $message->editableUntil()?->toIso8601String(),
            'can' => [
                'edit' => $viewer ? $message->canEdit($viewer) : false,
                'delete' => $canDelete,
                // until when `delete` holds (null: no limit, or not at all)
                'delete_until' => $canDelete && ! $staff ? $message->editableUntil()?->toIso8601String() : null,
            ],
        ];
    }
}
