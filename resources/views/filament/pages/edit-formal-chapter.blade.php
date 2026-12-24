<x-filament-panels::page>
    {{-- 正式稿编辑沿用人工编辑页的标题、正文和本地检查，保存后直接覆盖已提交章节。 --}}
    <x-filament::section compact>
        <p style="margin: 0; font-size: .875rem; line-height: 1.7; color: var(--gray-500);">标题和正文都保留在本页修改。保存后直接替换这一章已经正式提交的内容，不另存一版，也不会重新生成。</p>
        <p role="status" aria-live="polite" style="margin-top: .5rem;">{{ $message }}</p>
        @foreach ($errors->all() as $error)<p role="alert">{{ $error }}</p>@endforeach
    </x-filament::section>
    @if ($versionId !== null)
        @php($local = $this->localChecks())
        @if ($local !== null)
            {{-- 本地检查不调用模型；点击条目在编辑框中定位。 --}}
            <x-filament::section heading="本地检查（不花钱，随输入刷新）" compact>
                <div style="display: grid; gap: .375rem; font-size: .875rem;">
                    <p>
                        字数 <strong>{{ $local['count'] }}</strong>
                        @if ($local['min'] !== null)
                            / 要求 {{ $local['min'] }}–{{ $local['max'] }}
                            @if ($local['length_ok'])
                                <span style="color: var(--success-600);">· 符合</span>
                            @else
                                <span style="color: var(--danger-600);">· {{ $local['count'] < $local['min'] ? '还差 '.($local['min'] - $local['count']).' 字' : '超出 '.($local['count'] - $local['max']).' 字' }}</span>
                            @endif
                        @endif
                    </p>
                    @forelse ($local['problems'] as $problem)
                        <button type="button" style="text-align: left; color: var(--danger-600);" x-data x-on:click="$dispatch('nf-locate', { quote: @js($problem['quote']) })">
                            · {{ $problem['label'] }} —— “{{ \Illuminate\Support\Str::limit($problem['quote'], 40) }}”
                        </button>
                    @empty
                        <p style="color: var(--gray-500);">未发现写作说明、叙述转述对白或照搬细纲。</p>
                    @endforelse
                </div>
            </x-filament::section>
        @endif
        <form wire:submit="save" style="display: grid; gap: 1.5rem;">
            {{ $this->form }}
            <div><x-filament::button type="submit" wire:loading.attr="disabled">保存并替换</x-filament::button></div>
        </form>
    @endif
</x-filament-panels::page>
