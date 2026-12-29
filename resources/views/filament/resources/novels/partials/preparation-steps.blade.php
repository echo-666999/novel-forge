{{-- 筹备页的步骤条和本页共用样式。参数：$steps = list<{key, number, label, state}> --}}
<nav class="nf-prep" aria-label="筹备步骤">
    <style>
        .nf-prep { --nf-line: color-mix(in srgb, var(--gray-400) 40%, transparent); --nf-soft: color-mix(in srgb, var(--gray-400) 12%, transparent); --nf-tint: color-mix(in srgb, var(--primary-500) 12%, transparent); font-size: .875rem; line-height: 1.65; }
        .nf-prep-muted { color: var(--gray-500); }
        .nf-prep-card { padding: 1.25rem; border: 1px solid var(--nf-line); border-radius: .75rem; }
        .nf-prep-steps { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); margin: 0; padding: 0; list-style: none; border: 1px solid var(--nf-line); border-radius: .75rem; overflow: hidden; }
        .nf-prep-steps li + li { border-inline-start: 1px solid var(--nf-line); }
        .nf-prep-step { display: flex; width: 100%; height: 100%; align-items: center; justify-content: center; gap: .5rem; padding: .75rem .5rem; font-weight: 500; text-align: center; }
        button.nf-prep-step { cursor: pointer; }
        button.nf-prep-step:hover, button.nf-prep-tab:hover { background: var(--nf-soft); }
        .nf-prep-step-current { background: var(--nf-tint); color: color-mix(in srgb, var(--primary-600) 45%, var(--gray-950)); font-weight: 600; }
        .dark .nf-prep-step-current, .dark .nf-prep-tab-current { color: color-mix(in srgb, var(--primary-400) 50%, #fff); }
        .nf-prep-step-closed { color: var(--gray-500); opacity: .8; }
        .nf-prep-num { flex: none; width: 1.6rem; height: 1.6rem; border-radius: 9999px; border: 1px solid currentColor; line-height: 1.5rem; font-size: .75rem; text-align: center; }
        .nf-prep-step-current .nf-prep-num { background: var(--primary-600); border-color: var(--primary-600); color: #fff; }
        @media (max-width: 64rem) {
            .nf-prep-step { flex-direction: column; gap: .3rem; font-size: .8125rem; }
        }
        @media (max-width: 40rem) {
            .nf-prep-steps { grid-template-columns: repeat(3, minmax(0, 1fr)); }
            .nf-prep-steps li:nth-child(4) { border-inline-start: 0; }
            .nf-prep-steps li:nth-child(n+4) { border-top: 1px solid var(--nf-line); }
        }
        .nf-prep-stack { display: grid; gap: 1rem; }
        .nf-prep-row { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .75rem; }
        .nf-prep-group { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; }
        .nf-prep-title { margin: 0; font-size: 1.05rem; font-weight: 600; }
        .nf-prep-tabs { display: flex; flex-wrap: wrap; gap: .5rem; }
        .nf-prep-tab { padding: .4rem .9rem; border: 1px solid var(--nf-line); border-radius: 9999px; cursor: pointer; }
        .nf-prep-tab-current, .nf-prep-tab-current:hover { border-color: var(--primary-500); background: var(--nf-tint); color: color-mix(in srgb, var(--primary-600) 45%, var(--gray-950)); font-weight: 600; }
        .nf-prep-bar { height: .4rem; border-radius: 9999px; background: var(--nf-soft); overflow: hidden; }
        .nf-prep-bar > span { display: block; height: 100%; background: var(--primary-500); }
        .nf-prep-stopped .nf-prep-title { color: var(--danger-600); }
        .dark .nf-prep-stopped .nf-prep-title { color: var(--danger-400); }
        .nf-prep-footer { display: flex; flex-wrap: wrap; justify-content: space-between; gap: .75rem; padding-top: .5rem; }
        .nf-prep-footer .nf-prep-group { margin-inline-start: auto; justify-content: flex-end; }
        .nf-prep-ch { padding: 1rem 0; border-top: 1px solid var(--nf-line); }
        .nf-prep-ch:first-of-type { border-top: 0; padding-top: 0; }
        .nf-prep-ch:last-child { padding-bottom: 0; }
        .nf-prep-dl { display: grid; grid-template-columns: 5rem minmax(0, 1fr); gap: .35rem .75rem; margin: .6rem 0; }
        .nf-prep-dl dt { color: var(--gray-500); }
        .nf-prep-dl dd { margin: 0; overflow-wrap: anywhere; white-space: pre-line; }
        .nf-prep-badge { display: inline-block; margin-inline-start: .4rem; padding: 0 .5rem; border-radius: .375rem; background: var(--nf-soft); font-size: .75rem; font-weight: 500; }
        .nf-prep-badge-on { background: var(--nf-tint); }
        .nf-prep-more summary { cursor: pointer; color: var(--gray-500); width: fit-content; }
        .nf-prep-ai { padding: .75rem 1rem; }
        .nf-prep-text { white-space: pre-line; overflow-wrap: anywhere; }
        .nf-prep-point { margin-top: .5rem; padding: .6rem .8rem; border-radius: .5rem; background: var(--nf-soft); }
        @media (max-width: 40rem) { .nf-prep-dl { grid-template-columns: 1fr; gap: 0; } .nf-prep-dl dd { margin-bottom: .5rem; } }
    </style>
    <ol class="nf-prep-steps">
        @foreach ($steps as $item)
            <li wire:key="prep-step-{{ $item['key'] }}-{{ $item['state'] }}">
                @if ($item['state'] === 'open')
                    <button type="button" class="nf-prep-step" wire:click="goTo('{{ $item['key'] }}')"><span class="nf-prep-num">{{ $item['number'] }}</span>{{ $item['label'] }}</button>
                @else
                    <span class="nf-prep-step nf-prep-step-{{ $item['state'] }}" @if ($item['state'] === 'current') aria-current="step" @else aria-disabled="true" @endif><span class="nf-prep-num">{{ $item['number'] }}</span>{{ $item['label'] }}</span>
                @endif
            </li>
        @endforeach
    </ol>
</nav>
