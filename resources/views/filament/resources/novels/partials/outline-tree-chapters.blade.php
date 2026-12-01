{{--
    章纲树的章节层：每章一行，点开看目标全文、兑现描述与短切；按钮调用页面表格的“查看推进点”“修订章纲”动作。
    参数：$chapters（ViewOutlinePlan::chapterNode() 列表）、$pending（没有章纲时的提示，可为 null）。样式在 outline-tree 中定义。
--}}
<div class="nf-otree-chapters">
    @if ($pending !== null)
        <div class="nf-otree-pending">{{ $pending }}</div>
    @endif
    @foreach ($chapters as $chapter)
        <details @class(['nf-otree-ch', 'nf-otree-ch-written' => $chapter['written'], 'nf-otree-ch-next' => $chapter['next']]) wire:key="ch-{{ $chapter['id'] }}" wire:ignore.self>
            <summary>
                <span class="nf-otree-num">第{{ $chapter['number'] }}章</span>
                <span class="nf-otree-ch-main">
                    <span class="nf-otree-ch-title">{{ $chapter['title'] }}</span>
                    @if ($chapter['written'])
                        <span class="nf-otree-badge nf-otree-badge-done">已写</span>
                    @elseif ($chapter['next'])
                        <span class="nf-otree-badge nf-otree-badge-now">下一章</span>
                    @endif
                    @if ($chapter['payoff_label'] !== null)
                        <span @class(['nf-otree-badge', 'nf-otree-badge-large' => $chapter['payoff_size'] === 'large', 'nf-otree-badge-medium' => $chapter['payoff_size'] === 'medium'])>{{ $chapter['payoff_label'] }}</span>
                    @endif
                    @if ($chapter['hook'] !== null)
                        <span class="nf-otree-badge">钩子·{{ $chapter['hook'] }}</span>
                    @endif
                    @foreach ($chapter['threads'] as $thread)
                        <span class="nf-otree-badge nf-otree-badge-thread">{{ $thread }}</span>
                    @endforeach
                    @if ($chapter['revised'])
                        <span class="nf-otree-badge nf-otree-badge-medium">已修订</span>
                    @endif
                    <span class="nf-otree-ch-obj">{{ $chapter['objective'] }}</span>
                </span>
                <span class="nf-otree-actions">
                    <button type="button" onclick="event.preventDefault()" wire:click="mountTableAction('readChapter', '{{ $chapter['id'] }}')">推进点（{{ $chapter['points'] }}）</button>
                    @if ($chapter['revisable'])
                        <button type="button" onclick="event.preventDefault()" wire:click="mountTableAction('reviseOutline', '{{ $chapter['id'] }}')">修订</button>
                    @endif
                </span>
            </summary>
            <dl class="nf-otree-detail">
                <div class="nf-otree-field"><dt>本章目标</dt><dd>{{ $chapter['objective'] }}</dd></div>
                @if ($chapter['payoff_text'] !== null)
                    <div class="nf-otree-field"><dt>兑现点</dt><dd>{{ $chapter['payoff_label'] }}：{{ $chapter['payoff_text'] }}</dd></div>
                @endif
                @if ($chapter['pov'] !== null)
                    <div class="nf-otree-field"><dt>视角</dt><dd>{{ $chapter['pov'] }}</dd></div>
                @endif
                @foreach ($chapter['cutaways'] as $cutaway)
                    <div class="nf-otree-field"><dt>短切</dt><dd>{{ $cutaway }}</dd></div>
                @endforeach
            </dl>
        </details>
    @endforeach
</div>
