<x-filament-panels::page>
    <style>
        .lead-board {
            display: flex;
            gap: 1rem;
            overflow-x: auto;
            padding-bottom: 0.5rem;
            align-items: stretch;
        }

        .lead-board-column {
            display: flex;
            flex-direction: column;
            flex: 0 0 18rem;
            width: 18rem;
            border-radius: 0.75rem;
            background: color-mix(in srgb, var(--gray-50) 100%, transparent);
            box-shadow: inset 0 0 0 1px color-mix(in srgb, var(--gray-950) 5%, transparent);
        }

        .lead-board-column-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.5rem;
            padding: 0.625rem 0.75rem;
            border-bottom: 1px solid color-mix(in srgb, var(--gray-200) 100%, transparent);
        }

        .lead-board-column-title {
            margin: 0;
            font-size: 0.875rem;
            font-weight: 600;
            color: var(--gray-950);
        }

        .lead-board-column-count {
            font-size: 0.75rem;
            color: var(--gray-500);
        }

        .lead-board-column-body {
            display: flex;
            flex: 1 1 auto;
            flex-direction: column;
            gap: 0.5rem;
            min-height: 10rem;
            padding: 0.5rem;
        }

        .lead-board-card {
            cursor: grab;
            border-radius: 0.5rem;
            background: var(--color-white, #fff);
            padding: 0.75rem;
            box-shadow:
                0 1px 2px color-mix(in srgb, var(--gray-950) 6%, transparent),
                inset 0 0 0 1px color-mix(in srgb, var(--gray-950) 5%, transparent);
        }

        .lead-board-card:active {
            cursor: grabbing;
        }

        .lead-board-card-title {
            font-size: 0.875rem;
            font-weight: 500;
            color: var(--primary-600, var(--color-primary-600, #65a30d));
            text-decoration: none;
        }

        .lead-board-card-title:hover {
            text-decoration: underline;
        }

        .lead-board-card-meta {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 0.375rem;
            margin-top: 0.5rem;
            font-size: 0.75rem;
            color: var(--gray-500);
        }

        .lead-board-card-badge {
            border-radius: 0.375rem;
            background: color-mix(in srgb, var(--gray-100) 100%, transparent);
            padding: 0.125rem 0.375rem;
            font-weight: 500;
            color: var(--gray-700);
        }

        .lead-board-card-agents,
        .lead-board-card-office {
            margin: 0.5rem 0 0;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            font-size: 0.75rem;
            color: var(--gray-500);
        }

        .lead-board-card-office {
            margin-top: 0.25rem;
            color: var(--gray-400);
        }

        .lead-board-empty {
            margin: 0;
            padding: 1.5rem 0.25rem;
            text-align: center;
            font-size: 0.75rem;
            color: var(--gray-400);
        }

        .lead-board-filters {
            margin-bottom: 1rem;
        }

        .fi-sortable-ghost {
            opacity: 0.55;
        }

        html.dark .lead-board-column,
        .dark .lead-board-column {
            background: color-mix(in srgb, var(--color-white, #fff) 5%, transparent);
            box-shadow: inset 0 0 0 1px color-mix(in srgb, var(--color-white, #fff) 10%, transparent);
        }

        html.dark .lead-board-column-header,
        .dark .lead-board-column-header {
            border-bottom-color: color-mix(in srgb, var(--color-white, #fff) 10%, transparent);
        }

        html.dark .lead-board-column-title,
        .dark .lead-board-column-title {
            color: var(--color-white, #fff);
        }

        html.dark .lead-board-card,
        .dark .lead-board-card {
            background: var(--gray-900);
            box-shadow:
                0 1px 2px color-mix(in srgb, var(--color-black, #000) 35%, transparent),
                inset 0 0 0 1px color-mix(in srgb, var(--color-white, #fff) 10%, transparent);
        }

        html.dark .lead-board-card-title,
        .dark .lead-board-card-title {
            color: var(--primary-400, var(--color-primary-400, #a3e635));
        }

        html.dark .lead-board-card-badge,
        .dark .lead-board-card-badge {
            background: color-mix(in srgb, var(--color-white, #fff) 10%, transparent);
            color: var(--gray-200);
        }
    </style>

    <div class="lead-board-filters">
        {{ $this->getFiltersForm() }}
    </div>

    <script>
        function refreshLeadBoardCounts() {
            document.querySelectorAll('.lead-board-column').forEach((column) => {
                const badge = column.querySelector('.lead-board-column-count')

                if (! badge) {
                    return
                }

                const count = column.querySelectorAll('[data-lead-id]').length
                badge.textContent = count
                badge.dataset.count = String(count)
            })
        }
    </script>

    <div class="lead-board">
        @foreach ($this->statuses as $status)
            @php
                $leads = $this->leadsByStatus->get($status->id, collect());
            @endphp

            <section
                wire:key="lead-board-status-{{ $status->id }}"
                class="lead-board-column"
                aria-label="{{ $status->name }} leads"
            >
                <header class="lead-board-column-header">
                    <h3 class="lead-board-column-title">
                        {{ $status->name }}
                    </h3>
                    <span
                        wire:key="lead-board-count-{{ $status->id }}-{{ $leads->count() }}"
                        class="lead-board-column-count"
                        data-count="{{ $leads->count() }}"
                    >
                        {{ $leads->count() }}
                    </span>
                </header>

                <div
                    wire:key="lead-board-column-{{ $status->id }}-{{ $leads->pluck('id')->join('-') }}"
                    data-status-id="{{ $status->id }}"
                    class="lead-board-column-body"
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

                                refreshLeadBoardCounts()
                                $wire.moveLead(leadId, statusId).then(() => refreshLeadBoardCounts())
                            },
                        })
                    "
                >
                    @forelse ($leads as $lead)
                        <article
                            wire:key="lead-board-card-{{ $lead->id }}"
                            data-lead-id="{{ $lead->id }}"
                            class="lead-board-card"
                        >
                            <a
                                href="{{ $this->editUrl($lead) }}"
                                class="lead-board-card-title"
                            >
                                {{ $lead->full_name }}
                            </a>

                            <div class="lead-board-card-meta">
                                <span class="lead-board-card-badge">
                                    {{ $lead->type->getLabel() }}
                                </span>

                                @if ($lead->source)
                                    <span>{{ $lead->source->name }}</span>
                                @endif
                            </div>

                            @if ($lead->agents->isNotEmpty())
                                <p class="lead-board-card-agents">
                                    {{ $lead->agents->pluck('name')->join(', ') }}
                                </p>
                            @endif

                            @if (auth()->user()?->seesAllOffices() && $lead->office)
                                <p class="lead-board-card-office">
                                    {{ $lead->office->name }}
                                </p>
                            @endif
                        </article>
                    @empty
                        <p class="lead-board-empty">
                            No leads
                        </p>
                    @endforelse
                </div>
            </section>
        @endforeach
    </div>
</x-filament-panels::page>
