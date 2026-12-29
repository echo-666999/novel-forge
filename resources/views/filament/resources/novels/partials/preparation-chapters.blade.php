{{-- 筹备页的开头章纲。参数：$units、$through、$more --}}
<div class="nf-prep nf-prep-stack">
    <p class="nf-prep-muted">已生成第1～{{ $through }}章的章纲。可以逐章修订目标、冲突、章末钩子和推进点，修订不调用模型。{{ $more ? '后面的章纲在写作过程中再生成。' : '' }}</p>
    @foreach ($units as $unit)
        <section class="nf-prep-card">
            @if ($unit['title'] !== null)
                <header style="margin-bottom:1rem">
                    <h2 class="nf-prep-title">{{ $unit['title'] }}</h2>
                    @if (filled($unit['goal']))<p class="nf-prep-muted">{{ $unit['goal'] }}</p>@endif
                </header>
            @endif
            <div>
                @foreach ($unit['chapters'] as $chapter)
                    <article class="nf-prep-ch" wire:key="prep-ch-{{ $chapter['id'] }}">
                        <div class="nf-prep-row">
                            <h3 style="font-weight:600">第{{ $chapter['number'] }}章 · {{ $chapter['title'] }}@if ($chapter['revised'])<span class="nf-prep-badge nf-prep-badge-on">已修订</span>@endif</h3>
                            <x-filament::button size="sm" color="gray" type="button" wire:click="mountAction('reviseChapter', { id: {{ $chapter['id'] }} })" aria-label="修订第{{ $chapter['number'] }}章">修订</x-filament::button>
                        </div>
                        <dl class="nf-prep-dl">
                            <dt>目标</dt><dd>{{ $chapter['objective'] }}</dd>
                            <dt>冲突</dt><dd>{{ $chapter['conflict'] }}</dd>
                            <dt>章末钩子</dt><dd>{{ $chapter['hook'] }}@if ($chapter['hook_type'])<span class="nf-prep-badge">{{ $chapter['hook_type'] }}</span>@endif</dd>
                        </dl>
                        <details class="nf-prep-more" wire:ignore.self>
                            <summary>推进点（{{ count($chapter['points']) }}）与摘要</summary>
                            <dl class="nf-prep-dl">
                                <dt>摘要</dt><dd>{{ $chapter['summary'] }}</dd>
                                @if ($chapter['payoff'])<dt>兑现点</dt><dd>{{ $chapter['payoff'] }}</dd>@endif
                            </dl>
                            @foreach ($chapter['points'] as $point)
                                <div class="nf-prep-point">
                                    <p style="font-weight:600">{{ $point['subject'] }}<span class="nf-prep-badge">{{ $point['type'] }}</span></p>
                                    <p>{{ $point['before'] }} → {{ $point['action'] }} → <strong>{{ $point['after'] }}</strong></p>
                                    <p class="nf-prep-muted">完成条件：{{ $point['verification'] }}</p>
                                </div>
                            @endforeach
                        </details>
                    </article>
                @endforeach
            </div>
        </section>
    @endforeach
</div>
