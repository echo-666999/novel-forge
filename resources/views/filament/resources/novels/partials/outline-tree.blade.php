{{--
    章纲树：卷 → 单元 → 章三层折叠。默认只展开当前单元和下一单元；已写完且未展开的单元只留一行，章名不进入页面。
    展开状态在页面刷新数据时保持（wire:ignore.self）。筛选放进 wire:key，换卷或换单元时整段重绘，避免忽略更新。
    “推进点”“修订”按钮调用页面表格的同名动作。树形视图下表格隐藏，所以这里自己渲染弹窗。
    参数：$tree、$volumeFilter、$unitFilter、$volumeOptions、$unitOptions。
    后台未编译自定义主题，使用本组件局部样式。
--}}
<div class="nf-otree">
    <style>
        .nf-otree { display: grid; gap: .75rem; font-size: .875rem; line-height: 1.6; color: var(--gray-700); }
        .nf-otree details > summary { list-style: none; cursor: pointer; }
        .nf-otree details > summary::-webkit-details-marker { display: none; }
        .nf-otree-caret::before { content: '▸'; display: inline-block; width: 1rem; color: var(--gray-400); transition: transform .15s; }
        .nf-otree details[open] > summary .nf-otree-caret::before { transform: rotate(90deg); }
        .nf-otree-vol { border: 1px solid var(--gray-200); border-radius: .75rem; overflow: hidden; }
        .nf-otree-vol[open] { border-color: var(--primary-300); }
        .nf-otree-vol > summary { display: flex; flex-wrap: wrap; align-items: center; gap: .375rem .75rem; padding: .75rem 1rem; background: var(--gray-50); }
        .nf-otree-vol-title { font-weight: 600; font-size: .9375rem; color: var(--gray-950); }
        .nf-otree-goal { flex-basis: 100%; padding-left: 1rem; color: var(--gray-500); }
        .nf-otree-meta { margin-left: auto; display: flex; flex-wrap: wrap; gap: .375rem; }
        .nf-otree-badge { display: inline-flex; align-items: center; padding: 0 .5rem; border-radius: 9999px; font-size: .75rem; font-weight: 600; line-height: 1.25rem; white-space: nowrap; background: var(--gray-100); color: var(--gray-600); }
        .nf-otree-badge-done { background: var(--success-50); color: var(--success-700); }
        .nf-otree-badge-now { background: var(--primary-50); color: var(--primary-700); }
        .nf-otree-badge-large { background: var(--danger-50); color: var(--danger-700); }
        .nf-otree-badge-medium { background: var(--warning-50); color: var(--warning-700); }
        .nf-otree-badge-thread { background: var(--info-50); color: var(--info-700); }
        .nf-otree-vol-body { display: grid; gap: .5rem; padding: .75rem 1rem 1rem; }
        .nf-otree-arc { border-left: 2px solid var(--gray-200); padding-left: .75rem; }
        .nf-otree-arc[open] { border-left-color: var(--primary-400); }
        .nf-otree-arc > summary { display: flex; flex-wrap: wrap; align-items: center; gap: .25rem .625rem; padding: .375rem 0; }
        .nf-otree-arc-title { font-weight: 600; color: var(--gray-900); }
        .nf-otree-arc .nf-otree-goal { padding-left: 1rem; font-size: .8125rem; }
        .nf-otree-chapters { display: grid; gap: .25rem; padding: .25rem 0 .5rem 1rem; }
        .nf-otree-ch { border-radius: .5rem; }
        .nf-otree-ch:hover, .nf-otree-ch[open] { background: var(--gray-50); }
        .nf-otree-ch > summary { display: grid; grid-template-columns: 3.25rem minmax(0, 1fr) auto; align-items: center; gap: .75rem; padding: .375rem .5rem; }
        .nf-otree-num { font-variant-numeric: tabular-nums; color: var(--gray-500); white-space: nowrap; }
        .nf-otree-ch-written .nf-otree-num { color: var(--success-600); }
        .nf-otree-ch-next .nf-otree-num { color: var(--primary-600); font-weight: 600; }
        .nf-otree-ch-main { display: flex; flex-wrap: wrap; align-items: center; gap: .25rem .5rem; min-width: 0; }
        .nf-otree-ch-title { font-weight: 600; color: var(--gray-950); }
        .nf-otree-ch-obj { flex-basis: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: var(--gray-500); font-size: .8125rem; }
        .nf-otree-ch[open] .nf-otree-ch-obj { display: none; }
        .nf-otree-actions { display: flex; gap: .75rem; white-space: nowrap; }
        .nf-otree-actions button { color: var(--primary-600); font-size: .8125rem; font-weight: 500; }
        .nf-otree-actions button:hover { text-decoration: underline; }
        .nf-otree-detail { display: grid; gap: .375rem; padding: .25rem .5rem .75rem 4.25rem; }
        .nf-otree-field { display: grid; grid-template-columns: 4.5rem 1fr; gap: .5rem; }
        .nf-otree-field dt { color: var(--gray-500); }
        .nf-otree-field dd { margin: 0; color: var(--gray-800); }
        .nf-otree-pending { padding: .25rem .5rem .25rem 1rem; color: var(--gray-400); font-size: .8125rem; }
        .nf-otree-filters { display: flex; flex-wrap: wrap; gap: .75rem; align-items: center; }
        .nf-otree-filters label { display: flex; align-items: center; gap: .375rem; color: var(--gray-500); font-size: .8125rem; }
        .nf-otree-filters select { border: 1px solid var(--gray-200); border-radius: .5rem; background: var(--white); color: var(--gray-950); padding: .25rem .5rem; font-size: .8125rem; }
        @media (max-width: 640px) {
            .nf-otree-ch > summary { grid-template-columns: 2.75rem minmax(0, 1fr); }
            .nf-otree-actions { grid-column: 2; }
            .nf-otree-detail { padding-left: .5rem; }
            .nf-otree-field { grid-template-columns: 1fr; gap: 0; }
        }
        .dark .nf-otree { color: var(--gray-300); }
        .dark .nf-otree-vol { border-color: var(--gray-700); }
        .dark .nf-otree-vol[open] { border-color: var(--primary-700); }
        .dark .nf-otree-vol > summary, .dark .nf-otree-ch:hover, .dark .nf-otree-ch[open] { background: color-mix(in oklab, var(--gray-800) 60%, transparent); }
        .dark .nf-otree-vol-title, .dark .nf-otree-ch-title, .dark .nf-otree-arc-title { color: var(--gray-50); }
        .dark .nf-otree-field dd { color: var(--gray-200); }
        .dark .nf-otree-arc { border-left-color: var(--gray-700); }
        .dark .nf-otree-badge { background: var(--gray-800); color: var(--gray-300); }
        .dark .nf-otree-badge-done { background: color-mix(in oklab, var(--success-500) 20%, transparent); color: var(--success-300); }
        .dark .nf-otree-badge-now { background: color-mix(in oklab, var(--primary-500) 20%, transparent); color: var(--primary-300); }
        .dark .nf-otree-badge-large { background: color-mix(in oklab, var(--danger-500) 20%, transparent); color: var(--danger-300); }
        .dark .nf-otree-badge-medium { background: color-mix(in oklab, var(--warning-500) 20%, transparent); color: var(--warning-300); }
        .dark .nf-otree-badge-thread { background: color-mix(in oklab, var(--info-500) 20%, transparent); color: var(--info-300); }
        .dark .nf-otree-filters select { border-color: var(--gray-700); background: var(--gray-900); color: var(--gray-100); }
    </style>

    @php
        $volumeFilter = $volumeFilter ?? '';
        $unitFilter = $unitFilter ?? '';
        $volumeOptions = $volumeOptions ?? [];
        $unitOptions = $unitOptions ?? [];
        $progress = fn (array $node): string => $node['outlined'] === 0 ? '章纲未生成' : '章纲 '.$node['outlined'].'/'.$node['size'];
    @endphp

    @if ($volumeOptions !== [] || $unitOptions !== [])
        <div class="nf-otree-filters">
            @if ($volumeOptions !== [])
                <label>卷
                    <select wire:model.live="volumeFilter">
                        <option value="">全部</option>
                        @foreach ($volumeOptions as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            @if ($unitOptions !== [])
                <label>单元
                    <select wire:model.live="unitFilter">
                        <option value="">当前和下一个</option>
                        @foreach ($unitOptions as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
        </div>
    @endif

    @foreach ($tree as $volume)
        <details class="nf-otree-vol" @if ($volume['open']) open @endif wire:key="vol-{{ $volume['start'] }}-{{ $volumeFilter }}-{{ $unitFilter }}" wire:ignore.self>
            <summary>
                <span class="nf-otree-caret"></span>
                <span class="nf-otree-vol-title">{{ $volume['title'] }}</span>
                <span class="nf-otree-badge">第{{ $volume['start'] }}–{{ $volume['end'] }}章</span>
                <span class="nf-otree-meta">
                    @if ($volume['writing'] ?? false)
                        <span class="nf-otree-badge nf-otree-badge-now">正在写</span>
                    @endif
                    <span class="nf-otree-badge">{{ $progress($volume) }}</span>
                    @if ($volume['written'] > 0)
                        <span class="nf-otree-badge nf-otree-badge-done">已写 {{ $volume['written'] }} 章</span>
                    @endif
                </span>
                @if (filled($volume['goal']))
                    <span class="nf-otree-goal">{{ $volume['goal'] }}</span>
                @endif
            </summary>
            <div class="nf-otree-vol-body">
                @forelse ($volume['arcs'] as $arc)
                    <details class="nf-otree-arc" @if ($arc['open']) open @endif wire:key="arc-{{ $arc['start'] }}-{{ $volumeFilter }}-{{ $unitFilter }}" wire:ignore.self>
                        <summary>
                            <span class="nf-otree-caret"></span>
                            <span class="nf-otree-arc-title">{{ $arc['title'] }}</span>
                            <span class="nf-otree-badge">第{{ $arc['start'] }}–{{ $arc['end'] }}章</span>
                            <span class="nf-otree-meta">
                                <span class="nf-otree-badge">{{ $progress($arc) }}</span>
                                @if ($arc['written'] > 0)
                                    <span class="nf-otree-badge nf-otree-badge-done">已写 {{ $arc['written'] }} 章</span>
                                @endif
                            </span>
                            <span class="nf-otree-goal">{{ filled($arc['summary'] ?? null) ? $arc['summary'] : $arc['goal'] }}</span>
                        </summary>
                        @if ($arc['show_chapters'])
                            @include('filament.resources.novels.partials.outline-tree-chapters', ['chapters' => $arc['chapters'], 'pending' => $arc['outlined'] === 0 ? '第'.$arc['start'].'–'.$arc['end'].'章的章纲还没生成，写到这里前会按卷生成。' : null])
                        @endif
                    </details>
                @empty
                    @if ($volume['show_chapters'])
                        @include('filament.resources.novels.partials.outline-tree-chapters', ['chapters' => $volume['chapters'], 'pending' => $volume['outlined'] === 0 ? '章纲还没生成。' : null])
                    @endif
                @endforelse
            </div>
        </details>
    @endforeach
    <x-filament-actions::modals />
</div>
