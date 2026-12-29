{{-- 审定设定的分段和题材文风。参数：$parts、$current、$profile、$editable --}}
<div class="nf-prep nf-prep-stack">
    <div class="nf-prep-row">
        <p>{{ $profile }}</p>
        @if ($editable)
            <x-filament::button size="sm" color="gray" type="button" wire:click="mountAction('retargetProfile')">调整题材与文风</x-filament::button>
        @endif
    </div>
    <div class="nf-prep-tabs" role="group" aria-label="设定分段">
        @foreach ($parts as $key => $label)
            <button type="button" @class(['nf-prep-tab', 'nf-prep-tab-current' => $key === $current]) @if ($key === $current) aria-current="true" @endif wire:click="goToPart('{{ $key }}')">{{ $loop->iteration }}. {{ $label }}</button>
        @endforeach
    </div>
    <p class="nf-prep-muted">切换分段或步骤时会自动保存。直接离开这一页前，请先点底部「保存」。</p>
</div>
