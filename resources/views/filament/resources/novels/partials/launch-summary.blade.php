{{--
    建书确认步的摘要。参数：
    $groups = list<{title: string, rows: list<{label: string, value: string, note?: string}>}>
    $notice = string
--}}
<div class="nf-launch">
    <style>
        .nf-launch { display: grid; gap: 1.35rem; }
        .nf-launch h3 {
            margin: 0 0 0.65rem;
            padding-bottom: 0.4rem;
            border-bottom: 1px solid color-mix(in srgb, var(--gray-400) 40%, transparent);
            font-size: 0.8125rem;
            font-weight: 600;
            letter-spacing: 0.06em;
            color: var(--gray-700);
        }
        .dark .nf-launch h3 { color: var(--gray-200); }
        .nf-launch-dl { margin: 0; }
        .nf-launch-row {
            display: grid;
            grid-template-columns: 6.5rem minmax(0, 1fr);
            column-gap: 1.25rem;
            align-items: baseline;
            padding: 0.7rem 0;
            border-top: 1px solid color-mix(in srgb, var(--gray-400) 40%, transparent);
        }
        .nf-launch-dl .nf-launch-row:first-child { border-top: 0; padding-top: 0.15rem; }
        .nf-launch dt {
            margin: 0;
            color: var(--gray-500);
            font-size: 0.875rem;
            line-height: 1.6;
        }
        .nf-launch dd {
            margin: 0;
            color: inherit;
            line-height: 1.65;
            overflow-wrap: anywhere;
            white-space: pre-line;
        }
        .nf-launch-aside {
            margin: 0.25rem 0 0;
            color: var(--gray-500);
            font-size: 0.875rem;
            line-height: 1.65;
            white-space: normal;
        }
        .nf-launch-foot {
            margin: 0;
            padding: 0.8rem 1rem;
            border-radius: 0.75rem;
            background: var(--gray-50);
            color: var(--gray-600);
            font-size: 0.875rem;
            line-height: 1.65;
        }
        .dark .nf-launch-foot { background: color-mix(in srgb, var(--gray-800) 75%, transparent); }
        @media (max-width: 40rem) {
            .nf-launch-row { grid-template-columns: 1fr; row-gap: 0.1rem; padding: 0.65rem 0; }
        }
    </style>
    @foreach ($groups as $group)
        <section>
            <h3>{{ $group['title'] }}</h3>
            <dl class="nf-launch-dl">
                @foreach ($group['rows'] as $row)
                    <div class="nf-launch-row">
                        <dt>{{ $row['label'] }}</dt>
                        <dd>
                            {{ $row['value'] }}
                            @if (filled($row['note'] ?? null))
                                <p class="nf-launch-aside">{{ $row['note'] }}</p>
                            @endif
                        </dd>
                    </div>
                @endforeach
            </dl>
        </section>
    @endforeach
    <p class="nf-launch-foot">{{ $notice }}</p>
</div>
