<?php

namespace App\Filament\Resources\Schedules\Api\Transformers;

use App\Models\DayNotice;
use App\Models\DayNoticeReceipt;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A notice of a type for the people going from `date` to `until_date` (DayBoard): who left it,
 * whether the viewer tapped "Got it" (`seen`) and who did (`seen_by`).
 *
 * @property DayNotice $resource
 */
class DayNoticeTransformer extends JsonResource
{
    public const RELATIONS = ['user:id,name,avatar_url,status', 'receipts.user:id,name'];

    public function toArray($request)
    {
        $notice = $this->resource;
        $notice->loadMissing(self::RELATIONS);
        $author = $notice->user;
        $viewer = $request->user();
        $avatar = $author?->getFilamentAvatarUrl();
        $seen = $notice->receipts->filter(fn(DayNoticeReceipt $receipt) => $receipt->seen_at !== null)->sortBy('seen_at');

        return [
            'id' => $notice->id,
            'schedule_type_id' => $notice->schedule_type_id,
            'date' => $notice->date?->toDateString(),
            'until_date' => $notice->until_date?->toDateString(),
            'user' => $author ? [
                'id' => $author->id,
                'name' => $author->name,
                'avatar_url' => $avatar ? asset($avatar) : null,
                'inactive' => $author->isInactive(),
            ] : null,
            'body' => $notice->body,
            'edited' => $notice->edited_at !== null,
            'created_at' => $notice->created_at?->toIso8601String(),
            'seen' => $viewer ? $seen->contains(fn(DayNoticeReceipt $receipt) => $receipt->user_id === $viewer->id) : false,
            'seen_by' => $seen->map(fn(DayNoticeReceipt $receipt) => [
                'id' => $receipt->user_id,
                'name' => $receipt->user?->name,
            ])->filter(fn($person) => $person['name'] !== null)->values(),
            'can' => [
                'edit' => $viewer ? $notice->canEdit($viewer) : false,
                'delete' => $viewer ? $notice->canDelete($viewer) : false,
            ],
        ];
    }
}
