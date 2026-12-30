<?php

namespace App\Notifications;

use App\Models\User;
use App\Services\DayBoard;
use App\Services\Mentions;
use Illuminate\Support\Str;

/**
 * Someone mentioned the person (@Name) in a schedule message, a day message or a notice. Sent
 * right away, never held for the email summary; whoever it mentions gets this one instead of
 * the ordinary "wrote on..." notice.
 */
class MentionedYou extends AppNotification
{
    private const PREVIEW_LENGTH = 140;

    public function __construct(
        private readonly User $author,
        /** where: "Passeios on 24/12/2026 10:00", "Abrigo on 26/12/2026" */
        private readonly string $where,
        private readonly string $message,
        private readonly string $link,
    ) {
    }

    protected function title(): string
    {
        return __(':name mentioned you', ['name' => $this->author->name]);
    }

    protected function body(): string
    {
        return $this->where . "\n" . Str::limit(Str::squish(Mentions::plain($this->message)), self::PREVIEW_LENGTH);
    }

    protected function path(): string
    {
        return $this->link;
    }

    protected function mailLines(): array
    {
        return [__('On :where:', ['where' => $this->where]), ...DayBoard::mailLines($this->message)];
    }

    protected function mailActionLabel(): string
    {
        return __('Open');
    }
}
