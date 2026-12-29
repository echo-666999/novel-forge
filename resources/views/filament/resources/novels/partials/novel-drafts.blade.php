{{-- 书架上的建书草稿列表。参数：$drafts --}}
<div class="nf-drafts">
    <style>
        .nf-drafts-row { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 0.75rem; padding: 0.8rem 0; border-top: 1px solid color-mix(in srgb, var(--gray-400) 40%, transparent); }
        .nf-drafts-row:first-of-type { border-top: 0; padding-top: 0; }
        .nf-drafts-title { font-weight: 600; overflow-wrap: anywhere; }
        .nf-drafts-meta { color: var(--gray-500); font-size: 0.875rem; margin-top: 0.15rem; }
        .nf-drafts-actions { display: flex; gap: 0.5rem; }
    </style>
    @foreach ($drafts as $draft)
        <div class="nf-drafts-row" wire:key="novel-draft-{{ $draft->id }}" x-data="{ confirming: false }">
            <div>
                <p class="nf-drafts-title">{{ $draft->displayTitle() }}</p>
                <p class="nf-drafts-meta">停在「{{ \App\Filament\Resources\Novels\Schemas\GuidedNovelForm::STEPS[$draft->step] ?? '故事想法' }}」 · {{ $draft->updated_at?->format('Y-m-d H:i') }}</p>
            </div>
            <div class="nf-drafts-actions" x-show="! confirming">
                <x-filament::button size="sm" color="gray" type="button" x-on:click="confirming = true">删除</x-filament::button>
                <x-filament::button size="sm" tag="a" :href="\App\Filament\Resources\Novels\NovelResource::getUrl('guide', ['draft' => $draft->id])">继续填写</x-filament::button>
            </div>
            <div class="nf-drafts-actions" x-show="confirming" x-cloak>
                <x-filament::button size="sm" color="gray" type="button" x-on:click="confirming = false">取消</x-filament::button>
                <x-filament::button size="sm" color="danger" type="button" wire:click="deleteDraft({{ $draft->id }})">确认删除</x-filament::button>
            </div>
        </div>
    @endforeach
</div>
