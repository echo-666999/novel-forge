{{-- 筹备页的生成进度。参数：$progress、$action、$workbench，可选 $feedback、$cancellable --}}
<section @class(['nf-prep nf-prep-card nf-prep-stack', 'nf-prep-stopped' => $progress['state'] === 'stopped']) aria-live="polite" @if ($progress['state'] === 'running') wire:poll.5s="refreshProgress" @endif>
    <div class="nf-prep-group">
        @if ($progress['state'] === 'running')
            <x-filament::loading-indicator style="width:1.25rem;height:1.25rem;color:var(--primary-500)" />
        @endif
        <h2 class="nf-prep-title">{{ $progress['headline'] }}</h2>
        @if ($progress['started_at'] !== null)
            <span class="nf-prep-muted" wire:key="prep-timer-{{ $progress['started_at'] }}" wire:ignore
                x-data="{ s: {{ max(0, now()->getTimestamp() - $progress['started_at']) }}, t: null }"
                x-init="t = setInterval(() => { if (! $el.isConnected) { clearInterval(t); return } s++ }, 1000)">已等待 <span x-text="s < 60 ? s + ' 秒' : Math.floor(s / 60) + ' 分 ' + (s % 60) + ' 秒'"></span></span>
        @endif
    </div>
    @if ($progress['total'] !== null)
        <div>
            <div class="nf-prep-bar" role="progressbar" aria-valuemin="0" aria-valuemax="{{ $progress['total'] }}" aria-valuenow="{{ $progress['done'] }}"><span style="width: {{ min(100, round($progress['done'] * 100 / max(1, $progress['total']))) }}%"></span></div>
            <p class="nf-prep-muted" style="margin-top:.4rem">开头章纲已生成 {{ $progress['done'] }} / {{ $progress['total'] }} 章</p>
        </div>
    @endif
    @if (isset($feedback))
        <p class="nf-prep-text"><span class="nf-prep-muted">修改意见：</span>{{ $feedback }}</p>
    @endif
    <p>{{ $progress['detail'] }}</p>
    @if ($cancellable ?? false)
        <div class="nf-prep-group">
            <x-filament::button color="gray" type="button" wire:click="cancelRevision">取消这次修改</x-filament::button>
        </div>
    @endif
    @if ($progress['state'] === 'stopped')
        <div class="nf-prep-group">
            <x-filament::button type="button" wire:click="mountAction('resume')">{{ $action }}</x-filament::button>
            @if ($workbench !== null)
                <x-filament::button color="gray" tag="a" :href="$workbench">打开工作台</x-filament::button>
            @endif
        </div>
    @endif
</section>
