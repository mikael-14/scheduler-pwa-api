{{-- The @ picker of MentionTextarea (App\Filament\Forms\Components): an Alpine component, on every panel page --}}
<style>
    .mention-picker-list { position: absolute; z-index: 50; left: 0; right: 0; margin-top: .25rem; max-height: 16rem; overflow-y: auto; padding: .25rem; border-radius: .5rem; background: #fff; box-shadow: 0 10px 15px -3px rgb(0 0 0 / .1), 0 0 0 1px rgb(0 0 0 / .05); }
    .mention-picker-list li { display: flex; align-items: center; gap: .5rem; padding: .375rem .625rem; border-radius: .375rem; cursor: pointer; font-size: .875rem; }
    .mention-picker-list li.is-active { background: rgb(0 0 0 / .06); }
    .mention-picker-list li.is-empty { cursor: default; opacity: .6; }
    .dark .mention-picker-list { background: rgb(24 24 27); color: #fff; box-shadow: 0 0 0 1px rgb(255 255 255 / .1); }
    .dark .mention-picker-list li.is-active { background: rgb(255 255 255 / .08); }
    /* a mention in a message (Mentions::html) */
    .mention { font-weight: 600; color: var(--primary-600); }
    .dark .mention { color: var(--primary-400); }
</style>
<script>
    document.addEventListener('alpine:init', () => {
        window.Alpine.data('mentionPicker', ({ key }) => ({
            open: false,
            searched: false,
            items: [],
            active: 0,
            start: null,
            query: '',
            timer: null,
            seq: 0,

            textarea() {
                return this.$root.querySelector('textarea')
            },

            // the "@part-of-a-name" just before the caret, if any
            onInput() {
                const el = this.textarea()
                if (!el || el.selectionStart !== el.selectionEnd) return this.close()

                const before = el.value.slice(0, el.selectionStart)
                const match = before.match(/(?:^|\s)@([^\s@\[\]()]{0,30})$/u)
                if (!match) return this.close()

                this.start = el.selectionStart - match[1].length - 1
                this.query = match[1]
                clearTimeout(this.timer)
                this.timer = setTimeout(() => this.search(), 150)
            },

            async search() {
                const seq = ++this.seq
                const items = await this.$wire.callSchemaComponentMethod(key, 'getMentionResults', { search: this.query })
                if (seq !== this.seq) return

                this.items = Array.isArray(items) ? items : []
                this.active = 0
                this.searched = true
                this.open = true
            },

            onKeydown(event) {
                if (!this.open) return

                if (event.key === 'ArrowDown' && this.items.length) {
                    event.preventDefault()
                    this.active = (this.active + 1) % this.items.length
                } else if (event.key === 'ArrowUp' && this.items.length) {
                    event.preventDefault()
                    this.active = (this.active - 1 + this.items.length) % this.items.length
                } else if ((event.key === 'Enter' || event.key === 'Tab') && this.items.length) {
                    event.preventDefault()
                    event.stopPropagation()
                    this.pick(this.items[this.active])
                } else if (event.key === 'Escape') {
                    // closes the list, not the modal
                    event.preventDefault()
                    event.stopPropagation()
                    this.close()
                }
            },

            // "@ana" becomes "@[Ana Silva](12) "; the textarea's own model follows (input event)
            pick(person) {
                const el = this.textarea()
                if (!el || this.start === null) return

                const text = person.token + ' '
                el.value = el.value.slice(0, this.start) + text + el.value.slice(el.selectionStart)
                const caret = this.start + text.length
                el.setSelectionRange(caret, caret)
                el.dispatchEvent(new Event('input', { bubbles: true }))
                this.close()
                el.focus()
            },

            close() {
                clearTimeout(this.timer)
                this.seq++
                this.open = false
                this.searched = false
                this.items = []
                this.start = null
            },
        }))
    })
</script>
