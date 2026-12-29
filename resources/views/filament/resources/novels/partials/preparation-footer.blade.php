{{-- 筹备页底部操作。参数：$back、$actions --}}
<div class="nf-prep nf-prep-footer" @if ($back === null && $actions === []) hidden @endif>
    @if ($back !== null)
        <x-filament::button color="gray" type="button" wire:click="{{ $back['click'] }}">{{ $back['label'] }}</x-filament::button>
    @endif
    <div class="nf-prep-group">
        @foreach ($actions as $item)
            <x-filament::button :color="$item['primary'] ? 'primary' : 'gray'" type="button" wire:click="{{ $item['click'] }}" wire:key="prep-act-{{ md5($item['click']) }}">{{ $item['label'] }}</x-filament::button>
        @endforeach
    </div>
</div>
