<?php

namespace App\Services\Pipeline;

use App\Enums\ChapterStatus;
use App\Enums\GenerationMode;
use App\Enums\NovelStatus;
use App\Enums\Stage;
use App\Enums\StageStatus;
use App\Models\ChapterGenerationRun;
use App\Models\ChapterProgressionCheck;
use App\Models\ChapterReview;
use App\Models\ChapterSubmissionRun;
use App\Models\ChapterVersion;
use App\Models\CostLog;
use App\Models\Novel;
use App\Models\NovelOutlineChapter;
use App\Models\NovelStage;
use App\Models\ProductionRun;
use App\Models\User;
use App\Services\Ai\AiTextGenerationService;
use App\Services\Ai\ModelProfiles;
use App\Services\Ai\RequestMargin;
use App\Services\Ai\TextRequestOptions;
use App\Services\Search\ContextRetrieval;
use App\Settings\GeneralSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/** 正文唯一业务入口：首次生成、有限恢复及全文核对共用同一执行器。 */
final class ContentGenerationService
{
    /** 开启自动修订时，同一运行最多定点修订的次数。旧设置「每章最大重试次数」的默认值就是 3。 */
    public const AUTO_REVISIONS = 3;

    /** 创建前冻结参数；仅本次明确确认才允许增加小说总额度。 */
    public function start(Novel $reference, User $author, int $maxOutputTokens = 8192, ?int $requestLimit = null, string $reason = '首章有限生成与检查', ?int $executionLimit = null, ?string $modelOverride = null, int $chapterNumber = 1, bool $confirmUnknown = false): ChapterGenerationRun
    {
        $this->outsideTransaction();
        ContentSchema::text($reason);
        if ($maxOutputTokens < 1 || $maxOutputTokens > 8192) {
            throw new InvalidArgumentException('正文Token上限无效');
        }
        $run = DB::transaction(function () use ($reference, $author, $maxOutputTokens, $requestLimit, $reason, $executionLimit, $modelOverride, $chapterNumber, $confirmUnknown): ChapterGenerationRun {
            $novel = Novel::lockForUpdate()->findOrFail($reference->id);
            $plan = $novel->outlinePlans()->usable()->latest('id')->firstOrFail();
            $fine = $plan->config['enable_fine_outline'];
            if (! is_bool($fine) || $novel->generation_mode !== GenerationMode::SettingReal || $novel->status !== NovelStatus::Paused
                || ($chapterNumber === 1 && $novel->current_stage !== ($fine ? Stage::FineOutline : Stage::Content))
                || ! app(CanonicalBaselines::class)->writable($novel, $chapterNumber)
                || $novel->chapters()->where('number', '>=', $chapterNumber)->exists()) {
                throw new InvalidArgumentException('不在首次正文生成边界');
            }
            // 有未完成的生产运行时，章号必须在其授权范围内；没有在途运行时作者可逐章手动生成，连续性校验见上。
            $automation = ProductionRun::activeFor($novel->id);
            if ($automation !== null) {
                $automation->assertDelegation($novel->id, $author->id);
                $automation->chapterCommitKey($chapterNumber);
            }
            $this->assertIdle($novel, $confirmUnknown);
            $settings = app(GeneralSettings::class);
            // 按步骤选模型：主模型用于检查、提取与评审；本书单独指定的检查模型优先，其次本次指定的模型、本书模型。
            $config = $this->withGenerationPasses($this->configuration(StageModels::model($novel->generation_config, 'review', $modelOverride), $settings->temperature, $fine, $maxOutputTokens, self::revisionBudget($settings->auto_revise_on_check_failure), $author->id, $reason), $novel->generation_config);
            $base = $fine ? 3 : 2;
            $limit = $this->limit($requestLimit, $base, $config['max_retries'], self::extraCycles($config));
            $snapshot = ['novel' => $novel->planningInput(),
                'confirmation_id' => $plan->confirmation->id, 'confirmation_hash' => $plan->confirmation->content_hash,
                'confirmed_setting' => $plan->confirmation->setting, 'decisions' => $plan->confirmation->decisions,
                'outline_plan_id' => $plan->id, 'roadmap' => $plan->roadmap];
            // 章计划叠加作者对未提交章节的最新章纲修订，修订身份一并冻结供核对；无修订时与原章纲完全一致。
            $frozenOutline = app(OutlineRevisions::class)->freeze($plan->chapters()->where('chapter_number', $chapterNumber)->firstOrFail());
            $snapshot['source_chapter'] = $frozenOutline['source_chapter'];
            if ($frozenOutline['revision'] !== null) {
                $snapshot['outline_revision'] = $frozenOutline['revision'];
            }
            // 验收分支的首章实验模板仅用于首章，后续章冻结这一适用范围。
            if (isset($novel->generation_config['acceptance_branch'])) {
                $snapshot['acceptance_branch'] = $novel->generation_config['acceptance_branch'];
            }
            // 扩展输出容量与按段修复来自模型配置并冻结在新运行中；旧运行配置保持不变。
            $config = $this->withModelCapabilities($config);
            $config = $this->withStageModels($config, StageModels::explicit($novel->generation_config, 'fine'), StageModels::explicit($novel->generation_config, 'draft'));
            $config = $this->freezeExtendedOutput($config);
            if ($chapterNumber > 1) {
                $snapshot['prior_context'] = app(CanonicalChapterContext::class)->build($novel, $chapterNumber);
            }
            // 新运行单独冻结伏笔上下文，历史运行及正式上下文摘要保持原样。
            // 仅新运行冻结上下文预算；历史恢复继续沿用原快照。
            // 作者卷弧仅在新运行建立时冻结，历史恢复沿用父运行快照。
            $structure = app(StoryStructure::class)->context($novel, $chapterNumber);
            if ($structure !== null) {
                $snapshot['author_structure'] = $structure;
            }
            // 作者修订过社会秩序时，新运行单独冻结最新版本；确认设定副本不改，来源核对仍按原确认记录。
            if (($socialOrder = app(SocialOrderVersions::class)->freeze($novel)) !== null) {
                $snapshot['social_order_revision'] = $socialOrder;
            }
            // 场景规划仅在首次启动时冻结，后续恢复保持原版本。
            $scenes = app(ScenePlanning::class)->context($novel, $plan->chapters()->where('chapter_number', $chapterNumber)->firstOrFail());
            if ($scenes !== null) {
                $snapshot['author_scene_plan'] = $scenes;
            }
            // 实体扩展与初始关系仅在新运行冻结，不能改变历史调用。
            $definitions = app(EntityDefinitions::class)->context($novel->id, $chapterNumber);
            if ($definitions !== []) {
                $snapshot['author_entity_definitions'] = $definitions;
            }
            $snapshot['context_policy'] = app(ContextBuilder::class)->policy();
            $snapshot['foreshadow_context'] = app(ForeshadowLedger::class)->context($novel, $chapterNumber);
            // 待核台账只在新运行冻结：前文尚未核实与已核实的事项随各步骤共享。
            $snapshot['open_items'] = app(OpenItemLedger::class)->context($novel, $chapterNumber);
            // 上一章正式版本检查时记下的章末交接（故事时间、人物所在、留下的约定），只在新运行冻结。
            $handoff = ChapterHandoff::previous($novel, $chapterNumber);
            if ($handoff !== null) {
                $snapshot['previous_handoff'] = $handoff;
            }
            // 主角优势还剩哪些、哪些已经失手：只在冻结了这个标记且设定里有卡片的新运行记下。
            if (ProtagonistAdvantage::frozen($config) && ($advantageState = ProtagonistAdvantage::carry($novel, $chapterNumber, $plan->confirmation->setting)) !== null) {
                $snapshot['advantage_state'] = $advantageState;
            }
            // 上一章停在半截场面时，下一章第一场必须在原地演完；只在新运行冻结。
            $opening = ChapterHandoff::unfinishedOpening($novel, $chapterNumber);
            if ($opening !== null) {
                $snapshot['unfinished_opening'] = $opening;
            }
            // 作者勘误只在新运行冻结：已生效、未撤回的条目。
            $errata = app(ErrataLedger::class)->context($novel, $chapterNumber);
            if ($errata !== []) {
                $snapshot['errata'] = $errata;
            }
            // 近几章检查记下的情绪：情绪单一或长期不外放时提醒本章调色；只在新运行冻结。
            $emotionReminders = EmotionPalette::reminders($novel, $chapterNumber);
            if ($emotionReminders !== []) {
                $snapshot['emotion_reminders'] = $emotionReminders;
            }
            // 开场地点和收尾人物已经连续到上限时提醒本章换一组；只在新运行冻结。
            if (($config['scene_streak'] ?? null) === ScenePlanning::STREAK_VERSION) {
                $streak = app(ScenePlanning::class)->streakReminder($plan, $chapterNumber);
                if ($streak !== null) {
                    $snapshot['scene_streak_reminder'] = $streak;
                }
            }
            // 单元与卷摘要：更早的卷和单元用摘要回顾前情；只在新运行冻结。
            $summaries = StorySummaries::frozen($novel->generation_config) ? app(StorySummaries::class)->context($novel, $chapterNumber) : null;
            if ($summaries !== null) {
                $snapshot['story_summaries'] = $summaries;
            }
            // 章内自洽：后面几章的章纲供对照新加的硬事实，作者近章打分供阅读评分校准；只在新运行冻结。
            $upcoming = ChapterCoherence::upcoming($plan, $chapterNumber);
            if ($upcoming !== []) {
                $snapshot['upcoming_outline'] = $upcoming;
            }
            $calibration = ChapterCoherence::calibration($novel, $chapterNumber);
            if ($calibration !== []) {
                $snapshot['reading_calibration'] = $calibration;
            }
            // 近几章检查记下的人物小动作和口头禅，本章避开；只在新运行冻结。
            $gestures = ChapterHandoff::recentGestures($novel, $chapterNumber);
            if ($gestures !== []) {
                $snapshot['recent_gestures'] = $gestures;
            }
            // 跨章文风信号只在新运行冻结，来自已提交近章；历史运行不补写。
            $styleSignals = app(StyleSignals::class)->context($novel, $chapterNumber);
            if ($styleSignals !== null) {
                $snapshot['style_signals'] = $styleSignals;
            }
            // 按本章章纲与作者场景检索早前正式原文，冻结进快照；数据库不支持或没有命中时不加，生成照常进行。
            if ($chapterNumber > 1) {
                $memory = app(ContextRetrieval::class)->context($novel, $chapterNumber, $snapshot['prior_context'], ContextRetrieval::planTexts($snapshot['source_chapter'], $snapshot['author_scene_plan'] ?? null));
                if ($memory !== null) {
                    $snapshot['long_term_memory'] = $memory;
                }
            }
            $chapter = $novel->chapters()->create(['number' => $chapterNumber, 'title' => $snapshot['source_chapter']['title'], 'objective' => $snapshot['source_chapter']['objective'], 'status' => ChapterStatus::Pending]);
            $config['request_cap'] = $limit;
            $config['initial_step'] = $fine ? 'fine' : 'draft';
            $confirmed = $confirmUnknown ? $this->unacknowledgedUnknownIds($novel) : [];
            $start = ['action' => 'start', 'author_id' => $author->id, 'reason' => $reason, 'request_limit' => $limit, 'at' => now()->toIso8601String()];
            if ($confirmed !== []) {
                $start['confirm_unknown'] = true;
                $start['confirmed_unknown_log_ids'] = $confirmed;
            }
            $run = ChapterGenerationRun::create(['chapter_id' => $chapter->id, 'outline_chapter_id' => $snapshot['source_chapter']['id'],
                'snapshot' => $snapshot, 'config' => $config, 'input_hash' => PlanningJson::hash([$snapshot, $config]),
                'plan_data' => $fine ? null : $snapshot['source_chapter'], 'status' => 'pending', 'next_step' => $fine ? 'fine' : 'draft',
                'invocation_id' => (string) Str::uuid7(), 'requests_used' => 0, 'request_limit' => $limit, 'retry_count' => 0, 'length_repair_count' => 0,
                'control_history' => [$start]]);
            $this->authorizeExecution($novel, $limit, $executionLimit, $run, $reason);
            $this->assertFrozenSources($run);
            $novel->update(['status' => NovelStatus::Pending, 'pause_requested' => false]);

            return $run;
        });
        app(ContentExecutionService::class)->dispatch($run);

        return $run->refresh();
    }

    /** 旧产物只能通过此入口转为新协议；工作台问题冻结在新运行，旧授权绝不自动续用。
     * @param  list<string>|null  $issues  作者明确指定的问题，空值沿用原恢复入口。
     */
    public function recover(int $parentId, User $author, string $reason, ?int $requestLimit = null, ?int $executionLimit = null, bool $confirmUnknown = false, bool $rewrite = false, ?string $model = null, ?array $issues = null, ?int $expectedVersionId = null, ?int $submissionReviewId = null, bool $replan = false, bool $extraRound = false): ChapterGenerationRun
    {
        $this->outsideTransaction();
        ContentSchema::text($reason);
        $reference = ChapterGenerationRun::findOrFail($parentId);
        [$run, $created] = DB::transaction(function () use ($reference, $author, $reason, $requestLimit, $executionLimit, $confirmUnknown, $rewrite, $model, $issues, $expectedVersionId, $submissionReviewId, $replan, $extraRound): array {
            $novel = Novel::lockForUpdate()->findOrFail($reference->chapter->novel_id);
            $parent = ChapterGenerationRun::lockForUpdate()->findOrFail($reference->id);
            $review = $submissionReviewId === null ? null : ChapterReview::findOrFail($submissionReviewId);
            if ($review !== null) {
                $submission = ChapterSubmissionRun::findOrFail($review->submission_run_id);
                if ($submission->status !== 'failed' || $submission->stop_reason !== 'REVIEW_NOT_PASSED'
                    || $submission->chapter_id !== $parent->chapter_id || ! app(BookAuthorship::class)->allows($novel->id, $author, $submission->config['operator_id'])
                    || $parent->chapter->formal_version_id !== null || $review->version_id !== $parent->chapter->current_candidate_version_id
                    || $review->body_hash !== ChapterVersion::findOrFail($review->version_id)->body_hash
                    || $review->result_hash !== PlanningJson::hash($review->result) || $review->verdict !== 'needs_revision') {
                    throw new InvalidArgumentException('提交评审修订来源已变化');
                }
            }
            // 工作台的定点修订只能提交绑定版本的问题清单，旧恢复入口不能绕过轮次门禁；整章重写是独立的新候选，作者可明确授权。
            if ($issues === null && isset($parent->config['workbench']) && ! $rewrite) {
                throw new InvalidArgumentException('工作台修订必须从“针对指定问题修订”继续，或选择整章重写、人工编辑正文');
            }
            if ($existing = ChapterGenerationRun::where('parent_run_id', $parent->id)->first()) {
                if ($issues !== null && (! app(BookAuthorship::class)->allows($novel->id, $author, $existing->config['author_id'])
                    || data_get($existing->config, 'workbench.version_id') !== $expectedVersionId
                    || data_get($existing->config, 'workbench.issues') !== $issues)) {
                    throw new InvalidArgumentException('修订请求已变化，请刷新当前版本');
                }

                return [$existing, false];
            }
            // 已通过正文检查的候选只有在作者明确授权整章重写且本章尚未正式提交时才可另起新版本。
            $authorRewrite = $rewrite && $issues === null && $parent->chapter->formal_version_id === null;
            if (! in_array($parent->status, ['paused', 'error', 'completed'], true) || ($parent->stop_reason === 'b04_accepted' && $issues === null && $review === null && ! $authorRewrite) || $novel->status !== NovelStatus::Paused) {
                throw new InvalidArgumentException('当前运行不能恢复或验收已经完成');
            }
            $workbench = $issues === null ? null : app(RevisionWorkbench::class)->freeze($parent, $author, $expectedVersionId ?? 0, $issues, $extraRound);
            if ($workbench !== null && $rewrite) {
                throw new InvalidArgumentException('工作台仅允许定点修订，不能整章重写');
            }
            $this->assertIdle($novel, $confirmUnknown);
            $this->assertParentSources($parent);
            $source = $parent->chapter->current_candidate_version_id === null ? null : ChapterVersion::findOrFail($parent->chapter->current_candidate_version_id);
            $fine = $parent->config['enable_fine_outline'];
            $plan = $parent->plan_data;
            $snapshot = $parent->snapshot;
            $fineStageId = $parent->fine_stage_id;
            $refreshed = app(LegacyContentSources::class)->refreshedAfterManualFormalEdits($parent);
            if ($refreshed !== null) {
                foreach (['prior_context', 'style_signals', 'long_term_memory'] as $key) {
                    unset($snapshot[$key]);
                    if (array_key_exists($key, $refreshed)) {
                        $snapshot[$key] = $refreshed[$key];
                    }
                }
            }
            // 整章重写时若作者已修订本章章纲，改用最新修订重新冻结章计划，并丢弃按旧章纲生成的细纲；定点修订仍沿用原计划。
            $outlineRevision = $rewrite && $workbench === null
                ? app(OutlineRevisions::class)->freeze(NovelOutlineChapter::findOrFail($parent->outline_chapter_id)) : null;
            if ($outlineRevision !== null && $outlineRevision['revision'] !== null && ($snapshot['outline_revision']['id'] ?? null) !== $outlineRevision['revision']['id']) {
                $snapshot['source_chapter'] = $outlineRevision['source_chapter'];
                $snapshot['outline_revision'] = $outlineRevision['revision'];
                $plan = null;
                $fineStageId = null;
            }
            // 作者明确要求时整章重写一并丢弃旧细纲，按当前细纲契约重新规划；定点修订不能重排场景。
            if ($replan) {
                if (! $rewrite || $workbench !== null || ! $fine) {
                    throw new InvalidArgumentException('只有开启细纲的整章重写可以重新生成细纲');
                }
                $plan = null;
                $fineStageId = null;
            }
            // 整章重写按当前前文协议与上下文预算重新冻结，旧运行快照不变；正式前文由来源核对按版本重建。
            if ($rewrite && $workbench === null && $parent->chapter->number > 1
                && (($snapshot['prior_context']['version'] ?? null) !== CanonicalChapterContext::VERSION || ($snapshot['context_policy'] ?? null) !== app(ContextBuilder::class)->policy())) {
                $snapshot['prior_context'] = app(CanonicalChapterContext::class)->build($novel, $parent->chapter->number);
                $snapshot['context_policy'] = app(ContextBuilder::class)->policy();
            }
            // 整章重写按冻结前文链重新检索早前原文，索引已补齐的章节可被检索到；定点修订沿用父运行的检索结果。
            if ($rewrite && $workbench === null && $parent->chapter->number > 1) {
                $memory = app(ContextRetrieval::class)->context($novel, $parent->chapter->number, $snapshot['prior_context'], ContextRetrieval::planTexts($snapshot['source_chapter'], $snapshot['author_scene_plan'] ?? null));
                unset($snapshot['long_term_memory']);
                if ($memory !== null) {
                    $snapshot['long_term_memory'] = $memory;
                }
                // 整章重写重新冻结上一章交接与未完场面；定点修订沿用父运行快照。
                unset($snapshot['previous_handoff'], $snapshot['unfinished_opening']);
                $handoff = ChapterHandoff::previous($novel, $parent->chapter->number);
                if ($handoff !== null) {
                    $snapshot['previous_handoff'] = $handoff;
                }
                $opening = ChapterHandoff::unfinishedOpening($novel, $parent->chapter->number);
                if ($opening !== null) {
                    $snapshot['unfinished_opening'] = $opening;
                    // 旧细纲第一场若不在上一章结束地点，丢弃旧细纲并按当前未完场面重新规划。
                    if ($fine && is_array($plan) && ! ChapterHandoff::openingSceneAligned($plan, $opening)) {
                        $plan = null;
                        $fineStageId = null;
                    }
                }
            }
            if (! $fine) {
                $plan ??= $snapshot['source_chapter'];
            }
            $step = $fine && $plan === null ? 'fine' : ($source !== null && ! $rewrite ? 'revise' : 'draft');
            // 仅纠正自动段尾误报：保留旧失败，另建检查运行；真实残句或人工拒绝仍须修订。
            $controls = $parent->control_history;
            $lastControl = end($controls);
            $endingRecheck = ! $rewrite && $source !== null && $parent->stop_reason === 'reading_failed'
                && ($lastControl['acceptance_mode'] ?? null) === 'delegated_policy'
                && count($lastControl['notes'] ?? []) === 1
                && str_starts_with($lastControl['notes'][0], '自动段落完整性检查未通过：')
                && ContentExecutionContract::incompleteParagraphs($source->body) === [];
            if ($endingRecheck) {
                $step = 'check';
            }
            if ($step === 'revise' && count(ContentSchema::anchors($source->body)) < 2) {
                throw new InvalidArgumentException('源正文不足两段，无法保留范围外原文，请明确选择整章重写');
            }
            $settings = app(GeneralSettings::class);
            $config = $this->configuration($model ?? $parent->config['model'], $parent->config['temperature'], $fine, 8192, self::revisionBudget($settings->auto_revise_on_check_failure), $author->id, $reason);
            $config = $this->withModelCapabilities($config);
            // 已有验收分支的运行沿用原按段修复行为，与所选模型无关。
            $config['slot_repair'] = $config['slot_repair'] || isset($parent->snapshot['acceptance_branch']);
            // 没有指定本次模型时，沿用父运行冻结的细纲模型与正文模型；指定了就所有步骤都用它。
            if ($model === null) {
                $config = $this->withStageModels($config, $parent->config['fine_model'] ?? null, $parent->config['draft_model'] ?? null);
            }
            $config = $this->freezeExtendedOutput($config);
            if ($step === 'revise' && $config['max_retries'] === 0) {
                throw new InvalidArgumentException('设置禁止修订，不能新建修订运行');
            }
            $base = $step === 'fine' ? 3 : 2;
            // 整章重写沿用父运行的新书开关；定点修订和人工复查预算很紧，不把润色和阅读重写带过去。
            if (in_array($step, ['fine', 'draft'], true)) {
                $config = $this->withGenerationPasses($config, $parent->config);
            }
            $reviseCap = self::reviseRequestCap($config['max_retries']);
            $limit = $step === 'revise' ? ($requestLimit ?? $reviseCap) : $this->limit($requestLimit, $base, $config['max_retries'], in_array($step, ['fine', 'draft'], true) ? self::extraCycles($config) : 0);
            if ($endingRecheck) {
                $config['max_retries'] = 0;
                $limit = 1;
                $config['automated_ending_recheck'] = ['version_id' => $source->id, 'body_hash' => $source->body_hash];
            }
            // 每次修订加一次复查；另留一次给修订格式不合格时的运行内补发。
            if ($step === 'revise' && ($limit < 2 || $limit > $reviseCap)) {
                throw new InvalidArgumentException('恢复范围修订的请求上限只能是2到'.$reviseCap.'：每次修订、格式不合格时补发一次、推进检查');
            }
            $snapshot['recovery'] = ['parent_run_id' => $parent->id, 'parent_input_hash' => $parent->input_hash, 'parent_status' => $parent->status,
                'parent_stop_reason' => $parent->stop_reason, 'source_version_id' => $source?->id, 'source_body_hash' => $source?->body_hash,
                'source_lineage' => $source === null ? [] : $this->recoveryLineage($parent, $source), 'plan_hash' => PlanningJson::hash($plan), 'fine_stage_id' => $fineStageId];
            $config['request_cap'] = $limit;
            $config['initial_step'] = $step;
            // 冻结前轮响应契约错误，后继请求才能针对真实失败修复，旧响应不改写。
            $failedStage = $novel->stages()->where('input->run_id', $parent->id)->where('status', 'failed')->latest('id')->first();
            $config['recovery_validation_error'] = $this->stageValidationError($failedStage);
            // 最后一次若是无法确认的调用，没有校验说明；沿用同一步骤更早的具体问题，后继请求才能对着它改。
            if (! filled($config['recovery_validation_error'])) {
                $config['recovery_validation_error'] = $novel->stages()->where('input->run_id', $parent->id)->where('status', 'failed')->where('input->step', $step)->latest('id')->get()
                    ->map(fn (NovelStage $stage): ?string => $this->stageValidationError($stage))
                    ->first(fn (?string $error): bool => is_string($error) && filled($error));
            }
            // 只携带同一失败阶段的完整正文响应；后继运行冻结副本，旧费用及原始输出不修改。
            if ($step === 'draft' && data_get($failedStage?->output, 'data.step') === 'draft') {
                $failedLog = CostLog::where('novel_stage_id', $failedStage->id)
                    ->whereKey(data_get($failedStage->output, 'data.cost_log_id'))->where('status', 'succeeded')->first();
                $repaired = data_get($failedStage?->output, 'data.repaired_draft');
                if (is_array($repaired) && $repaired['hash'] === PlanningJson::hash($repaired['response']) && $repaired['source_input_hash'] === $parent->input_hash) {
                    // 继承已通过单段校验的合并结果及来源，失败槽位下一轮继续处理，不篡改旧响应。
                    $config['recovery_draft'] = ['cost_log_id' => $failedLog?->id, 'response' => $repaired['response'], 'merged_stage_id' => $failedStage->id, 'merged_hash' => $repaired['hash']];
                } elseif (($parentDraft = app(ContentExecutionService::class)->draftSource($parent)['draft'] ?? null) !== null && $config['slot_repair']) {
                    // 父运行内已继续修复过的场景一并继承，不退回到父运行创建时的旧草稿。
                    $config['recovery_draft'] = $parentDraft;
                    // 未达字数的完整单段只作为下次修复输入，绝不合入正式正文；截断时保留上次完整尝试。
                    $parts = $failedLog?->structured_output['paragraphs'] ?? null;
                    // 继承父运行内（含继续修复过程中）最接近预算的单段尝试。
                    $config['recovery_repair'] = app(ContentExecutionService::class)->draftSource($parent)['repair'] ?? null;
                    // 失败仍保留费用原文，但不能用离预算更远的新尝试替换更好的修复输入；单场景与多场景修复按场景分别比较。
                    if (is_array($parts) && isset($failedStage->output['data']['repair_slot'])) {
                        $config['recovery_repair'] = ContentExecutionService::closerAttempts($config['recovery_repair'], $config['recovery_draft']['response'] ?? null, $parts,
                            ContentExecutionContract::budget($parent->snapshot['novel']['chapter_length_policy'], $plan, $fine), $failedLog->id);
                    }
                } elseif (is_array($failedLog?->structured_output['paragraphs'] ?? null)) {
                    $config['recovery_draft'] = ['cost_log_id' => $failedLog->id, 'response' => $failedLog->structured_output];
                } elseif ($config['slot_repair'] && ($truncated = data_get($failedStage->output, 'data.truncated_draft') ?? ContentExecutionService::truncatedDraft(
                    CostLog::where('novel_stage_id', $failedStage->id)->whereKey(data_get($failedStage->output, 'data.cost_log_id'))->first(),
                    ContentExecutionContract::budget($parent->snapshot['novel']['chapter_length_policy'], $plan, $fine))) !== null) {
                    // 整章输出被截断：继承已完整写出的场景，未写完的场景由本次运行按细纲补写，不重写整章。
                    $config['recovery_draft'] = ['cost_log_id' => $truncated['cost_log_id'], 'response' => $truncated['response']];
                    $config['recovery_validation_error'] ??= '正文输出达到Token上限被截断，未写完的场景'.implode('、', $truncated['missing']).'需按细纲补写。';
                }
            }
            $config['recovery_findings'] = app(ContentExecutionService::class)->findings($parent, $source);
            if ($review !== null) {
                $config['submission_review'] = ['id' => $review->id, 'result_hash' => $review->result_hash, 'version_id' => $review->version_id, 'body_hash' => $review->body_hash];
                foreach ($review->result['findings'] as $index => $finding) {
                    $config['recovery_findings']['submission-review-'.$review->id.'-'.$index] = ['type' => 'submission_review', 'reason' => $finding['reason'], 'evidence_ids' => $finding['evidence_ids'], 'source_body_hash' => $review->body_hash];
                }
            }
            if ($workbench !== null) {
                $config['workbench'] = $workbench;
                foreach ($issues as $index => $issue) {
                    // 按批注重写：问题以“【第a至b段】”开头时绑定这些段落，修订范围限制在附近，不改动其他段落。
                    $scope = preg_match('/^【第(\d+)至(\d+)段】/u', $issue, $matches) === 1 ? array_map(fn (int $paragraph): string => 'p'.$paragraph, range((int) $matches[1], max((int) $matches[1], (int) $matches[2]))) : [];
                    $config['recovery_findings']['author-issue-'.($index + 1)] = ['type' => 'author_issue', 'reason' => $issue, ...($scope === [] ? [] : ['evidence_ids' => $scope]), 'source_body_hash' => $source->body_hash];
                }
            }
            $run = ChapterGenerationRun::create(['chapter_id' => $parent->chapter_id, 'outline_chapter_id' => $parent->outline_chapter_id,
                'parent_run_id' => $parent->id, 'source_version_id' => $source?->id, 'snapshot' => $snapshot, 'config' => $config,
                'input_hash' => PlanningJson::hash([$snapshot, $config]), 'plan_data' => $plan, 'fine_stage_id' => $fineStageId,
                'status' => 'pending', 'next_step' => $step, 'invocation_id' => (string) Str::uuid7(), 'requests_used' => 0, 'request_limit' => $limit, 'retry_count' => 0, 'length_repair_count' => 0,
                'control_history' => [['action' => 'recover_v14', 'author_id' => $author->id, 'reason' => $reason, 'request_limit' => $limit,
                    'old_model' => $parent->config['model'], 'new_model' => $config['model'], 'unknown_costs_preserved' => CostLog::where('novel_id', $novel->id)->where('status', 'unknown')->pluck('id')->all(), 'at' => now()->toIso8601String()]]]);
            $this->authorizeExecution($novel, $limit, $executionLimit, $run, $reason);
            $this->assertFrozenSources($run);
            $novel->update(['status' => NovelStatus::Pending, 'pause_requested' => false]);

            return [$run, true];
        });
        if ($created) {
            app(ContentExecutionService::class)->dispatch($run);
        }

        return $run->refresh();
    }

    /** 人工正文另存不可变候选并使旧检查失效，保存本身不投递AI请求。 */
    public function saveManualCandidate(int $novelId, int $versionId, User $author, int $draftRevision, string $reason, ?array $autoSubmit = null): ChapterVersion
    {
        ContentSchema::text($reason);

        return DB::transaction(function () use ($novelId, $versionId, $author, $draftRevision, $reason, $autoSubmit): ChapterVersion {
            $novel = Novel::lockForUpdate()->findOrFail($novelId);
            $source = app(ManualContentDrafts::class)->source($novelId, $versionId, $author);
            $this->assertIdle($novel, false);
            $parent = ChapterGenerationRun::findOrFail($source->run_id);
            $draft = DB::table('manual_content_drafts')->where(['chapter_id' => $source->chapter_id, 'actor_id' => $author->id])->first();
            if ($draft === null || (int) $draft->revision !== $draftRevision || (int) $draft->base_version_id !== $source->id) {
                throw new InvalidArgumentException('人工工作草稿已变化，请先保存并刷新');
            }
            ContentSchema::text($draft->title);
            ContentSchema::text($draft->body);
            if (ContentQualityContract::issues($draft->body, $parent->snapshot['novel']['chapter_length_policy']) !== []) {
                throw new InvalidArgumentException('正文未通过字数或完整性检查，工作草稿已保留，请继续编辑');
            }
            $refreshed = app(LegacyContentSources::class)->refreshedAfterManualFormalEdits($parent);
            if ($draft->title === $source->title && $draft->body === $source->body && $refreshed === null) {
                throw new InvalidArgumentException('正文和标题没有改变，无需创建相同候选');
            }
            // 已被提交评审驳回的正文原样重提只会再次驳回，须先按评审意见修改。
            $bodyHash = hash('sha256', $draft->body);
            $rejected = ChapterVersion::where('chapter_id', $source->chapter_id)->where('body_hash', $bodyHash)
                ->whereIn('id', ChapterReview::where('verdict', 'needs_revision')->select('version_id'))->orderByDesc('version')->first();
            if ($rejected !== null) {
                $reviewId = ChapterReview::where('version_id', $rejected->id)->where('verdict', 'needs_revision')->latest('id')->value('id');
                throw new InvalidArgumentException('正文与版本 '.$rejected->version.' 完全相同，该版本已被提交评审 #'.$reviewId.' 驳回；请先按评审意见修改后再保存，工作草稿已保留');
            }
            $snapshot = $refreshed ?? $parent->snapshot;
            $snapshot['recovery'] = ['parent_run_id' => $parent->id, 'parent_input_hash' => $parent->input_hash, 'parent_status' => $parent->status,
                'parent_stop_reason' => $parent->stop_reason, 'source_version_id' => $source->id, 'source_body_hash' => $source->body_hash,
                'source_lineage' => $this->recoveryLineage($parent, $source), 'plan_hash' => PlanningJson::hash($parent->plan_data), 'fine_stage_id' => $parent->fine_stage_id];
            $config = $this->configuration($parent->config['model'], $parent->config['temperature'], $parent->config['enable_fine_outline'], 8192, 0, $author->id, $reason);
            $config['initial_step'] = 'check';
            $config['request_cap'] = 1;
            $config['manual_edit'] = ['source_version_id' => $source->id, 'body_hash' => hash('sha256', $draft->body), 'title' => $draft->title, 'author_id' => $author->id];
            // “保存并重新提交”：作者已通读修改后的正文，授权检查通过即记录全文核对并一键提交，随运行冻结。
            if ($autoSubmit !== null) {
                $config['auto_submit'] = $autoSubmit;
            }
            $run = ChapterGenerationRun::create(['chapter_id' => $source->chapter_id, 'outline_chapter_id' => $parent->outline_chapter_id, 'parent_run_id' => $parent->id,
                'source_version_id' => $source->id, 'snapshot' => $snapshot, 'config' => $config, 'input_hash' => PlanningJson::hash([$snapshot, $config]),
                'plan_data' => $parent->plan_data, 'fine_stage_id' => $parent->fine_stage_id, 'status' => 'paused', 'next_step' => 'check', 'stop_reason' => 'manual_draft_saved',
                'invocation_id' => (string) Str::uuid7(), 'requests_used' => 0, 'request_limit' => 1, 'retry_count' => 0, 'length_repair_count' => 0,
                'control_history' => [['action' => 'manual_edit_saved', 'author_id' => $author->id, 'reason' => $reason, 'at' => now()->toIso8601String()]]]);
            $stage = NovelStage::create(['novel_id' => $novelId, 'stage' => Stage::Content, 'status' => StageStatus::Completed,
                'execution_count' => 0, 'input' => ['run_id' => $run->id, 'author_id' => $author->id, 'mode' => 'manual_edit'],
                'output' => ['mode' => 'manual_edit', 'body_hash' => $config['manual_edit']['body_hash']], 'started_at' => now(), 'finished_at' => now()]);
            $version = ChapterVersion::create(['chapter_id' => $source->chapter_id, 'run_id' => $run->id, 'source_stage_id' => $stage->id, 'parent_version_id' => $source->id,
                'version' => (int) ChapterVersion::where('chapter_id', $source->chapter_id)->max('version') + 1, 'title' => $draft->title, 'body' => $draft->body,
                'body_hash' => $config['manual_edit']['body_hash'], 'character_count' => ContentSchema::count($draft->body), 'count_version' => ContentSchema::COUNT_VERSION, 'created_at' => now()]);
            $source->chapter->update(['current_candidate_version_id' => $version->id, 'title' => $version->title, 'progression_result' => null, 'status' => ChapterStatus::Checking]);
            // 草稿已成为新候选，删除后下次打开以当前候选为起点，不会在出现更新候选后误把旧草稿合并回来。
            DB::table('manual_content_drafts')->where('id', $draft->id)->delete();
            $this->assertFrozenSources($run->fresh());

            return $version;
        });
    }

    /** 人工修改一步到位所需的请求数：推进检查 1 次，评审与事件提取各 1 次。 */
    public const MANUAL_SUBMIT_REQUESTS = 3;

    /** 人工修改一步到位：保存为新候选并开始推进检查；检查通过后按作者授权记录全文核对，再评审、提取并在通过时正式提交。
     * 任一关没过就停下，问题回到人工编辑页；最多 3 次请求，本书执行上限按需自动调到够用。
     */
    public function saveManualAndSubmit(int $novelId, int $versionId, User $author, int $draftRevision, string $reason): ChapterGenerationRun
    {
        $this->outsideTransaction();
        $novel = Novel::findOrFail($novelId);
        $limit = max($novel->max_execution_count, $novel->execution_count + self::MANUAL_SUBMIT_REQUESTS);
        $version = $this->saveManualCandidate($novelId, $versionId, $author, $draftRevision, $reason,
            ['operator_id' => $author->id, 'reason' => $reason, 'execution_limit' => $limit, 'at' => now()->toIso8601String()]);

        return $this->continue($version->run_id, executionLimit: $limit, reason: $reason, authorId: $author->id);
    }

    /** 一步到位的后半程：推进检查通过后记录作者授权的全文核对并发起一键提交；被拒时留档，作者可在工作台手动继续。只执行一次。 */
    public function continueAutoSubmit(int $id): void
    {
        $run = ChapterGenerationRun::find($id);
        $grant = $run?->config['auto_submit'] ?? null;
        if (! is_array($grant) || $run->status !== 'completed' || $run->stop_reason !== 'awaiting_review'
            || collect($run->control_history)->contains(fn (array $item): bool => str_starts_with((string) ($item['action'] ?? ''), 'auto_submit'))) {
            return;
        }
        try {
            $submission = $this->startSubmission($run, User::findOrFail($grant['operator_id']), $grant['reason'], (int) $grant['execution_limit']);
            $entry = ['action' => 'auto_submit_started', 'submission_run_id' => $submission->id];
        } catch (Throwable $exception) {
            $entry = ['action' => 'auto_submit_failed', 'error' => mb_substr($exception->getMessage(), 0, 500)];
        }
        $run->refresh()->update(['control_history' => [...$run->control_history, [...$entry, 'at' => now()->toIso8601String()]]]);
    }

    /** 推进检查已通过、正文未再改动的候选（例如 AI 修订后检查通过）：作者确认已通读后直接评审、提取并在通过时正式提交，最多 2 次请求。 */
    public function submitCheckedCandidate(int $runId, User $author, string $reason): ChapterSubmissionRun
    {
        $this->outsideTransaction();
        ContentSchema::text($reason);
        $run = ChapterGenerationRun::findOrFail($runId);
        if ($run->status !== 'completed' || $run->stop_reason !== 'awaiting_review') {
            throw new InvalidArgumentException('当前候选的推进检查还没有通过，不能直接提交');
        }
        $novel = $run->chapter->novel;

        // 提交准备最多三次请求（评审、事件提取、待核台账）。
        return $this->startSubmission($run, $author, $reason, max($novel->max_execution_count, $novel->execution_count + 3));
    }

    /** 记录作者已通读的全文核对，再按同一授权发起一键提交。 */
    private function startSubmission(ChapterGenerationRun $run, User $author, string $reason, int $executionLimit): ChapterSubmissionRun
    {
        $this->recordReading($run->id, $author, true, ['作者人工修改或采纳修订后已通读正文，并授权：推进检查通过即视为全文核对通过。']);
        $chapter = $run->chapter->fresh();

        return app(ChapterSubmissionService::class)->prepare($chapter->current_candidate_version_id, $author,
            app(CanonicalBaselines::class)->activeStateBefore($chapter->novel, $chapter->number), $reason, $executionLimit, autoCommit: ['reason' => $reason]);
    }

    /** 人工编辑页“让 AI 改选中的问题”：编辑区有改动时先保存为新候选，再按选中的问题定点修订并复查（最多 3 次请求，计入工作台修订轮次）。
     * 结果成为新候选；作者在编辑页查看改动后决定采纳（继续提交）或回到上一版。
     *
     * @param  list<string>  $issues
     */
    public function reviseSelectedIssues(int $novelId, int $versionId, User $author, int $draftRevision, array $issues, string $reason, bool $extraRound = false): ChapterGenerationRun
    {
        $this->outsideTransaction();
        $candidate = ChapterVersion::findOrFail($versionId);
        $draft = DB::table('manual_content_drafts')->where(['chapter_id' => $candidate->chapter_id, 'actor_id' => $author->id])->first();
        if ($draft !== null && ($draft->body !== $candidate->body || $draft->title !== $candidate->title)) {
            $candidate = $this->saveManualCandidate($novelId, $versionId, $author, $draftRevision, $reason);
        } elseif ($draft !== null) {
            // 草稿与候选相同，修订结果会成为新候选；删掉草稿，避免之后被当作过期旧草稿。
            DB::table('manual_content_drafts')->where('id', $draft->id)->delete();
        }
        $parent = ChapterGenerationRun::where('chapter_id', $candidate->chapter_id)->latest('id')->firstOrFail();
        $novel = Novel::findOrFail($novelId);

        return $this->recover($parent->id, $author, $reason, 3, max($novel->max_execution_count, $novel->execution_count + 3),
            issues: $issues, expectedVersionId: $candidate->id, extraRound: $extraRound);
    }

    /** 同一授权只能补未执行步骤，不扩大冻结请求上限或重发未知付费意图。 */
    public function continue(int $id, bool $confirmUnknown = false, ?int $requestLimit = null, ?int $executionLimit = null, ?string $reason = null, ?int $authorId = null): ChapterGenerationRun
    {
        $this->outsideTransaction();
        $run = DB::transaction(function () use ($id, $requestLimit, $executionLimit, $reason, $authorId): ChapterGenerationRun {
            $reference = ChapterGenerationRun::findOrFail($id);
            // 与暂停及消费入口统一先锁小说再锁运行，避免并发恢复锁顺序反转。
            $novel = Novel::lockForUpdate()->findOrFail($reference->chapter->novel_id);
            $run = ChapterGenerationRun::lockForUpdate()->findOrFail($id);
            $this->assertFrozenSources($run);
            if (($run->config['version'] ?? null) !== ContentExecutionContract::VERSION || $run->status !== 'paused'
                || ! in_array($run->stop_reason, ['execution_limit', 'dispatch_failed', 'reading_failed', 'user_paused', 'manual_draft_saved'], true) || $novel->status !== NovelStatus::Paused
                || ($requestLimit !== null && $requestLimit !== $run->request_limit)) {
                throw new InvalidArgumentException('不能直接继续；旧协议或已发送的失败请求须使用显式恢复');
            }
            if (isset($run->config['manual_edit']) && ! app(BookAuthorship::class)->allowsId($novel->id, $authorId, $run->config['author_id'])) {
                throw new InvalidArgumentException('人工候选检查只能由原编辑作者授权');
            }
            $this->assertIdle($novel, false);
            if ($run->stop_reason === 'reading_failed') {
                if (! app(ContentExecutionService::class)->canRevise($run, false)) {
                    throw new InvalidArgumentException('全文修订额度已经耗尽，需另行明确授权恢复');
                }
                $run->next_step = 'revise';
            }
            ContentSchema::text($reason ?? '');
            $this->authorizeExecution($novel, $run->request_limit - $run->requests_used, $executionLimit, $run, $reason);
            $run->update(['status' => 'pending', 'stop_reason' => null, 'invocation_id' => (string) Str::uuid7(),
                'control_history' => [...$run->control_history, ['action' => 'continue', 'author_id' => $authorId, 'reason' => $reason, 'at' => now()->toIso8601String()]]]);
            $novel->update(['status' => NovelStatus::Pending, 'pause_requested' => false]);

            return $run;
        });
        app(ContentExecutionService::class)->dispatch($run);

        return $run->refresh();
    }

    /** 修订因响应格式停止时，按当前校验规则重新检查本运行已保存的修订响应；通过则登记采用并继续推进检查，不重发修订请求。 */
    public function revalidateRevision(int $id, User $author, string $reason): ChapterGenerationRun
    {
        $this->outsideTransaction();
        ContentSchema::text($reason);
        $run = DB::transaction(function () use ($id, $author, $reason): ChapterGenerationRun {
            $reference = ChapterGenerationRun::findOrFail($id);
            $novel = Novel::lockForUpdate()->findOrFail($reference->chapter->novel_id);
            $run = ChapterGenerationRun::lockForUpdate()->findOrFail($id);
            $this->assertFrozenSources($run);
            if (($run->config['version'] ?? null) !== ContentExecutionContract::VERSION || $run->status !== 'paused' || $run->stop_reason !== 'invalid_schema'
                || $run->next_step !== 'revise' || $novel->status !== NovelStatus::Paused || $run->chapter->formal_version_id !== null) {
                throw new InvalidArgumentException('只有因修订响应格式停止的当前协议运行可以重新校验已保存响应');
            }
            if (! app(BookAuthorship::class)->allows($novel->id, $author, $run->config['author_id'])) {
                throw new InvalidArgumentException('只能由本书作者重新校验');
            }
            $this->assertIdle($novel, true);
            // 采用已保存响应不计请求；之后的推进检查仍需一次请求与执行额度。
            if ($run->requests_used >= $run->request_limit || $novel->execution_count >= $novel->max_execution_count) {
                throw new InvalidArgumentException('采用后还需一次推进检查，但本运行请求额度或小说执行次数已用完');
            }
            $found = app(ContentExecutionService::class)->revalidatableRevision($run);
            if ($found['entry'] === null) {
                throw new InvalidArgumentException('已保存的修订响应仍未通过当前校验：'.$found['error']);
            }
            $run->update(['status' => 'pending', 'stop_reason' => null, 'invocation_id' => (string) Str::uuid7(),
                'control_history' => [...$run->control_history, ['action' => 'revalidate_revision', ...$found['entry'], 'author_id' => $author->id, 'reason' => $reason, 'at' => now()->toIso8601String()]]]);
            $novel->update(['status' => NovelStatus::Pending, 'pause_requested' => false]);

            return $run;
        });
        app(ContentExecutionService::class)->dispatch($run);

        return $run->refresh();
    }

    /** 推进检查因响应格式停止时，按当前规则重新检查本运行已保存的检查响应；通过则记下结论，不重发检查请求。 */
    public function revalidateCheck(int $id, User $author, string $reason, bool $confirmUnknown = false): ChapterGenerationRun
    {
        $this->outsideTransaction();
        ContentSchema::text($reason);
        $run = DB::transaction(function () use ($id, $author, $reason, $confirmUnknown): ChapterGenerationRun {
            $reference = ChapterGenerationRun::findOrFail($id);
            $novel = Novel::lockForUpdate()->findOrFail($reference->chapter->novel_id);
            $run = ChapterGenerationRun::lockForUpdate()->findOrFail($id);
            $this->assertFrozenSources($run);
            $this->assertRecheckable($run, $novel, $author);
            $this->assertIdle($novel, $confirmUnknown);
            $found = app(ContentExecutionService::class)->revalidatableCheck($run);
            if ($found['entry'] === null) {
                throw new InvalidArgumentException('已保存的检查响应仍未通过当前校验：'.$found['error']);
            }
            $version = ChapterVersion::where('chapter_id', $run->chapter_id)->findOrFail($run->chapter->current_candidate_version_id);
            $confirmed = $confirmUnknown ? $this->unacknowledgedUnknownIds($novel) : [];
            $entry = ['action' => 'revalidate_check', ...$found['entry'], 'body_hash' => $version->body_hash, 'author_id' => $author->id, 'reason' => $reason, 'at' => now()->toIso8601String()];
            if ($confirmed !== []) {
                $entry['confirm_unknown'] = true;
                $entry['confirmed_unknown_log_ids'] = $confirmed;
            }
            $run->update(['status' => 'pending', 'stop_reason' => null, 'invocation_id' => (string) Str::uuid7(),
                'control_history' => [...$run->control_history, $entry]]);
            $novel->update(['status' => NovelStatus::Pending, 'pause_requested' => false]);

            return $run;
        });
        app(ContentExecutionService::class)->dispatch($run);

        return $run->refresh();
    }

    /** 当前候选还没有检查结论时，只再做一次推进检查，不改已有正文。 */
    public function recheck(int $id, User $author, string $reason, ?int $executionLimit = null, bool $confirmUnknown = false): ChapterGenerationRun
    {
        $this->outsideTransaction();
        ContentSchema::text($reason);
        $run = DB::transaction(function () use ($id, $author, $reason, $executionLimit, $confirmUnknown): ChapterGenerationRun {
            $reference = ChapterGenerationRun::findOrFail($id);
            $novel = Novel::lockForUpdate()->findOrFail($reference->chapter->novel_id);
            $run = ChapterGenerationRun::lockForUpdate()->findOrFail($id);
            $this->assertFrozenSources($run);
            $this->assertRecheckable($run, $novel, $author);
            if ($run->requests_used >= $run->request_limit) {
                throw new InvalidArgumentException('本运行请求额度已用完，不能只重新检查');
            }
            $this->assertIdle($novel, $confirmUnknown);
            $needed = $run->request_limit - $run->requests_used;
            $this->authorizeExecution($novel, $needed, $executionLimit, $run, $reason);
            $version = ChapterVersion::where('chapter_id', $run->chapter_id)->findOrFail($run->chapter->current_candidate_version_id);
            $confirmed = $confirmUnknown ? $this->unacknowledgedUnknownIds($novel) : [];
            $entry = ['action' => 'recheck', 'body_hash' => $version->body_hash, 'author_id' => $author->id, 'reason' => $reason, 'at' => now()->toIso8601String()];
            if ($confirmed !== []) {
                $entry['confirm_unknown'] = true;
                $entry['confirmed_unknown_log_ids'] = $confirmed;
            }
            $run->update(['status' => 'pending', 'stop_reason' => null, 'invocation_id' => (string) Str::uuid7(),
                'control_history' => [...$run->control_history, $entry]]);
            $novel->update(['status' => NovelStatus::Pending, 'pause_requested' => false]);

            return $run;
        });
        app(ContentExecutionService::class)->dispatch($run);

        return $run->refresh();
    }

    /** 只有停在推进检查、当前候选还没有检查结论、且没有自动流程正在推进本章时，才能只复查。 */
    private function assertRecheckable(ChapterGenerationRun $run, Novel $novel, User $author): void
    {
        $version = $run->chapter->current_candidate_version_id === null ? null : ChapterVersion::where('chapter_id', $run->chapter_id)->find($run->chapter->current_candidate_version_id);
        if (($run->config['version'] ?? null) !== ContentExecutionContract::VERSION || $run->status !== 'paused' || $run->stop_reason !== 'invalid_schema'
            || $run->next_step !== 'check' || $novel->status !== NovelStatus::Paused || $run->chapter->formal_version_id !== null || $version === null
            || ChapterProgressionCheck::where('version_id', $version->id)->where('body_hash', $version->body_hash)->exists()
            || ProductionRun::drivingChapter($novel->id, $run->chapter->number) !== null) {
            throw new InvalidArgumentException('只有停在推进检查、且当前候选还没有检查结论的运行可以只重新检查');
        }
        if (! app(BookAuthorship::class)->allows($novel->id, $author, $run->config['author_id'])) {
            throw new InvalidArgumentException('只能由本书作者重新检查');
        }
    }

    /** 历史消息只拒绝并留日志；新协议始终交给唯一执行器。 */
    public function runStep(int $id, string $token, AiTextGenerationService $ai, ProgressionChecker $checker): void
    {
        app(ContentExecutionService::class)->runStep($id, $token, $ai);
    }

    /** 队列失败回调沿用同一幂等中断处理。 */
    public function interrupted(int $id, string $token): void
    {
        app(ContentExecutionService::class)->interrupted($id, $token);
    }

    /** 父运行若只因前序正式稿被人工改过而对不上，允许另起新运行；其他来源错误仍拒绝。 */
    private function assertParentSources(ChapterGenerationRun $parent): void
    {
        try {
            $this->assertFrozenSources($parent);
        } catch (InvalidArgumentException $error) {
            if (app(LegacyContentSources::class)->refreshedAfterManualFormalEdits($parent) === null) {
                throw $error;
            }
        }
    }

    /** 新旧协议共同核对规划来源；历史解析器没有生成能力。 */
    public function assertFrozenSources(ChapterGenerationRun $run): void
    {
        // 冻结版本与当前协议共用同一执行器核验；冻结版本只读，不能直接继续。
        if (ContentExecutionContract::readable($run->config['version'] ?? null)) {
            app(ContentExecutionService::class)->validate($run);
        } else {
            app(LegacyContentSources::class)->assertSources($run);
        }
    }

    /** 全文核对与提交准备：前序正式稿只被人工改过时，仍按当前正文继续；其他来源错误仍拒绝。旧运行快照不改写。 */
    public function assertSourcesAllowingManualPriorEdits(ChapterGenerationRun $run): void
    {
        try {
            $this->assertFrozenSources($run);

            return;
        } catch (InvalidArgumentException $error) {
            $refreshed = app(LegacyContentSources::class)->refreshedAfterManualFormalEdits($run);
            if ($refreshed === null) {
                throw $error;
            }
            $probe = clone $run;
            $probe->setRelation('chapter', $run->chapter);
            $probe->snapshot = $refreshed;
            $probe->input_hash = PlanningJson::hash([$refreshed, $run->config]);
            try {
                $this->assertFrozenSources($probe);
            } catch (InvalidArgumentException) {
                throw $error;
            }
        }
    }

    /** 提交准备写入的正文来源：人工改过前序正式稿时改用当前前文，正文运行快照不动。
     * @return array<string, mixed>
     */
    public function submissionContentSources(ChapterGenerationRun $run): array
    {
        $this->assertSourcesAllowingManualPriorEdits($run);

        return app(LegacyContentSources::class)->refreshedAfterManualFormalEdits($run) ?? $run->snapshot;
    }

    /** 同章祖先链必须逐环核对输入摘要。
     * @return list<array{run_id: int, input_hash: string}>
     */
    public function recoveryLineage(ChapterGenerationRun $parent, ChapterVersion $source): array
    {
        return app(LegacyContentSources::class)->sourceLineage($parent, $source);
    }

    /** 全文阅读独立于模型通过；不通过只保存意见，不暗中继续付费。 */
    public function recordReading(int $id, User $author, bool $accepted, array $notes): ChapterGenerationRun
    {
        return app(ContentExecutionService::class)->recordReading($id, $author, $accepted, $notes);
    }

    /** 按步骤选模型：细纲模型与正文模型（首稿、场景修复与修订）与主模型不同时冻结进运行，正文模型的输出容量与逐场景修复能力随之冻结。
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function withStageModels(array $config, ?string $fineModel, ?string $draftModel): array
    {
        if ($fineModel !== null && $fineModel !== $config['model']) {
            $config['fine_model'] = $fineModel;
        }
        if ($draftModel !== null && $draftModel !== $config['model']) {
            $config['draft_model'] = $draftModel;
            // 逐场景修复是首稿的修复方式，按正文模型的能力冻结；验收分支沿用原行为。
            $config['slot_repair'] = ModelProfiles::profile($draftModel)['slot_repair'] || ($config['slot_repair'] && ! ModelProfiles::profile($config['model'])['slot_repair']);
            $draftTokens = ModelProfiles::extendedOutputTokens($draftModel);
            if ($draftTokens !== null) {
                $config['draft_max_output_tokens'] = $draftTokens;
                $config['repair_max_output_tokens'] = $draftTokens;
                $config['revision_max_output_tokens'] = $draftTokens;
            } else {
                unset($config['draft_max_output_tokens'], $config['repair_max_output_tokens'], $config['revision_max_output_tokens']);
            }
        }

        return $config;
    }

    /** 细纲、正文、修订和检查都按将要执行该步骤的模型冻结扩展输出；起始步骤不是修订时也冻结，否则同一次运行里的修订仍停在8192。没有扩展容量的模型不抬高上限。
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function freezeExtendedOutput(array $config): array
    {
        $main = $config['extended_output_tokens'] ?? null;
        $draftModel = $config['draft_model'] ?? null;
        $draftTokens = is_string($draftModel) && $draftModel !== '' ? ModelProfiles::extendedOutputTokens($draftModel) : $main;
        $fineModel = $config['fine_model'] ?? null;
        $fineTokens = is_string($fineModel) && $fineModel !== '' ? ModelProfiles::extendedOutputTokens($fineModel) : $main;
        if (is_string($draftModel) && $draftModel !== '') {
            if ($draftTokens !== null) {
                $config['draft_max_output_tokens'] = $draftTokens;
                $config['repair_max_output_tokens'] = $draftTokens;
                $config['revision_max_output_tokens'] = $draftTokens;
            } else {
                unset($config['draft_max_output_tokens'], $config['repair_max_output_tokens'], $config['revision_max_output_tokens']);
            }
        } elseif ($main !== null) {
            $config['draft_max_output_tokens'] = $main;
            $config['repair_max_output_tokens'] = $main;
            $config['revision_max_output_tokens'] = $main;
        }
        if ($main !== null) {
            $config['check_max_output_tokens'] = $main;
        }
        if (is_string($fineModel) && $fineModel !== '') {
            if ($fineTokens !== null) {
                $config['fine_max_output_tokens'] = $fineTokens;
            } else {
                unset($config['fine_max_output_tokens']);
            }
        } elseif ($main !== null) {
            $config['fine_max_output_tokens'] = $main;
        }

        return $config;
    }

    /** 失败阶段的校验说明；笼统的字段错误补上本次返回里多出或缺少的字段，供后继请求和页面使用。 */
    private function stageValidationError(?NovelStage $stage): ?string
    {
        if ($stage === null) {
            return null;
        }
        $error = data_get($stage->output, 'data.validation_error');
        if (! is_string($error)) {
            return null;
        }
        $step = data_get($stage->input, 'step');
        $payload = CostLog::query()->find(data_get($stage->output, 'data.cost_log_id'))?->structured_output;

        return ContentSchema::describeStoredFields($error, is_string($step) ? $step : null, $payload);
    }

    /** 冻结模型配置中的扩展能力；运行建立后不再随配置文件变化。
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function withModelCapabilities(array $config): array
    {
        $profile = ModelProfiles::profile($config['model']);

        return [...$config, 'extended_output_tokens' => $profile['extended_output_tokens'], 'slot_repair' => $profile['slot_repair']];
    }

    private function configuration(string $model, float $temperature, bool $fine, int $tokens, int $retries, int $authorId, string $reason): array
    {
        TextRequestOptions::setting($temperature);
        if (trim($model) === '' || strlen($model) > 128 || $retries < 0) {
            throw new InvalidArgumentException('模型或修订设置无效');
        }
        $config = ['version' => ContentExecutionContract::VERSION, 'model' => trim($model), 'temperature' => $temperature,
            'enable_fine_outline' => $fine, 'scene_state' => true, 'style_rules' => ContentStyleRules::VERSION, 'chapter_handoff' => ChapterHandoff::WHEREABOUTS_VERSION, 'scene_transition' => ContentExecutionContract::SCENE_TRANSITION, 'word_check' => ContentStyleRules::WORD_CHECK, 'chapter_title' => ContentExecutionService::OUTLINE_TITLE, 'emotion_palette' => EmotionPalette::VERSION, 'chapter_coherence' => ChapterCoherence::VERSION, 'prompt_order' => ContentExecutionContract::WRITING_FIRST, 'reading_quality' => ReadingQuality::VERSION, 'volume_milestone' => VolumeMilestones::VERSION, 'opening_revision' => OpeningBrief::REVISION_VERSION, 'max_output_tokens' => $tokens, 'max_retries' => min(self::AUTO_REVISIONS, $retries), 'author_id' => $authorId,
            'authorization' => ['scope' => 'bounded_content', 'reason' => $reason, 'at' => now()->toIso8601String()],
            'protocol' => array_combine(['fine', 'draft', 'revise', 'check'], array_map(fn (string $step): string => hash('sha256', ContentExecutionContract::instructions($step)), ['fine', 'draft', 'revise', 'check']))];

        return json_decode(json_encode($config, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    }

    /** 开启自动修订时冻结 3 次，关闭时冻结 0 次。已创建的运行仍用各自冻结的次数。 */
    public static function revisionBudget(bool $enabled): int
    {
        return $enabled ? self::AUTO_REVISIONS : 0;
    }

    /** 定点修订恢复的请求上限：每次修订加一次复查，再留一次格式补发。 */
    public static function reviseRequestCap(int $retries): int
    {
        return max(2, 2 * max(0, $retries) + 1);
    }

    /** 阅读重写和默认润色各要一轮「修订 + 复查」，只加在冻结了对应开关的运行上。
     * @param  array<string, mixed>|null  $config
     */
    public static function extraCycles(?array $config): int
    {
        if ($config === null) {
            return 0;
        }

        return (int) (($config['reading_rewrite'] ?? null) === ReadingQuality::REWRITE_VERSION)
            + (int) (($config['style_polish'] ?? null) === ContentStyleRules::POLISH_VERSION);
    }

    /** 从本书或父运行抄上新书开关；没有的键保持原样，旧运行不会凭空打开。
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>|null  $source
     * @return array<string, mixed>
     */
    private function withGenerationPasses(array $config, ?array $source): array
    {
        foreach ([
            'reading_rewrite' => ReadingQuality::REWRITE_VERSION,
            'style_polish' => ContentStyleRules::POLISH_VERSION,
            'sample_instruction' => StoryProfile::SAMPLE_VERSION,
            'scene_streak' => ScenePlanning::STREAK_VERSION,
            'prop_cap' => ContentStyleRules::PROP_CAP,
            'protagonist_advantage' => ProtagonistAdvantage::VERSION,
        ] as $key => $version) {
            if (($source[$key] ?? null) === $version) {
                $config[$key] = $version;
            }
        }

        return $config;
    }

    /** 硬上限不能通过表单或CLI增大；允许明确选择更小预算。默认按“生成 + 自动修订复查”预留，作者可多授权一次，供正文格式不合格时运行内补发后仍能自动修订。阅读重写和默认润色另加轮次，只对冻结了开关的书。 */
    private function limit(?int $requested, int $base, int $retries, int $extraCycles = 0): int
    {
        $maximum = $base + 2 * ($retries + $extraCycles) + RequestMargin::spare($base);
        $limit = $requested ?? $maximum - 1;
        if ($limit < $base || $limit > $maximum) {
            throw new InvalidArgumentException('请求额度超出本次有限生成范围');
        }

        return $limit;
    }

    /** 作者尚未确认的未知故事请求。已确认的编号不再挡住后续章节，费用记录本身保持未知。
     * @return list<int>
     */
    public function unacknowledgedUnknownIds(Novel $novel): array
    {
        $query = CostLog::where('novel_id', $novel->id)->storyRequests()->where('status', 'unknown');
        $acknowledged = $this->acknowledgedUnknownLogIds($novel);
        if ($acknowledged !== []) {
            $query->whereNotIn('id', $acknowledged);
        }

        return $query->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /** 有活动请求时禁止创建新运行；未知结果必须单独确认风险。 */
    private function assertIdle(Novel $novel, bool $confirmUnknown): void
    {
        if ($novel->stages()->where('status', 'running')->exists() || ChapterGenerationRun::whereHas('chapter', fn ($q) => $q->where('novel_id', $novel->id))->whereIn('status', ['pending', 'running'])->exists()
            || CostLog::where('novel_id', $novel->id)->storyRequests()->where('status', 'pending')->exists()) {
            throw new InvalidArgumentException('存在活动步骤或尚未确认的未知调用');
        }
        if (! $confirmUnknown && $this->unacknowledgedUnknownIds($novel) !== []) {
            throw new InvalidArgumentException('存在尚未确认的未知调用');
        }
    }

    /** 生产运行和已启动章节里明确确认过的未知请求。
     * @return list<int>
     */
    private function acknowledgedUnknownLogIds(Novel $novel): array
    {
        $ids = ProductionRun::latestFor($novel->id)?->acknowledgedUnknownLogIds() ?? [];
        $histories = ChapterGenerationRun::query()->whereHas('chapter', fn ($query) => $query->where('novel_id', $novel->id))->pluck('control_history');
        foreach ($histories as $history) {
            foreach ($history ?? [] as $entry) {
                if (($entry['confirm_unknown'] ?? false) === true) {
                    array_push($ids, ...$entry['confirmed_unknown_log_ids'] ?? []);
                }
            }
        }

        return collect($ids)->filter(fn ($id): bool => is_int($id) && $id > 0)->unique()->values()->all();
    }

    /** 小说总额度只在用户明确提供新值时调整，并留下审计。 */
    private function authorizeExecution(Novel $novel, int $needed, ?int $requested, ChapterGenerationRun $run, string $reason): void
    {
        $limit = $requested ?? $novel->max_execution_count;
        if ($needed < 1 || $limit < $novel->max_execution_count || $limit < $novel->execution_count + $needed || $limit > 2147483647) {
            throw new InvalidArgumentException('小说剩余总额度不足：本次最多需要 '.$needed.' 次请求，已用 '.$novel->execution_count.' / 上限 '.$novel->max_execution_count.'，请把本小说执行总上限至少调到 '.max($novel->max_execution_count, $novel->execution_count + $needed).'。');
        }
        if ($limit !== $novel->max_execution_count) {
            $run->update(['control_history' => [...$run->control_history, ['action' => 'execution_limit', 'old' => $novel->max_execution_count, 'new' => $limit, 'reason' => $reason, 'at' => now()->toIso8601String()]]]);
            $novel->update(['max_execution_count' => $limit]);
        }
    }

    /** 外部请求不能处于外层事务，以确保费用意图先提交。 */
    private function outsideTransaction(): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new InvalidArgumentException('正文入口不能处于外层事务');
        }
    }
}
