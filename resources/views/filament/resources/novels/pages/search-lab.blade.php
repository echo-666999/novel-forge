<x-filament-panels::page>
    {{-- 作者检索显式提交，正文与来源均使用转义输出，不把检索片段标为角色知识。 --}}
    <x-filament::section heading="检索正式正文" description="只查本书里、所选章号及其之前已经正式提交的正文。作者视角结果不能直接用作角色可知事实。">
        @php($chapters = $this->chapterOptions())
        <div class="nf-search">
            {{-- 后台主题不重新编译，检索表单的排列写在页面内。 --}}
            <style>
                .nf-search { display: grid; gap: 1rem; }
                .nf-search-fields { display: grid; gap: 1rem; grid-template-columns: minmax(0, 1fr); }
                .nf-search-label { display: grid; gap: .375rem; min-width: 0; font-size: .9375rem; font-weight: 600; color: var(--gray-950); }
                .nf-search-hint { display: block; margin-top: .125rem; font-size: .875rem; font-weight: 400; line-height: 1.5; color: var(--gray-500); }
                .nf-search-option { display: flex; align-items: flex-start; gap: .625rem; }
                .nf-search-option .fi-checkbox-input { margin-top: .2rem; flex: none; }
                .nf-search-option-title { display: block; font-size: .9375rem; font-weight: 600; color: var(--gray-950); }
                .nf-search-actions { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem; }
                .nf-search-error { margin: .25rem 0 0; font-size: .875rem; color: var(--danger-600); }
                .nf-search-status { font-size: .875rem; color: var(--gray-500); }
                @media (min-width: 48rem) {
                    .nf-search-fields { grid-template-columns: minmax(0, 1fr) 16rem; align-items: start; }
                }
                .dark .nf-search-label, .dark .nf-search-option-title { color: var(--gray-100); }
                .dark .nf-search-hint, .dark .nf-search-status { color: var(--gray-400); }
            </style>
            <form wire:submit="search" class="nf-search">
                <div class="nf-search-fields">
                    <label class="nf-search-label" for="nf-search-query">关键词或情节描述
                        <x-filament::input.wrapper>
                            <x-filament::input id="nf-search-query" wire:model.blur="query" required maxlength="200" placeholder="人名、物件，或一句话描述情节" aria-label="关键词或情节描述" />
                        </x-filament::input.wrapper>
                        @error('query') <span class="nf-search-error" role="alert">{{ $message }}</span> @enderror
                    </label>
                    <label class="nf-search-label" for="nf-search-through">截至正式章号
                        {{-- 明确选择范围，不使用可能保留默认全书值的数字输入框。 --}}
                        <x-filament::input.wrapper>
                            <x-filament::input.select id="nf-search-through" wire:model.live="throughChapter" required aria-label="截至正式章号">
                                <option value="">请选择截至章节</option>
                                @foreach ($chapters as $number => $label)
                                    <option value="{{ $number }}">{{ $label }}</option>
                                @endforeach
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                        <span class="nf-search-hint">{{ $chapters === [] ? '还没有已正式提交的章节。' : '包含这一章，以及它之前已正式提交的章节。' }}</span>
                        @error('throughChapter') <span class="nf-search-error" role="alert">{{ $message }}</span> @enderror
                    </label>
                </div>
                <label class="nf-search-option">
                    <x-filament::input.checkbox wire:model.live="semantic" aria-label="按语义查找相近情节" />
                    <span>
                        <span class="nf-search-option-title">按语义查找相近情节</span>
                        <span class="nf-search-hint">调用 OpenAI 嵌入接口，可能产生费用。相同查询会复用已有缓存。不勾选时只按关键词匹配。</span>
                    </span>
                </label>
                <div class="nf-search-actions">
                    <x-filament::button type="submit" wire:loading.attr="disabled" wire:target="search">检索</x-filament::button>
                    <span class="nf-search-status" wire:loading wire:target="search" role="status">正在检索，请稍候…</span>
                </div>
            </form>
        </div>
    </x-filament::section>
    @if ($searchError) <p role="alert">{{ $searchError }}</p> @endif
    @if ($result !== null)
        <x-filament::section heading="本次已执行的检索结果">
            @if ($result['warning']) <p role="status">{{ $result['warning'] }}</p> @endif
            <p>实体精确 {{ $result['channel_counts']['exact'] }} · 中文全文 {{ $result['channel_counts']['fulltext'] }} · 模糊 {{ $result['channel_counts']['fuzzy'] }} · 向量 {{ $result['channel_counts']['vector'] ?? '未执行' }}</p>
            <p>本书 #{{ $result['novel_id'] }} · 截至第 {{ $result['through_chapter'] }} 章 · {{ count($result['results']) }} 个来源版本</p>
        </x-filament::section>
        @forelse ($result['results'] as $hit)
            <x-filament::section :heading="'第'.$hit['chapter'].'章 · 正式正文记录 #'.$hit['version_id']">
                <p>命中通路：{{ implode('、', array_map(fn ($name) => ['exact'=>'实体精确','fulltext'=>'中文全文','fuzzy'=>'模糊','vector'=>'向量'][$name], array_keys($hit['channels']))) }} · 融合分数 {{ number_format($hit['score'], 5) }}</p>
                <p class="whitespace-pre-wrap">{{ $hit['quote'] }}</p>
                <p class="break-all">来源摘要 {{ $hit['body_hash'] }} · 原文码点起始 {{ $hit['start_offset'] }}</p>
                <x-filament::link :href="\App\Filament\Resources\Novels\NovelResource::getUrl('state', ['record'=>$result['novel_id'], 'chapter'=>$hit['chapter']])">查看本章正式正文及状态</x-filament::link>
            </x-filament::section>
        @empty
            <p role="status">未找到匹配的正式正文。请确认关键词、章节上限及索引是否已构建。</p>
        @endforelse
    @endif
</x-filament-panels::page>
