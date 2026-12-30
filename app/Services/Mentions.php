<?php

namespace App\Services;

use App\Models\MessageMention;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * @mentions in what people write (schedule messages, day messages, notices).
 *
 * In the text a mention is a token, @[Ana Silva](12): names aren't unique, so it keeps the id.
 * The apps insert it from a picker; on save every token is checked (resolve): the person exists,
 * is active and approved and may see where it is written. Anything else is left as plain "@Name".
 * Who a message mentions is also stored (message_mentions), so an edit only tells the people it
 * adds. Emails and push show the plain "@Ana Silva" (plain).
 */
class Mentions
{
    /** @[name](id): a name without brackets or line breaks. */
    public const PATTERN = '/@\[([^\[\]\r\n]{1,120})\]\((\d{1,10})\)/u';

    /** How many people the picker offers at once. */
    public const PICKER_LIMIT = 8;

    /**
     * The text with its mentions checked, and who it mentions. A valid token keeps the person's
     * current name (nobody passes for someone else); an invalid one becomes "@name".
     *
     * @param  callable(User): bool  $maySee  whether that person may see where it is written
     * @return array{0: string, 1: list<int>}
     */
    public static function resolve(string $text, callable $maySee): array
    {
        preg_match_all(self::PATTERN, $text, $matches);
        $ids = array_values(array_unique(array_map('intval', $matches[2] ?? [])));

        if ($ids === []) {
            return [$text, []];
        }

        $people = User::query()->whereKey($ids)->where('status', true)->whereNotNull('approved_at')->get()->keyBy('id');
        $mentioned = [];

        $text = preg_replace_callback(self::PATTERN, function (array $match) use ($people, $maySee, &$mentioned) {
            $person = $people->get((int) $match[2]);

            if (! $person || ! $maySee($person)) {
                return '@' . $match[1];
            }

            $mentioned[$person->id] = true;

            return static::token($person);
        }, $text);

        return [$text, array_map('intval', array_keys($mentioned))];
    }

    /** The token for a person: @[Name](id). */
    public static function token(User $person): string
    {
        return '@[' . static::safeName($person->name) . '](' . $person->id . ')';
    }

    /** A name as a token holds it: no brackets, no line breaks. */
    public static function safeName(string $name): string
    {
        return trim(preg_replace('/[\[\]\r\n]+/u', ' ', $name)) ?: '?';
    }

    /** The text as people read it outside the apps (emails, push): "@Ana Silva". */
    public static function plain(?string $text): string
    {
        return (string) preg_replace(self::PATTERN, '@$1', (string) $text);
    }

    /** The text as safe HTML for the admin panel: mentions as a highlighted "@Name" (CSS .mention). */
    public static function html(?string $text): \Illuminate\Support\HtmlString
    {
        $html = preg_replace(self::PATTERN, '<span class="mention">@$1</span>', e((string) $text));

        return new \Illuminate\Support\HtmlString(nl2br((string) $html));
    }

    /**
     * Stores who the message mentions now; returns the ids it did not mention before (they are
     * the ones to tell).
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    public static function sync(Model $message, array $ids): array
    {
        $before = MessageMention::query()
            ->where('message_type', $message->getMorphClass())
            ->where('message_id', $message->getKey())
            ->pluck('user_id')
            ->map(fn($id) => (int) $id)
            ->all();

        $added = array_values(array_diff($ids, $before));
        $removed = array_values(array_diff($before, $ids));

        if ($removed !== []) {
            MessageMention::query()
                ->where('message_type', $message->getMorphClass())
                ->where('message_id', $message->getKey())
                ->whereIn('user_id', $removed)
                ->delete();
        }

        foreach ($added as $id) {
            MessageMention::create([
                'message_type' => $message->getMorphClass(),
                'message_id' => $message->getKey(),
                'user_id' => $id,
            ]);
        }

        return $added;
    }

    /**
     * Who the picker offers: active, approved people whose name has $search, who may see where it
     * is written; the ones listed in $first (the people on it, its managers) come first.
     *
     * @param  callable(User): bool  $maySee
     * @param  list<int>  $first  ids in the order they come first
     * @return Collection<int, User>
     */
    public static function candidates(string $search, callable $maySee, array $first = [], ?int $except = null): Collection
    {
        $search = trim($search);
        $query = User::query()
            ->where('status', true)
            ->whereNotNull('approved_at')
            ->when($except, fn($q) => $q->whereKeyNot($except))
            ->when($search !== '', fn($q) => $q->where('name', 'like', '%' . addcslashes($search, '%_\\') . '%'));

        // without a search, only the people on it (and its managers): not the whole list of users
        if ($search === '') {
            $query->whereKey($first === [] ? [0] : $first);
        }

        $rank = array_flip($first);

        return $query->orderBy('name')
            ->limit(60)
            ->get()
            ->filter(fn(User $person) => $maySee($person))
            ->sortBy(fn(User $person) => [$rank[$person->id] ?? PHP_INT_MAX, mb_strtolower($person->name)])
            ->take(self::PICKER_LIMIT)
            ->values();
    }

    /** One person for the picker. */
    public static function forPicker(User $person, array $onIt = []): array
    {
        $avatar = $person->getFilamentAvatarUrl();

        return [
            'id' => $person->id,
            'name' => $person->name,
            'token' => static::token($person),
            'avatar_url' => $avatar ? asset($avatar) : null,
            // on the schedule / that day: shown first, marked in the picker
            'here' => in_array($person->id, $onIt, true),
        ];
    }
}
