{{-- 审定设定的分段、题材文风和 AI 修改入口。参数：$parts、$current、$profile、$editable、$revision --}}
<div class="nf-prep nf-prep-stack">
    <div class="nf-prep-row">
        <p>{{ $profile }}</p>
        @if ($editable)
            <x-filament::button size="sm" color="gray" type="button" wire:click="mountAction('retargetProfile')">调整题材与文风</x-filament::button>
        @endif
    </div>
    <section @class(['nf-prep-card nf-prep-ai', 'nf-prep-stopped' => $revision['notice']['failed'] ?? false]) aria-label="AI 修改设定">
        <div class="nf-prep-row">
            <div style="flex:1 1 18rem">
                @if ($revision['notice'] !== null)
                    <h2 class="nf-prep-title" style="font-size:.9rem">{{ $revision['notice']['title'] }}</h2>
                    <p class="nf-prep-text">{{ $revision['notice']['detail'] }}</p>
                @else
                    <p>写下修改意见，让 AI 生成修改稿，看过对照再决定是否采纳。</p>
                @endif
            </div>
            <div class="nf-prep-group">
                @if ($revision['undoable'])
                    <x-filament::button size="sm" color="gray" type="button" wire:click="mountAction('undoRevision')">撤销上次采纳</x-filament::button>
                @endif
                <x-filament::button size="sm" color="gray" icon="heroicon-m-sparkles" type="button" wire:click="mountAction('reviseSetting')">让 AI 修改</x-filament::button>
            </div>
        </div>
        @if ($revision['history'] !== [])
            <details class="nf-prep-more" style="margin-top:.5rem" wire:ignore.self>
                <summary>修改记录（{{ count($revision['history']) }}）</summary>
                @foreach ($revision['history'] as $item)
                    <div class="nf-prep-point">
                        <p class="nf-prep-muted">{{ $item['label'] }}</p>
                        <p class="nf-prep-text">{{ $item['feedback'] }}</p>
                        @if (filled($item['detail']))<p class="nf-prep-muted nf-prep-text">{{ $item['detail'] }}</p>@endif
                    </div>
                @endforeach
            </details>
        @endif
    </section>
    <div class="nf-prep-tabs" role="group" aria-label="设定分段">
        @foreach ($parts as $key => $label)
            <button type="button" @class(['nf-prep-tab', 'nf-prep-tab-current' => $key === $current]) @if ($key === $current) aria-current="true" @endif wire:click="goToPart('{{ $key }}')">{{ $loop->iteration }}. {{ $label }}</button>
        @endforeach
    </div>
    <p class="nf-prep-muted">切换分段或步骤时会自动保存。直接离开这一页前，请先点底部「保存」。</p>
</div>
