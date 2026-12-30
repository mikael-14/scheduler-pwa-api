<?php

namespace App\Filament\Resources\Schedules\Api\Transformers;

use App\Models\DayMessage;
use App\Services\DayBoard;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A message of a day board (DayBoard), shaped like a schedule message (ScheduleMessageTransformer)
 * so the app shows both in one thread: `scope` tells them apart ("day" here).
 *
 * @property DayMessage $resource
 */
class DayMessageTransformer extends JsonResource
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
        $staff = $viewer && DayBoard::isStaff($viewer, $message->schedule_type_id);

        return [
            'id' => $message->id,
            'scope' => 'day',
            'schedule_type_id' => $message->schedule_type_id,
            'date' => $message->date?->toDateString(),
            'user' => $author ? [
                'id' => $author->id,
                'name' => $author->name,
                'avatar_url' => $avatar ? asset($avatar) : null,
                'inactive' => $author->isInactive(),
            ] : null,
            'body' => $deleted ? null : $message->body,
            'kind' => null,
            'deleted' => $deleted,
            'event' => false,
            'edited' => ! $deleted && $message->edited_at !== null,
            'created_at' => $message->created_at?->toIso8601String(),
            'edited_at' => $deleted ? null : $message->edited_at?->toIso8601String(),
            'editable_until' => $deleted ? null : $message->editableUntil()?->toIso8601String(),
            'can' => [
                'edit' => $viewer ? $message->canEdit($viewer) : false,
                'delete' => $canDelete,
                'delete_until' => $canDelete && ! $staff ? $message->editableUntil()?->toIso8601String() : null,
            ],
        ];
    }
}
