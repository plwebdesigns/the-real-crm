<x-filament-panels::page>
    @if (auth()->user()?->is_super_admin)
        <div class="mb-4 max-w-xs">
            <label for="lead-board-location" class="fi-fo-field-label-label mb-1 block text-sm font-medium text-gray-950 dark:text-white">
                Location
            </label>
            <select
                id="lead-board-location"
                wire:model.live="locationId"
                class="fi-select-input block w-full rounded-lg border-none bg-white px-3 py-2 text-sm text-gray-950 shadow-sm ring-1 ring-gray-950/10 outline-none dark:bg-white/5 dark:text-white dark:ring-white/20"
            >
                <option value="">All locations</option>
                @foreach ($this->locations as $location)
                    <option value="{{ $location->id }}">{{ $location->name }}</option>
                @endforeach
            </select>
        </div>
    @endif

    <div class="flex gap-4 overflow-x-auto pb-2">
        @foreach ($this->statuses as $status)
            @php
                $leads = $this->leadsByStatus->get($status->id, collect());
            @endphp

            <section
                wire:key="lead-board-status-{{ $status->id }}"
                class="flex w-72 shrink-0 flex-col rounded-xl bg-gray-50 ring-1 ring-gray-950/5 dark:bg-white/5 dark:ring-white/10"
                aria-label="{{ $status->name }} leads"
            >
                <header class="flex items-center justify-between gap-2 border-b border-gray-200 px-3 py-2.5 dark:border-white/10">
                    <h3 class="text-sm font-semibold text-gray-950 dark:text-white">
                        {{ $status->name }}
                    </h3>
                    <span class="text-xs text-gray-500 dark:text-gray-400">
                        {{ $leads->count() }}
                    </span>
                </header>

                <div
                    wire:key="lead-board-column-{{ $status->id }}-{{ $leads->pluck('id')->join('-') }}"
                    data-status-id="{{ $status->id }}"
                    class="flex min-h-40 flex-1 flex-col gap-2 p-2"
                    x-data
                    x-init="
                        Sortable.create($el, {
                            group: 'lead-board',
                            animation: 150,
                            draggable: '[data-lead-id]',
                            filter: 'a',
                            preventOnFilter: false,
                            ghostClass: 'fi-sortable-ghost',
                            emptyInsertThreshold: 24,
                            onAdd(event) {
                                const leadId = event.item.dataset.leadId
                                const statusId = $el.dataset.statusId

                                if (! leadId || ! statusId) {
                                    return
                                }

                                $wire.moveLead(leadId, statusId)
                            },
                        })
                    "
                >
                    @forelse ($leads as $lead)
                        <article
                            wire:key="lead-board-card-{{ $lead->id }}"
                            data-lead-id="{{ $lead->id }}"
                            class="cursor-grab rounded-lg bg-white p-3 shadow-sm ring-1 ring-gray-950/5 active:cursor-grabbing dark:bg-gray-900 dark:ring-white/10"
                        >
                            <a
                                href="{{ $this->editUrl($lead) }}"
                                class="text-sm font-medium text-primary-600 hover:underline dark:text-primary-400"
                            >
                                {{ $lead->full_name }}
                            </a>

                            <div class="mt-2 flex flex-wrap items-center gap-1.5 text-xs text-gray-500 dark:text-gray-400">
                                <span class="rounded-md bg-gray-100 px-1.5 py-0.5 font-medium text-gray-700 dark:bg-white/10 dark:text-gray-200">
                                    {{ $lead->type->getLabel() }}
                                </span>

                                @if ($lead->source)
                                    <span>{{ $lead->source->name }}</span>
                                @endif
                            </div>

                            @if ($lead->agents->isNotEmpty())
                                <p class="mt-2 truncate text-xs text-gray-500 dark:text-gray-400">
                                    {{ $lead->agents->pluck('name')->join(', ') }}
                                </p>
                            @endif

                            @if (auth()->user()?->is_super_admin && $lead->office)
                                <p class="mt-1 truncate text-xs text-gray-400 dark:text-gray-500">
                                    {{ $lead->office->name }}
                                </p>
                            @endif
                        </article>
                    @empty
                        <p class="px-1 py-6 text-center text-xs text-gray-400 dark:text-gray-500">
                            No leads
                        </p>
                    @endforelse
                </div>
            </section>
        @endforeach
    </div>
</x-filament-panels::page>
