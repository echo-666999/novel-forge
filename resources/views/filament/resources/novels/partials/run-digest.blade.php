{{--
    运行与恢复里收起的摘要：阶段排成一行，运行和暂停各占一行。
    参数：$stages, $runs, $controls，由 ViewNovelRun::recordDigest() 提供。
    后台主题不重新编译，样式写在组件内。
--}}
<div class="nf-run-digest">
    <style>
        .nf-run-digest { display: grid; gap: .5rem; font-size: .8125rem; line-height: 1.45; color: var(--gray-700); }
        .nf-run-chips { display: flex; flex-wrap: wrap; gap: .375rem; }
        .nf-run-chip {
            display: inline-flex; align-items: baseline; gap: .35rem;
            padding: .125rem .5rem; border: 1px solid var(--gray-200); border-radius: 999px;
            background: var(--gray-50); color: var(--gray-600);
        }
        .nf-run-chip--ok {
            border-color: color-mix(in srgb, var(--success-600) 35%, transparent);
            background: color-mix(in srgb, var(--success-600) 12%, transparent);
        }
        .nf-run-chip--bad {
            border-color: color-mix(in srgb, var(--danger-600) 40%, transparent);
            background: color-mix(in srgb, var(--danger-600) 10%, transparent);
        }
        .nf-run-chip--run {
            border-color: color-mix(in srgb, var(--primary-600) 35%, transparent);
            background: color-mix(in srgb, var(--primary-600) 10%, transparent);
        }
        .nf-run-name { font-weight: 600; color: var(--gray-950); }
        .nf-run-count { color: var(--gray-400); font-variant-numeric: tabular-nums; }
        .nf-run-error { margin: 0; color: var(--danger-600); }
        .nf-run-lines { list-style: none; margin: 0; padding: 0; display: grid; gap: .2rem; }
        .nf-run-lines li { display: flex; flex-wrap: wrap; gap: .15rem .5rem; align-items: baseline; }
        .nf-run-muted { color: var(--gray-500); }
        .dark .nf-run-digest { color: var(--gray-300); }
        .dark .nf-run-chip { border-color: var(--gray-700); background: var(--gray-800); color: var(--gray-300); }
        .dark .nf-run-name { color: var(--gray-100); }
        .dark .nf-run-muted, .dark .nf-run-count { color: var(--gray-400); }
    </style>
    <div class="nf-run-chips">
        @foreach ($stages as $stage)
            <span class="nf-run-chip nf-run-chip--{{ $stage['tone'] }}">
                <span class="nf-run-name">{{ $stage['name'] }}</span>
                <span>{{ $stage['status'] }}</span>
                @if ($stage['attempts'] > 0)
                    <span class="nf-run-count">{{ $stage['attempts'] }}</span>
                @endif
            </span>
        @endforeach
    </div>
    @foreach ($stages as $stage)
        @if (filled($stage['error']))
            <p class="nf-run-error">{{ $stage['name'] }}：{{ $stage['error'] }}</p>
        @endif
    @endforeach
    @if ($runs !== [])
        <ul class="nf-run-lines">
            @foreach ($runs as $run)
                <li>
                    <span class="nf-run-name">{{ $run['kind'] }} #{{ $run['id'] }}</span>
                    <span>{{ $run['status'] }}</span>
                    @if (filled($run['requests']))
                        <span class="nf-run-muted">请求 {{ $run['requests'] }}</span>
                    @endif
                    @if (filled($run['reason']))
                        <span class="nf-run-muted">{{ $run['reason'] }}</span>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
    @if ($controls !== [])
        <ul class="nf-run-lines">
            @foreach ($controls as $control)
                <li>
                    <span class="nf-run-name">{{ $control['action'] }}</span>
                    @if (filled($control['reason']))
                        <span>{{ $control['reason'] }}</span>
                    @endif
                    @if (filled($control['at']))
                        <span class="nf-run-muted">{{ $control['at'] }}</span>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</div>
