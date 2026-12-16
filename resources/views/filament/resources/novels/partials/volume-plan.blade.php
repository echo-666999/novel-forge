{{--
    当前冻结的分卷：每卷一张可展开的卡片，卡片头是卷名、章范围和在走线索，展开后是卷目标、对手、高潮、卷末状态和卷内的弧。
    正在写的卷默认展开。参数：$volumes（冻结结构）、$current（下一章所在卷的序号，null 表示都收起）、$threads（线索编号 => 名称）。
    后台未编译自定义主题，使用本组件局部样式。
--}}
<div class="nf-vol">
    <style>
        .nf-vol { display: grid; gap: .75rem; font-size: .875rem; line-height: 1.7; color: var(--gray-700); }
        .nf-vol-card { border: 1px solid var(--gray-200); border-radius: .75rem; overflow: hidden; }
        .nf-vol-card[open] { border-color: var(--primary-300); }
        .nf-vol-head { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem .75rem; padding: .75rem 1rem; cursor: pointer; list-style: none; background: var(--gray-50); }
        .nf-vol-head::-webkit-details-marker { display: none; }
        .nf-vol-head::before { content: '▸'; color: var(--gray-400); transition: transform .15s; }
        .nf-vol-card[open] > .nf-vol-head::before { transform: rotate(90deg); }
        .nf-vol-title { font-weight: 600; color: var(--gray-950); }
        .nf-vol-badge { display: inline-flex; align-items: center; padding: .0625rem .5rem; border-radius: 9999px; font-size: .75rem; font-weight: 600; white-space: nowrap; background: var(--gray-100); color: var(--gray-600); }
        .nf-vol-badge-current, .nf-vol-badge-write { background: var(--primary-50); color: var(--primary-700); }
        .nf-vol-badge-done { background: var(--success-50); color: var(--success-700); }
        .nf-vol-badge-detail { background: var(--info-50); color: var(--info-700); }
        .nf-vol-badge-coarse { background: var(--warning-50); color: var(--warning-700); }
        .nf-vol-note { margin: .25rem 0 0; color: var(--gray-600); font-size: .8125rem; }
        .nf-vol-issues { margin: .375rem 0 0; padding-left: 1.1rem; color: var(--warning-700); font-size: .8125rem; }
        .nf-vol-loose { padding: .75rem 1rem; border: 1px solid var(--warning-300); border-radius: .75rem; }
        .nf-vol-goal { flex-basis: 100%; padding-left: 1.25rem; color: var(--gray-500); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .nf-vol-card[open] .nf-vol-goal { display: none; }
        .nf-vol-body { display: grid; gap: 1rem; padding: 1rem 1.25rem 1.25rem; }
        .nf-vol-fields { display: grid; gap: .5rem; margin: 0; }
        .nf-vol-field { display: grid; grid-template-columns: 6.5rem 1fr; gap: .75rem; }
        .nf-vol-field dt { color: var(--gray-500); font-weight: 500; }
        .nf-vol-field dd { margin: 0; color: var(--gray-800); }
        .nf-vol-arcs-title { margin: 0 0 .5rem; font-size: .8125rem; font-weight: 600; color: var(--gray-500); }
        .nf-vol-arcs { display: grid; gap: .5rem; }
        .nf-vol-arc { display: grid; grid-template-columns: 7rem 1fr; gap: .75rem; padding: .625rem .75rem; border-radius: .5rem; background: var(--gray-50); }
        .nf-vol-arc-range { color: var(--gray-500); font-variant-numeric: tabular-nums; white-space: nowrap; }
        .nf-vol-arc-name { font-weight: 600; color: var(--gray-950); }
        .nf-vol-arc-detail { color: var(--gray-500); font-size: .8125rem; }
        @media (max-width: 640px) { .nf-vol-field, .nf-vol-arc { grid-template-columns: 1fr; gap: .125rem; } }
        .dark .nf-vol { color: var(--gray-300); }
        .dark .nf-vol-card { border-color: var(--gray-700); }
        .dark .nf-vol-card[open] { border-color: var(--primary-700); }
        .dark .nf-vol-head, .dark .nf-vol-arc { background: color-mix(in oklab, var(--gray-800) 60%, transparent); }
        .dark .nf-vol-title, .dark .nf-vol-arc-name { color: var(--gray-50); }
        .dark .nf-vol-field dd { color: var(--gray-200); }
        .dark .nf-vol-badge { background: var(--gray-800); color: var(--gray-300); }
        .dark .nf-vol-badge-current, .dark .nf-vol-badge-write { background: color-mix(in oklab, var(--primary-500) 20%, transparent); color: var(--primary-300); }
        .dark .nf-vol-badge-done { background: color-mix(in oklab, var(--success-500) 20%, transparent); color: var(--success-300); }
        .dark .nf-vol-badge-detail { background: color-mix(in oklab, var(--info-500) 20%, transparent); color: var(--info-300); }
        .dark .nf-vol-badge-coarse, .dark .nf-vol-issues { background: transparent; color: var(--warning-300); }
        .dark .nf-vol-loose { border-color: var(--warning-700); }
    </style>

    @php
        $loose = $loose ?? ['rhythm' => [], 'volume' => []];
        $badge = fn (string $status): string => match ($status) {
            '已完成' => 'nf-vol-badge-done', '在写' => 'nf-vol-badge-write', '已细化' => 'nf-vol-badge-detail', '只有粗纲' => 'nf-vol-badge-coarse', default => '',
        };
    @endphp

    @if ($loose['rhythm'] !== [] || $loose['volume'] !== [])
        <div class="nf-vol-loose">
            @if ($loose['rhythm'] !== [])
                <p class="nf-vol-arcs-title">节奏提醒</p>
                <ul class="nf-vol-issues">@foreach ($loose['rhythm'] as $issue)<li>{{ $issue }}</li>@endforeach</ul>
            @endif
            @if ($loose['volume'] !== [])
                <p class="nf-vol-arcs-title">分卷提醒</p>
                <ul class="nf-vol-issues">@foreach ($loose['volume'] as $issue)<li>{{ $issue }}</li>@endforeach</ul>
            @endif
        </div>
    @endif

    @forelse ($volumes as $index => $volume)
        @php
            $turning = (string) ($volume['turning_point'] ?? '');
            $isOpponent = str_starts_with($turning, '主要对手与矛盾：');
        @endphp
        <details class="nf-vol-card" @if ($index === $current) open @endif>
            <summary class="nf-vol-head">
                <span class="nf-vol-title">{{ $volume['title'] }}</span>
                <span class="nf-vol-badge">第{{ $volume['start'] }}–{{ $volume['end'] }}章</span>
                @if (filled($volume['status'] ?? null))
                    <span class="nf-vol-badge {{ $badge($volume['status']) }}">{{ $volume['status'] }}</span>
                @endif
                @if (filled($volume['progress'] ?? null))
                    <span class="nf-vol-badge">{{ $volume['progress'] }}</span>
                @endif
                @if ($index === $current)
                    <span class="nf-vol-badge nf-vol-badge-current">正在写</span>
                @endif
                @foreach ($volume['threads_in_play'] ?? [] as $key)
                    <span class="nf-vol-badge">{{ $threads[$key] ?? $key }}</span>
                @endforeach
                <span class="nf-vol-goal">{{ $volume['goal'] }}</span>
            </summary>
            <div class="nf-vol-body">
                <dl class="nf-vol-fields">
                    <div class="nf-vol-field"><dt>本卷目标</dt><dd>{{ $volume['goal'] }}</dd></div>
                    <div class="nf-vol-field"><dt>{{ $isOpponent ? '对手与矛盾' : '转折' }}</dt><dd>{{ $isOpponent ? mb_substr($turning, 8) : $turning }}</dd></div>
                    <div class="nf-vol-field"><dt>高潮</dt><dd>{{ $volume['climax'] }}</dd></div>
                    <div class="nf-vol-field"><dt>卷末状态</dt><dd>{{ $volume['ending_state'] }}</dd></div>
                </dl>
                @if (filled($volume['landing'] ?? null))
                    <p class="nf-vol-note">{{ $volume['landing'] }}</p>
                @endif
                @if (filled($volume['recap'] ?? null))
                    <p class="nf-vol-note">{{ $volume['recap'] }}</p>
                @endif
                @if (($volume['rhythm'] ?? []) !== [])
                    <p class="nf-vol-arcs-title">节奏提醒</p>
                    <ul class="nf-vol-issues">@foreach ($volume['rhythm'] as $issue)<li>{{ $issue }}</li>@endforeach</ul>
                @endif
                @if (($volume['volume_issues'] ?? []) !== [])
                    <p class="nf-vol-arcs-title">分卷提醒</p>
                    <ul class="nf-vol-issues">@foreach ($volume['volume_issues'] as $issue)<li>{{ $issue }}</li>@endforeach</ul>
                @endif
                @if (($volume['arcs'] ?? []) !== [])
                    <div>
                        <p class="nf-vol-arcs-title">单元（{{ count($volume['arcs']) }}）</p>
                        <div class="nf-vol-arcs">
                            @foreach ($volume['arcs'] as $arc)
                                <div class="nf-vol-arc">
                                    <span class="nf-vol-arc-range">第{{ $arc['start'] }}–{{ $arc['end'] }}章</span>
                                    <div>
                                        <div>
                                            <span class="nf-vol-arc-name">{{ $arc['title'] }}</span>
                                            @if (filled($arc['status'] ?? null))
                                                <span class="nf-vol-badge {{ $badge($arc['status']) }}">{{ $arc['status'] }}</span>
                                            @endif
                                            @if (filled($arc['progress'] ?? null))
                                                <span class="nf-vol-badge">{{ $arc['progress'] }}</span>
                                            @endif
                                            ：{{ $arc['goal'] }}
                                        </div>
                                        <div class="nf-vol-arc-detail">转折：{{ $arc['turning_point'] }}　高潮：{{ $arc['climax'] }}</div>
                                        @if (filled($arc['landing'] ?? null))
                                            <p class="nf-vol-note">{{ $arc['landing'] }}</p>
                                        @endif
                                        @if (filled($arc['recap'] ?? null))
                                            <p class="nf-vol-note">{{ $arc['recap'] }}</p>
                                        @endif
                                        @if (($arc['rhythm'] ?? []) !== [])
                                            <p class="nf-vol-arcs-title">节奏提醒</p>
                                            <ul class="nf-vol-issues">@foreach ($arc['rhythm'] as $issue)<li>{{ $issue }}</li>@endforeach</ul>
                                        @endif
                                        @if (($arc['volume_issues'] ?? []) !== [])
                                            <p class="nf-vol-arcs-title">分卷提醒</p>
                                            <ul class="nf-vol-issues">@foreach ($arc['volume_issues'] as $issue)<li>{{ $issue }}</li>@endforeach</ul>
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif
            </div>
        </details>
    @empty
        <p style="color: var(--gray-500)">尚无冻结的分卷；旧书可点右上角“编辑并保存新版本”手动建立。</p>
    @endforelse
</div>
