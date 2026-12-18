{{-- 后台阅读排版：一种黑体、三档字号（正文 15px、说明 14px、徽章 12px），行距和区块留白比 Filament 默认更松。 --}}
<style>
    :root {
        --font-family: "PingFang SC", "Hiragino Sans GB", "Microsoft YaHei", "Noto Sans SC", ui-sans-serif, system-ui, sans-serif;
        --serif-font-family: "Songti SC", "STSong", "Noto Serif SC", "Source Han Serif SC", "SimSun", ui-serif, Georgia, serif;
    }

    .fi-body {
        letter-spacing: 0.012em;
        line-height: 1.65;
    }

    /* Filament 的 text-sm 是 14px，和各页 13px、15px 混在一起。后台正文统一到 15px。 */
    .fi-body .text-sm {
        font-size: 0.9375rem;
        line-height: 1.65;
    }

    .fi-body :where(code, pre, kbd, samp, .font-mono) {
        letter-spacing: 0;
    }

    .fi-header-heading {
        letter-spacing: 0.02em;
        line-height: 1.35;
    }

    .fi-header-subheading {
        line-height: 1.65;
        letter-spacing: 0.012em;
    }

    .fi-sidebar-item-btn {
        padding-block: 0.55rem;
    }

    .fi-sidebar-item-label,
    .fi-sidebar-group-label {
        line-height: 1.55;
        letter-spacing: 0.015em;
    }

    /* 书页左侧导航默认 18rem。收窄后同一内容上限里右侧区域变宽，仍能放下「世界与社会秩序」。 */
    .fi-page-sub-navigation-sidebar-ctn {
        width: 13rem;
        flex: 0 0 13rem;
    }

    /* 应用侧栏和书页导航之间的竖线。窄屏改成下拉菜单，不画这根线。 */
    @media (min-width: 48rem) {
        .fi-main:has(.fi-page-has-sub-navigation-start) {
            border-inline-start: 1px solid #c5ced9;
        }

        .dark .fi-main:has(.fi-page-has-sub-navigation-start) {
            border-inline-start-color: #3b4252;
        }
    }

    .fi-section.fi-compact:not(.fi-aside) > .fi-section-header {
        padding: 0.9rem 1.5rem;
    }

    .fi-section.fi-compact:not(.fi-divided) > .fi-section-content-ctn > .fi-section-content,
    .fi-section.fi-compact.fi-divided > .fi-section-content-ctn > .fi-section-content > * {
        padding: 1.25rem 1.5rem;
    }

    .fi-body :where(.fi-section-header-heading) {
        font-size: 1rem;
        line-height: 1.5;
        letter-spacing: 0.02em;
    }

    .fi-body :where(.fi-section-header-description, .fi-in-entry-label, .fi-fo-field-wrp-label, .fi-ta-header-cell, .fi-ta-text) {
        font-size: 0.9375rem;
        line-height: 1.65;
    }

    .fi-body :where(.fi-input, .fi-select-input, .fi-fo-textarea, .fi-fo-textarea textarea) {
        font-size: 0.9375rem;
        line-height: 1.65;
        letter-spacing: 0.012em;
    }

    .fi-body :where(.fi-in-text) {
        font-size: 0.9375rem;
        line-height: 1.8;
    }

    .fi-body :where(.nf-otree, .nf-vol, .nf-setting, .nf-scene, .nf-outline, .nf-prompt, .nf-fields, .nf-diff, .nf-hl, .nf-launch) {
        font-size: 0.9375rem;
        line-height: 1.8;
        letter-spacing: 0.015em;
    }

    .fi-body .nf-otree,
    .fi-body .nf-vol,
    .fi-body .nf-outline {
        gap: 1rem;
    }

    .fi-body .nf-setting {
        gap: 1.75rem;
    }

    .fi-body .nf-otree-chapters,
    .fi-body .nf-hl-list {
        gap: 0.5rem;
    }

    .fi-body .nf-otree-ch > summary,
    .fi-body .nf-otree-arc > summary {
        padding-block: 0.5rem;
    }

    .fi-body .nf-vol-fields,
    .fi-body .nf-vol-arcs {
        gap: 0.75rem;
    }

    .fi-body :where(
        .nf-otree-goal,
        .nf-otree-ch-obj,
        .nf-otree-actions button,
        .nf-otree-pending,
        .nf-otree-filters label,
        .nf-otree-filters select,
        .nf-vol-note,
        .nf-vol-issues,
        .nf-vol-arc-detail,
        .nf-setting-meta,
        .nf-setting-impact,
        .nf-setting-card-title span,
        .nf-setting-tag,
        .nf-scene-verify,
        .nf-outline-source,
        .nf-prompt-note,
        .nf-prompt-meta,
        .nf-fields-tag,
        .nf-body-summary,
        .nf-body-change-head,
        .nf-body-same summary,
        .nf-hl-legend,
        .nf-hl-list,
        .nf-hl-card,
        .nf-hl-head,
        .nf-hl-notice
    ) {
        font-size: 0.875rem;
        line-height: 1.7;
    }

    .fi-body :where(.nf-setting h3, .nf-scene h3, .nf-outline h3, .nf-fields h3, .nf-diff h3, .nf-prompt h4, .nf-vol-arcs-title) {
        font-size: 0.875rem;
        line-height: 1.5;
        letter-spacing: 0.04em;
        margin-bottom: 0.75rem;
    }

    .fi-body :where(.nf-otree-vol-title, .nf-setting-card-title strong, .nf-setting-conflict, .nf-outline-goal-text) {
        font-size: 1rem;
        line-height: 1.6;
        letter-spacing: 0.02em;
    }

    .fi-body .nf-body {
        font-size: 1rem;
        line-height: 2;
    }

    .fi-body .nf-prompt pre,
    .fi-body .nf-tpl-pre {
        font-size: 0.875rem;
        line-height: 1.75;
        letter-spacing: 0;
    }

    .fi-body .nf-hl-backdrop,
    .fi-body .nf-hl-input {
        font-size: 1rem;
        line-height: 1.9;
        letter-spacing: 0.012em;
    }

    .fi-body :where(
        .nf-otree-badge,
        .nf-vol-badge,
        .nf-setting-badge,
        .nf-scene-badge,
        .nf-outline-badge,
        .nf-prompt-badge,
        .nf-hl-tag,
        .nf-body-badge,
        .nf-diff-badge
    ) {
        font-size: 0.75rem;
        line-height: 1.45;
        padding: 0.125rem 0.5rem;
        letter-spacing: 0.02em;
    }
</style>
