{{-- 待处理的 AI 修改稿说明。参数：$feedback、$summary、$kept --}}
<section class="nf-prep nf-prep-card nf-prep-stack">
    <div>
        <h2 class="nf-prep-title">AI 修改稿已生成</h2>
        <p class="nf-prep-muted">看过下面的对照后，在页面底部采纳或放弃。采纳前设定保持原样。</p>
    </div>
    <dl class="nf-prep-dl" style="margin:0">
        <dt>修改意见</dt><dd>{{ $feedback }}</dd>
        @if (filled($summary))<dt>AI 说明</dt><dd>{{ $summary }}</dd>@endif
        @if ($kept !== [])<dt>保持不动</dt><dd>{{ implode('、', $kept) }}</dd>@endif
    </dl>
</section>
