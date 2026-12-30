<?php

namespace App\Filament\Forms\Components;

use App\Services\Mentions;
use Closure;
use Filament\Forms\Components\Textarea;
use Filament\Support\Components\Attributes\Exposed;
use Illuminate\Support\Js;
use Livewire\Attributes\Renderless;

/**
 * Filament's textarea with an @ picker, like the app's: typing @ and part of a name lists the
 * people who may be mentioned there (mentionCandidatesUsing); picking one inserts their token,
 * @[Name](id) (Mentions). The text stays plain; the picker is an Alpine component
 * (resources/views/partials/mention-picker.blade.php, loaded on every panel page).
 */
class MentionTextarea extends Textarea
{
    /** @var (Closure(string): iterable<\App\Models\User>)|null */
    protected ?Closure $mentionCandidates = null;

    /** Who the picker offers for a search: Mentions::candidates(...). */
    public function mentionCandidatesUsing(?Closure $callback): static
    {
        $this->mentionCandidates = $callback;

        return $this;
    }

    /** Called by the picker. */
    #[Exposed]
    #[Renderless]
    public function getMentionResults(string $search = ''): array
    {
        if (! $this->mentionCandidates) {
            return [];
        }

        $people = $this->evaluate($this->mentionCandidates, ['search' => mb_substr($search, 0, 60)]);

        return collect($people)->map(fn($person) => Mentions::forPicker($person))->values()->all();
    }

    public function toEmbeddedHtml(): string
    {
        $html = parent::toEmbeddedHtml();
        $key = Js::from($this->getKey());
        $hint = e(__('Type @ to mention someone'));
        $none = e(__('Nobody found'));

        return <<<HTML
            <div x-data="mentionPicker({ key: {$key} })"
                x-on:input="onInput()" x-on:click="onInput()" x-on:keydown="onKeydown(\$event)"
                x-on:click.outside="close()" style="position: relative">
                {$html}
                <p class="fi-fo-field-wrp-helper-text" style="margin-top: .25rem; font-size: .75rem; opacity: .7">{$hint}</p>
                <ul x-show="open" x-cloak role="listbox" class="mention-picker-list">
                    <template x-for="(person, index) in items" :key="person.id">
                        <li role="option" :aria-selected="index === active"
                            x-on:mousedown.prevent="pick(person)" x-on:mouseenter="active = index"
                            :class="index === active && 'is-active'">
                            <span x-text="person.name"></span>
                        </li>
                    </template>
                    <li x-show="searched && items.length === 0" class="is-empty">{$none}</li>
                </ul>
            </div>
            HTML;
    }
}
