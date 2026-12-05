@php
    use App\Support\LeadEmailMerge;
@endphp

<div
    class="flex flex-wrap gap-2"
    x-data="{
        focused: false,
        init() {
            const wrapper = this.$root.closest('[data-field-wrapper]')

            wrapper?.addEventListener('focusin', (event) => {
                if (event.target.matches('textarea, input.fi-input')) {
                    this.focused = true
                }
            })

            wrapper?.addEventListener('focusout', (event) => {
                if (event.target.matches('textarea, input.fi-input')) {
                    this.focused = false
                }
            })
        },
        insert(token) {
            const wrapper = this.$root.closest('[data-field-wrapper]')
            const field = wrapper?.querySelector('textarea, input.fi-input')

            if (! field) {
                return
            }

            const own = field._x_dataStack?.[0]
            const usesAlpineState = field.tagName === 'TEXTAREA'
                && own
                && Object.prototype.hasOwnProperty.call(own, 'state')
            const value = usesAlpineState ? String(own.state ?? '') : String(field.value ?? '')
            const start = this.focused ? Number(field.selectionStart ?? value.length) : value.length
            const end = this.focused ? Number(field.selectionEnd ?? start) : value.length
            const next = value.slice(0, start) + token + value.slice(end)
            const caret = start + token.length

            if (usesAlpineState) {
                own.state = next
            }

            field.value = next
            field.dispatchEvent(new Event('input', { bubbles: true }))
            this.focused = true
            field.focus()
            field.setSelectionRange(caret, caret)

            this.$nextTick(() => {
                field.focus()
                field.setSelectionRange(caret, caret)
            })
        },
    }"
>
    @foreach (LeadEmailMerge::fields() as $token => $label)
        <x-filament::button
            size="sm"
            color="gray"
            type="button"
            :loading-indicator="false"
            data-merge-field="{{ $token }}"
            x-on:mousedown.prevent
            x-on:click="insert({{ \Illuminate\Support\Js::from($token) }})"
        >
            {{ $label }}
        </x-filament::button>
    @endforeach
</div>
