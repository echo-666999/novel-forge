<?php

namespace App\Services\Pipeline;

use App\Enums\GenerationMode;
use App\Enums\NovelStatus;
use App\Enums\Stage;
use App\Enums\StageStatus;
use App\Jobs\RunOutlineBatchJob;
use App\Models\CostLog;
use App\Models\Novel;
use App\Models\NovelOutlineChapter;
use App\Models\NovelOutlinePlan;
use App\Models\NovelSettingConfirmation;
use App\Models\NovelStage;
use App\Models\ProductionRun;
use App\Models\StoryStructureVersion;
use App\Models\User;
use App\Services\Ai\TextRequestOptions;
use App\Settings\GeneralSettings;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/** 固定范围大纲编排；沿用小说锁与次数额度，每批成功后才推进游标。 */
final class OutlineGenerationService
{
    /** 带故事根基的新计划首批章数；之后每批10章。 */
    public const FIRST_BATCH_SIZE = 5;

    /** 全书大纲批次数：带故事根基的书首批5章，之后每批10章；其余每批10章。 */
    public static function batchCount(int $chapters, bool $shortFirstBatch = true): int
    {
        return $shortFirstBatch ? 1 + (int) ceil(max(0, $chapters - self::FIRST_BATCH_SIZE) / 10) : max(1, (int) ceil($chapters / 10));
    }

    /** 明确付费启动，输入只能引用同一本小说的有效确认版本。 */
    public function start(Novel $reference, int $confirmationId, User $author, ?string $modelOverride = null): NovelOutlinePlan
    {
        $this->outsideTransaction();
        $plan = DB::transaction(function () use ($reference, $confirmationId, $author, $modelOverride): NovelOutlinePlan {
            $novel = Novel::query()->lockForUpdate()->findOrFail($reference->id);
            $confirmation = NovelSettingConfirmation::query()->where('novel_id', $novel->id)->findOrFail($confirmationId);
            $this->validConfirmation($novel, $confirmation);
            if ($novel->status !== NovelStatus::Paused || $novel->current_stage !== Stage::Outline || $novel->outlinePlans()->exists() || $novel->stages()->where('status', StageStatus::Running->value)->exists()) {
                $this->reject('小说不在可启动大纲的边界，或已有大纲计划。');
            }
            if ($novel->execution_count >= $novel->max_execution_count) {
                $this->reject('剩余执行额度不足，不能发送大纲请求。');
            }
            $settings = app(GeneralSettings::class);
            // 按步骤选模型：章节大纲与全书大纲各自冻结；本书没单独指定时用本次指定或本书模型。
            $model = StageModels::model($novel->generation_config, 'outline', $modelOverride);
            $masterModel = StageModels::model($novel->generation_config, 'master_outline', $modelOverride);
            if ($model === '' || strlen($model) > 128 || $masterModel === '' || strlen($masterModel) > 128) {
                $this->reject('默认模型标识不合法。');
            }
            // 自动编排任务有210秒执行窗口；普通大纲队列仍保持60秒请求边界。
            // 建书时冻结了全书大纲的新书：先生成总纲与分卷，再按卷滚动生成章节大纲；请求更长，统一用长超时队列。
            $production = ProductionRun::where('novel_id', $novel->id)->exists();
            $master = ($novel->generation_config['master_outline'] ?? null) === MasterOutline::VERSION;
            $timeout = $master || $production ? 180 : 60;
            $config = TextRequestOptions::outline($settings->temperature, 1, min(10, $novel->target_chapters), $novel->target_chapters, $timeout)->toArray();
            unset($config['range']);
            $token = (string) Str::uuid7();
            $plan = NovelOutlinePlan::query()->create([
                'novel_id' => $novel->id, 'setting_confirmation_id' => $confirmation->id, 'target_chapters' => $novel->target_chapters,
                'snapshot' => ['confirmation_hash' => $confirmation->content_hash, 'novel' => $novel->planningInput(), 'confirmed_setting' => $confirmation->setting, 'decisions' => $confirmation->decisions],
                // 新计划冻结爽点节奏：每章标兑现点、情绪最高点与钩子类型，爽点类型取本书题材包。
                'config' => [...$config, 'model' => $model, 'batch_size' => 10, 'prompt_version' => 'b03-outline-prompt-v1', 'enable_fine_outline' => data_get($novel->generation_config, 'enable_fine_outline'),
                    'payoff_rhythm' => OutlineRhythm::config($novel->planningInput(), ($novel->generation_config['payoff_gap'] ?? null) === OutlineRhythm::PAYOFF_GAP),
                    // 新计划冻结自动登记伏笔：首批列出长程伏笔，接纳时登记进伏笔账本。
                    'outline_foreshadows' => OutlineForeshadows::VERSION,
                    // 新计划冻结多线编排：首批定义线索，每章标线索、视角与短切镜头。
                    'outline_threads' => OutlineThreads::VERSION,
                    // 新计划冻结推进点口径第二版：兑现与情绪立场也算推进。
                    'reader_points' => OutlineSchema::READER_POINTS,
                    // 新书且设定里有优势卡时，章纲才安排使用章节。旧书和没有卡片的书不带这个标记。
                    ...(ProtagonistAdvantage::frozen($novel->generation_config) && ProtagonistAdvantage::cards($confirmation->setting) !== [] ? ['protagonist_advantage' => ProtagonistAdvantage::VERSION] : []),
                    // 新书先单独生成全书大纲（总纲与分卷），章节大纲按卷滚动：只生成到当前卷和下一卷。
                    // 手动模式生成全书大纲后暂停，作者在卷弧规划页审阅或修改分卷后再继续；自动模式直接继续。
                    ...($master ? ['master_outline' => MasterOutline::VERSION, 'pause_after_master' => ! $production, ...($masterModel === $model ? [] : ['master_model' => $masterModel]),
                        // 新书按单元滚动：卷内分单元，章纲按单元生成，只领先若干单元。
                        ...(MasterOutline::units($novel->generation_config) ? ['unit_rolling' => MasterOutline::UNIT_VERSION] : []),
                        // 新书粗卷纲与细卷纲两段生成：全书大纲只写粗卷纲，进入每卷前再细化出单元。
                        ...(MasterOutline::detail($novel->generation_config) ? ['volume_detail' => MasterOutline::DETAIL_VERSION] : []),
                        // 新书单元写完后，下一单元章纲带上前一单元摘要和落点；卷写完后的调整由作者确认。已启动的计划不补这个标记。
                        ...(PlanReview::enabled($novel->generation_config) ? ['plan_review' => PlanReview::VERSION] : []),
                        ...(($novel->generation_config['macro_goal_block'] ?? null) === OutlineRhythm::MACRO_BLOCK ? ['macro_goal_block' => OutlineRhythm::MACRO_BLOCK] : [])]
                        // 旧流程：带故事根基的书首批另要安排开篇交代、全书走向、节奏和伏笔，10章会超出8192输出上限，首批只排5章。
                        : (isset($confirmation->setting['opening_brief']) ? ['first_batch_size' => self::FIRST_BATCH_SIZE] : []))],
                'next_chapter' => 1, 'status' => 'pending', 'invocation_id' => $token,
                'control_history' => [$this->control('start', $author->id, $novel->max_execution_count, $novel->max_execution_count, '作者显式启动大纲')],
            ]);
            // 显式启动新阶段同时解除上一阶段的暂停意图。
            $novel->update(['status' => NovelStatus::Pending, 'pause_requested' => false]);

            return $plan;
        });
        $this->dispatch($plan->id, $plan->invocation_id);

        return $plan->refresh();
    }

    /** 显式续跑或重试；加额度必须有原因，未知费用必须明确确认。 */
    public function continue(int $planId, bool $confirmUnknown = false, ?int $maxExecutionCount = null, ?string $reason = null, ?int $authorId = null): NovelOutlinePlan
    {
        $this->outsideTransaction();
        $reference = NovelOutlinePlan::query()->findOrFail($planId);
        $plan = DB::transaction(function () use ($reference, $confirmUnknown, $maxExecutionCount, $reason, $authorId): NovelOutlinePlan {
            $novel = Novel::query()->lockForUpdate()->findOrFail($reference->novel_id);
            $plan = NovelOutlinePlan::query()->lockForUpdate()->findOrFail($reference->id);
            $this->validConfirmation($novel, $plan->confirmation, $plan->outline_through !== null);
            if (! in_array($plan->status, ['paused', 'error'], true) || $novel->stages()->where('status', StageStatus::Running->value)->exists()) {
                $this->reject('仅暂停或失败且没有活动尝试的计划允许继续。');
            }
            $uncertain = CostLog::query()->where('novel_id', $novel->id)->whereIn('status', ['unknown', 'pending'])->exists();
            $latest = $novel->stages()->where('stage', Stage::Outline->value)->latest('id')->first();
            if (! $confirmUnknown && ($uncertain || data_get($latest?->output, 'data.outcome') === 'unknown')) {
                $this->reject('上次结果未知，核查后使用 --confirm-unknown 接受可能重复计费。');
            }
            $oldLimit = $novel->max_execution_count;
            $newLimit = $maxExecutionCount ?? $oldLimit;
            if ($newLimit < $oldLimit || $newLimit > 2147483647 || $newLimit <= $novel->execution_count) {
                $this->reject('执行上限不能减少，且必须大于已执行次数。');
            }
            if ($newLimit !== $oldLimit && (! is_string($reason) || preg_match('/(*UCP)\S/u', $reason) !== 1)) {
                $this->reject('提高执行上限必须填写原因。');
            }
            $switch = $this->switchModel($plan, $novel);
            // 全书大纲走 330 秒任务，章节批次也要等满计划里的 180 秒。手动继续若改回 60 秒，章纲会在模型还没写完时被掐断，并记成“结果无法确认”。
            $timeout = MasterOutline::frozen($plan->config) || ProductionRun::where('novel_id', $novel->id)->exists() ? 180 : 60;
            $plan->update(['status' => 'pending', 'stop_reason' => null, 'invocation_id' => (string) Str::uuid7(),
                'control_history' => [...$plan->control_history, [...$this->control('continue', $authorId, $oldLimit, $newLimit, $reason ?? '显式继续现有大纲'), 'timeout_seconds' => $timeout, ...$switch]]]);
            $novel->update(['status' => NovelStatus::Pending, 'pause_requested' => false, 'max_execution_count' => $newLimit]);

            return $plan;
        });
        $this->dispatch($plan->id, $plan->invocation_id);

        return $plan->refresh();
    }

    /** 单任务只领用一批，调用在事务外执行，成功后才投递下一批。 */
    public function runBatch(int $planId, string $token, OutlineExecutor $executor): void
    {
        $this->outsideTransaction();
        $reference = NovelOutlinePlan::query()->find($planId);
        if ($reference === null) {
            return;
        }
        $claim = DB::transaction(fn (): ?array => $this->claim($reference, $token));
        if ($claim === null) {
            return;
        }
        [$novel, $stage] = $claim;
        $started = hrtime(true);
        try {
            $result = $executor->execute($novel, $stage);
        } catch (Throwable) {
            $result = StageResult::failed('大纲结果无法确认，请核查阶段和费用；未自动重发。', ['outcome' => 'unknown']);
        }
        // 结算异常保留 running，交给任务失败回调按同一令牌转为未知结果。
        $nextToken = DB::transaction(fn (): ?string => $this->settle($reference, $token, $stage->id, $result, (int) ((hrtime(true) - $started) / 1000000)));
        if ($nextToken !== null) {
            $this->dispatch($planId, $nextToken);
        }
    }

    /** 领用短事务先锁小说再锁计划，其他入口遵守同样的锁顺序。
     * @return array{Novel, NovelStage}|null
     */
    private function claim(NovelOutlinePlan $reference, string $token): ?array
    {
        $novel = Novel::query()->lockForUpdate()->findOrFail($reference->novel_id);
        $plan = NovelOutlinePlan::query()->lockForUpdate()->findOrFail($reference->id);
        if ($plan->invocation_id !== $token || $plan->status !== 'pending' || $novel->status !== NovelStatus::Pending || $novel->stages()->where('status', StageStatus::Running->value)->exists()) {
            return null;
        }
        $this->validConfirmation($novel, $plan->confirmation, $plan->outline_through !== null);
        if ($novel->current_stage !== Stage::Outline || data_get($plan->snapshot, 'confirmation_hash') !== $plan->confirmation->content_hash || ! is_bool(data_get($plan->config, 'enable_fine_outline'))) {
            $this->reject('冻结输入与当前大纲边界不一致。');
        }
        $accepted = $plan->chapters()->selectRaw('count(*) as count, min(chapter_number) as first_number, max(chapter_number) as last_number')->first();
        if ((int) $accepted->count !== $plan->next_chapter - 1 || ($plan->next_chapter > 1 && ((int) $accepted->first_number !== 1 || (int) $accepted->last_number !== $plan->next_chapter - 1))) {
            $this->reject('已接纳章节不连续，拒绝覆盖或跳章。');
        }
        if ($novel->execution_count >= $novel->max_execution_count) {
            $plan->update(['status' => 'paused', 'stop_reason' => 'execution_limit']);
            $novel->update(['status' => NovelStatus::Paused]);

            return null;
        }
        // 冻结了全书大纲的计划：先单独生成总纲与分卷。
        if (MasterOutline::frozen($plan->config) && $plan->roadmap === null) {
            $stage = $novel->stages()->create([
                'stage' => Stage::Outline, 'status' => StageStatus::Running,
                'execution_count' => (int) $novel->stages()->where('stage', Stage::Outline->value)->max('execution_count') + 1,
                'input' => [...$plan->snapshot, ...app(SocialOrderVersions::class)->outlineOverride($novel, $plan->snapshot), 'simulation' => false, 'pipeline' => ['version' => OutlineSchema::VERSION], 'mode' => 'master',
                    'outline_plan_id' => $plan->id, 'invocation_id' => $token, 'generation_config' => $plan->config,
                    'range' => ['start' => 0, 'end' => 0, 'total' => $plan->target_chapters],
                    'previous_stage_id' => $plan->confirmation->source_stage_id,
                    'execution' => ['execution_count' => $novel->execution_count + 1, 'max_execution_count' => $novel->max_execution_count]],
                'started_at' => now(),
            ]);
            $novel->update(['status' => NovelStatus::Running, 'execution_count' => $novel->execution_count + 1]);
            $plan->update(['status' => 'running']);

            return [$novel, $stage];
        }
        // 两段生成：要写的章所在的卷还没细化时，先单独请求这一卷的细卷纲。
        if (MasterOutline::detail($plan->config) && $plan->roadmap !== null && ($detail = $this->pendingVolumeDetail($novel, $plan)) !== null) {
            $previous = $novel->stages()->where('stage', Stage::Outline->value)->where('status', StageStatus::Completed->value)->where('input->outline_plan_id', $plan->id)->latest('id')->first();
            $stage = $novel->stages()->create([
                'stage' => Stage::Outline, 'status' => StageStatus::Running,
                'execution_count' => (int) $novel->stages()->where('stage', Stage::Outline->value)->max('execution_count') + 1,
                'input' => [...$plan->snapshot, ...app(SocialOrderVersions::class)->outlineOverride($novel, $plan->snapshot), 'simulation' => false, 'pipeline' => ['version' => OutlineSchema::VERSION], 'mode' => 'volume_detail',
                    'outline_plan_id' => $plan->id, 'invocation_id' => $token, 'generation_config' => $plan->config,
                    'range' => ['start' => $detail['volume']['start'], 'end' => $detail['volume']['end'], 'total' => $plan->target_chapters],
                    'roadmap' => $plan->roadmap, 'handoff' => $plan->handoff, 'volume_detail' => $detail,
                    'previous_chapters' => $plan->chapters()->where('chapter_number', '>=', max(1, $plan->next_chapter - 10))->orderBy('chapter_number')->get()
                        ->map(fn (NovelOutlineChapter $chapter): array => $chapter->only(['chapter_number', 'title', 'summary', 'hook']))->all(),
                    'previous_stage_id' => $previous?->id ?? $plan->confirmation->source_stage_id,
                    'execution' => ['execution_count' => $novel->execution_count + 1, 'max_execution_count' => $novel->max_execution_count]],
                'started_at' => now(),
            ]);
            $novel->update(['status' => NovelStatus::Running, 'execution_count' => $novel->execution_count + 1]);
            $plan->update(['status' => 'running']);

            return [$novel, $stage];
        }
        $start = $plan->next_chapter;
        $end = min($start + ($start === 1 ? (int) ($plan->config['first_batch_size'] ?? 10) : 10) - 1, $plan->target_chapters);
        // 按卷滚动：一批不跨卷，也不超过本轮要生成到的章节。
        $volume = MasterOutline::frozen($plan->config) ? app(StoryStructure::class)->volumeAt($novel, $start) : null;
        if ($volume !== null) {
            $end = min($end, (int) $volume['end'], $plan->outline_through ?? $plan->target_chapters);
            // 按单元滚动：一批也不跨单元。
            if (MasterOutline::units($plan->config) && ($unit = app(StoryStructure::class)->unitAt($novel, $start)) !== null) {
                $end = min($end, (int) $unit['end']);
            }
        }
        $previous = $novel->stages()->where('stage', Stage::Outline->value)->where('status', StageStatus::Completed->value)->where('input->outline_plan_id', $plan->id)->latest('id')->first();
        if ($start > 1 && ($previous === null || PlanningJson::hash($plan->handoff) !== PlanningJson::hash(data_get($previous->output, 'data.handoff')))) {
            $this->reject('前批延续摘要与成功记录不一致。');
        }
        if ($start > 1) {
            $first = $novel->stages()->where('stage', Stage::Outline->value)->where('status', StageStatus::Completed->value)->where('input->outline_plan_id', $plan->id)->oldest('id')->first();
            if (PlanningJson::hash($plan->roadmap) !== PlanningJson::hash(data_get($first?->output, 'data.roadmap'))) {
                $this->reject('冻结的全书走向已变化，拒绝继续。');
            }
        }
        $rhythm = OutlineRhythm::frozen($plan->config) !== null;
        $threaded = OutlineThreads::frozen($plan->config);
        $advantage = ProtagonistAdvantage::frozen($plan->config);
        $previousChapters = $plan->chapters()->where('chapter_number', '>=', max(1, $start - 10))->orderBy('chapter_number')->get()->map(fn (NovelOutlineChapter $chapter): array => $chapter->only(['chapter_number', 'title', 'summary', 'objective', 'conflict', 'hook', 'progression_points', ...($rhythm ? ['rhythm'] : []), ...($threaded ? ['threads'] : []), ...($advantage ? ['advantage_uses'] : [])]))->all();
        // 先前用过的优势仍可再用。交给本批看曾经在哪些章用过，不表示已经用完。
        $advantageHistory = [];
        if ($advantage) {
            foreach ($plan->chapters()->whereNotNull('advantage_uses')->orderBy('chapter_number')->get(['chapter_number', 'advantage_uses']) as $chapter) {
                if (is_array($chapter->advantage_uses) && $chapter->advantage_uses !== []) {
                    $advantageHistory[] = ['chapter_number' => $chapter->chapter_number, 'advantage_uses' => array_values($chapter->advantage_uses)];
                }
            }
        }
        // 前批节奏提醒交给本批，让模型在本批补上；旧计划不带此字段。
        $feedback = $rhythm ? (data_get($previous?->output, 'data.rhythm_issues') ?? []) : [];
        $threadFeedback = $threaded ? (data_get($previous?->output, 'data.thread_issues') ?? []) : [];
        // 旧计划配置不覆盖；显式恢复的等待时间单独冻结在新尝试与操作记录中。
        $attemptConfig = $plan->config;
        $latestControl = collect($plan->control_history)->last();
        if (isset($latestControl['timeout_seconds'])) {
            $attemptConfig['timeout_seconds'] = $latestControl['timeout_seconds'];
        }
        // 作者在继续或生成下一卷时改了章节大纲模型：本批按变更后的模型请求，冻结进本批尝试。
        $attemptConfig['model'] = self::outlineModel($plan);
        // 旧计划冻结的章纲上限仍是8192；本批按当前上限请求。已完成的全书大纲和卷与单元不重跑，计划冻结配置本身不改。
        $attemptConfig['max_output_tokens'] = TextRequestOptions::outline((float) $attemptConfig['temperature'], $start, $end, (int) $plan->target_chapters, (int) ($attemptConfig['timeout_seconds'] ?? 60))->maxOutputTokens;
        $stage = $novel->stages()->create([
            'stage' => Stage::Outline, 'status' => StageStatus::Running,
            'execution_count' => (int) $novel->stages()->where('stage', Stage::Outline->value)->max('execution_count') + 1,
            'input' => [...$plan->snapshot, ...app(SocialOrderVersions::class)->outlineOverride($novel, $plan->snapshot), 'simulation' => false, 'pipeline' => ['version' => OutlineSchema::VERSION],
                'outline_plan_id' => $plan->id, 'invocation_id' => $token, 'generation_config' => $attemptConfig,
                'range' => ['start' => $start, 'end' => $end, 'total' => $plan->target_chapters],
                'roadmap' => $plan->roadmap, 'handoff' => $plan->handoff, 'previous_chapters' => $previousChapters,
                // 本批所在卷与弧的要求，以及下一卷方向；来自冻结的卷弧规划（作者可能已修改）。
                ...($volume !== null ? ['volume_plan' => app(StoryStructure::class)->volumePlan($novel, $start, $end)] : []),
                // 本批正好从新单元开头写时，带上最近一个已写完且有摘要的单元；章纲领先的那个单元还没写时，用再往前一个。缺摘要不拦这一批。
                ...(($unitReview = app(PlanReview::class)->unitReview($novel, $start, $plan->config)) === null ? [] : ['unit_review' => $unitReview]),
                // 作者在卷弧上标了在走线索的弧，交给本批作为多线安排的依据。
                ...($threaded && ($arcs = app(StoryStructure::class)->arcThreads($novel, $start, $end)) !== [] ? ['author_arcs' => $arcs] : []),
                ...($threadFeedback === [] ? [] : ['thread_feedback' => ['issues' => $threadFeedback, 'instruction' => '前一批大纲的多线问题，本批要补上：断档的线索尽早用一章主推或一个短切镜头带回来，主线独占太久就插一条别的线。']]),
                ...($feedback === [] ? [] : ['rhythm_feedback' => ['issues' => $feedback, 'instruction' => '前一批大纲的节奏问题，本批要补上：缺中兑现就尽早安排一次完整的先压后扬，钩子类型换一种，同一手段用多了就换别的手段解决冲突。']]),
                ...($advantageHistory === [] ? [] : ['advantage_history' => $advantageHistory]),
                'previous_stage_id' => $previous?->id ?? $plan->confirmation->source_stage_id,
                'execution' => ['execution_count' => $novel->execution_count + 1, 'max_execution_count' => $novel->max_execution_count]],
            'started_at' => now(),
        ]);
        $novel->update(['status' => NovelStatus::Running, 'execution_count' => $novel->execution_count + 1]);
        $plan->update(['status' => 'running']);

        return [$novel, $stage];
    }

    /** 整批原子接纳，迟到结果不能覆盖已结束尝试或新令牌。 */
    private function settle(NovelOutlinePlan $reference, string $token, int $stageId, StageResult $result, int $durationMs): ?string
    {
        $novel = Novel::query()->lockForUpdate()->findOrFail($reference->novel_id);
        $plan = NovelOutlinePlan::query()->lockForUpdate()->findOrFail($reference->id);
        $stage = $novel->stages()->lockForUpdate()->findOrFail($stageId);
        if ($plan->invocation_id !== $token || $plan->status !== 'running' || $stage->status !== StageStatus::Running || data_get($stage->input, 'invocation_id') !== $token || $novel->status !== NovelStatus::Running || $novel->current_stage !== Stage::Outline) {
            return null;
        }
        $detailed = $result->succeeded && ($stage->input['mode'] ?? null) === 'volume_detail';
        if ($detailed) {
            // 细卷纲：本卷单元存进新的冻结卷弧规划；第一卷章纲生成到第几个单元末，之后每次一个单元。章纲进度和延续摘要不变。
            $volume = $stage->input['volume_detail']['volume'];
            $units = $result->output['volume_units'];
            app(StoryStructure::class)->saveVolumeUnits($novel, User::findOrFail($plan->confirmation->confirmed_by), (int) $volume['start'], $units);
            $lead = $plan->next_chapter === 1 ? MasterOutline::LEAD_UNITS : 1;
            $plan->outline_through = max((int) $plan->outline_through, (int) $units[min($lead, count($units)) - 1]['end']);
        }
        if ($result->succeeded && ! $detailed) {
            foreach ($result->output['chapters'] as $chapter) {
                NovelOutlineChapter::query()->create(['outline_plan_id' => $plan->id, 'source_stage_id' => $stage->id, ...$chapter]);
            }
            $plan->next_chapter = $stage->input['range']['end'] + 1;
            $plan->handoff = $result->output['handoff'];
            // 全书大纲：分卷存为冻结的卷弧规划，本轮章节大纲生成到第二卷末。
            if (($stage->input['mode'] ?? null) === 'master') {
                $plan->next_chapter = 1;
                $plan->handoff = null;
                app(StoryStructure::class)->saveGenerated($novel, User::findOrFail($plan->confirmation->confirmed_by), $result->output['volumes']);
                // 按单元滚动只生成到第几个单元末，否则生成到第二卷末。
                // 两段生成时先不定，等第一卷细卷纲出来再定。
                $plan->outline_through = match (true) {
                    MasterOutline::detail($plan->config) => null,
                    MasterOutline::units($plan->config) => MasterOutline::leadThrough($result->output['volumes']),
                    default => (int) ($result->output['volumes'][1]['end'] ?? $result->output['volumes'][0]['end']),
                };
            }
            if ($plan->roadmap === null) {
                $plan->roadmap = $result->output['roadmap'];
                // 首批伏笔登记进账本；登记结果写进本批输出，失败不影响大纲接纳。
                if (OutlineForeshadows::frozen($plan->config) && isset($result->output['roadmap']['foreshadows'])) {
                    $result = StageResult::completed([...$result->output, 'foreshadow_registration' => OutlineForeshadows::register($plan, $result->output['roadmap']['foreshadows'])], $result->cost);
                }
            }
        }
        $stage->update(['status' => $result->succeeded ? StageStatus::Completed : StageStatus::Failed,
            'output' => ['simulation' => false, 'stage' => 'outline', 'data' => $result->output], 'error_message' => $result->error,
            'cost' => $result->cost, 'duration_ms' => $durationMs, 'finished_at' => now()]);
        if (! $result->succeeded) {
            $plan->status = $novel->execution_count >= $novel->max_execution_count ? 'paused' : 'error';
            // 预算不足或未登记单价在请求前就被拦下，单独标出，作者补足预算后显式恢复。
            $plan->stop_reason = $plan->status === 'paused' ? 'execution_limit'
                : (in_array($result->output['error_category'] ?? null, ['budget_exhausted', 'budget_price_unknown'], true) ? 'budget_exhausted' : 'batch_failed');
        } elseif ($plan->next_chapter > $plan->target_chapters) {
            $plan->status = 'completed';
            $plan->stop_reason = 'awaiting_next_stage';
            $novel->current_stage = $plan->config['enable_fine_outline'] ? Stage::FineOutline : Stage::Content;
        } elseif (($stage->input['mode'] ?? null) === 'master' && ($plan->config['pause_after_master'] ?? false)) {
            // 手动模式：作者审阅分卷后显式继续。
            $plan->status = 'paused';
            $plan->stop_reason = 'master_ready';
        } elseif ($plan->outline_through !== null && $plan->next_chapter > $plan->outline_through) {
            // 按卷滚动：当前卷和下一卷已生成，先写正文，写到最后一卷时再生成下一卷。
            $plan->status = 'volume_ready';
            $plan->stop_reason = 'awaiting_next_volume';
            $novel->current_stage = $plan->config['enable_fine_outline'] ? Stage::FineOutline : Stage::Content;
        } elseif ($novel->pause_requested) {
            // 当前批结果已保存，只暂停尚未执行的下一批。
            $plan->status = 'paused';
            $plan->stop_reason = 'user_paused';
        } elseif ($novel->execution_count >= $novel->max_execution_count) {
            $plan->status = 'paused';
            $plan->stop_reason = 'execution_limit';
        } else {
            $plan->status = 'pending';
            $plan->stop_reason = null;
            $plan->invocation_id = (string) Str::uuid7();
        }
        // 这一批失败仍可从断点继续，书保持暂停。整本书标成“运行异常”会让作者以为程序崩溃。
        $novel->status = $plan->status === 'pending' ? NovelStatus::Pending : NovelStatus::Paused;
        $stageCount = $plan->config['enable_fine_outline'] ? 6 : 5;
        $novel->progress = number_format((1 + ($plan->next_chapter - 1) / $plan->target_chapters) * 100 / $stageCount, 2, '.', '');
        $plan->saveOrFail();
        $novel->saveOrFail();

        return $plan->status === 'pending' ? $plan->invocation_id : null;
    }

    /** 按卷滚动：正文写到已生成章节的最后一卷时，再生成下一卷的章节大纲。小说须在暂停边界、没有活动尝试。 */
    public function extendVolume(int $planId, ?int $authorId = null): NovelOutlinePlan
    {
        $this->outsideTransaction();
        $reference = NovelOutlinePlan::query()->findOrFail($planId);
        $plan = DB::transaction(function () use ($reference, $authorId): NovelOutlinePlan {
            $novel = Novel::query()->lockForUpdate()->findOrFail($reference->novel_id);
            $plan = NovelOutlinePlan::query()->lockForUpdate()->findOrFail($reference->id);
            if ($plan->status !== 'volume_ready' || $novel->status !== NovelStatus::Paused || $novel->stages()->where('status', StageStatus::Running->value)->exists()) {
                $this->reject('只有已生成到下一卷、且小说在暂停边界时，才能生成后面一卷的章节大纲。');
            }
            if ($novel->execution_count >= $novel->max_execution_count) {
                $this->reject('剩余执行额度不足，不能发送大纲请求。');
            }
            // 按单元滚动时生成下一个单元，否则生成下一卷。
            $next = MasterOutline::units($plan->config) ? app(StoryStructure::class)->unitAt($novel, $plan->next_chapter) : app(StoryStructure::class)->volumeAt($novel, $plan->next_chapter);
            $through = (int) ($next['end'] ?? $plan->target_chapters);
            // 两段生成：下一卷还没细化时先不定，领取时先细化，细卷纲出来后再生成一个单元。
            $detail = MasterOutline::detail($plan->config) && $this->pendingVolumeDetail($novel, $plan) !== null;
            if ($detail) {
                $through = $plan->next_chapter - 1;
            }
            $switch = $this->switchModel($plan, $novel);
            $plan->update(['status' => 'pending', 'stop_reason' => null, 'outline_through' => $through, 'invocation_id' => (string) Str::uuid7(),
                'control_history' => [...$plan->control_history, [...$this->control('extend_volume', $authorId, $novel->max_execution_count, $novel->max_execution_count, $detail ? '为第'.$plan->next_chapter.'章起这一卷生成细卷纲，再生成第一个单元的章节大纲' : '生成第'.$plan->next_chapter.'至'.$through.'章的章节大纲'), ...$switch]]]);
            $novel->update(['status' => NovelStatus::Pending, 'pause_requested' => false, 'current_stage' => Stage::Outline]);

            return $plan;
        });
        $this->dispatch($plan->id, $plan->invocation_id);

        return $plan->refresh();
    }

    /** 继续或生成下一卷时，本书单独指定的章节大纲模型与计划冻结的不同，就从之后的批次起改用新模型，变更记进操作记录。
     * 没有单独指定时沿用当前模型；冻结的计划配置不改，变更只记在操作记录里，领用批次时按它冻结进本批尝试。
     *
     * @return array{model_change?: array{from: string, to: string}}
     */
    private function switchModel(NovelOutlinePlan $plan, Novel $novel): array
    {
        $model = StageModels::explicit($novel->generation_config, 'outline');
        $current = self::outlineModel($plan);
        if ($model === null || $model === $current) {
            return [];
        }

        return ['model_change' => ['from' => $current, 'to' => $model]];
    }

    /** 章节大纲批次当前使用的模型：计划冻结的模型，之后按操作记录里最近一次模型变更。冻结配置本身不改。 */
    public static function outlineModel(NovelOutlinePlan $plan): string
    {
        $change = collect($plan->control_history)->last(fn (array $control): bool => isset($control['model_change']['to']));

        return (string) ($change['model_change']['to'] ?? $plan->config['model'] ?? '');
    }

    /** 两段生成时，下一章所在的卷如果还没细化，返回细卷纲请求要用的资料（本卷粗卷纲、卷序号、全部卷的粗卷纲）；已细化或没有分卷时为 null。
     * @return array{volume_number: int, volume_count: int, volume: array<string, mixed>, volumes: list<array<string, mixed>>}|null
     */
    private function pendingVolumeDetail(Novel $novel, NovelOutlinePlan $plan): ?array
    {
        $structure = StoryStructureVersion::where('novel_id', $novel->id)->where('status', 'frozen')->latest('id')->first()?->structure ?? [];
        foreach ($structure as $index => $volume) {
            if ($plan->next_chapter < $volume['start'] || $plan->next_chapter > $volume['end']) {
                continue;
            }
            $done = $novel->stages()->where('stage', Stage::Outline->value)->where('status', StageStatus::Completed->value)->where('input->outline_plan_id', $plan->id)
                ->where('input->mode', 'volume_detail')->where('input->range->start', (int) $volume['start'])->exists();
            $coarse = fn (array $item): array => array_intersect_key($item, array_flip(['title', 'start', 'end', 'goal', 'turning_point', 'climax', 'ending_state', 'threads_in_play']));

            return $done ? null : ['volume_number' => $index + 1, 'volume_count' => count($structure), 'volume' => $coarse($volume), 'volumes' => array_map($coarse, $structure)];
        }

        return null;
    }

    /** 正文第 $chapter 章开始前是否需要先生成下一卷：计划停在“已生成到下一卷”，且这一章已进入已生成章节的最后一卷。 */
    public function needsNextVolume(NovelOutlinePlan $plan, int $chapter): bool
    {
        if ($plan->status !== 'volume_ready') {
            return false;
        }
        // 按单元滚动时看已生成的最后一个单元，否则看最后一卷。
        $last = MasterOutline::units($plan->config) ? app(StoryStructure::class)->unitAt($plan->novel, $plan->next_chapter - 1) : app(StoryStructure::class)->volumeAt($plan->novel, $plan->next_chapter - 1);

        return $last !== null && $chapter >= (int) $last['start'];
    }

    /** 队列中断只结算本令牌拥有的尝试，不重发、不冲销已知费用。 */
    public function interrupted(int $planId, string $token): void
    {
        $reference = NovelOutlinePlan::query()->find($planId);
        if ($reference === null) {
            return;
        }
        DB::transaction(function () use ($reference, $token): void {
            $novel = Novel::query()->lockForUpdate()->findOrFail($reference->novel_id);
            $plan = NovelOutlinePlan::query()->lockForUpdate()->findOrFail($reference->id);
            if ($plan->invocation_id !== $token || ! in_array($plan->status, ['pending', 'running'], true)) {
                return;
            }
            $stage = $novel->stages()->where('status', StageStatus::Running->value)->where('input->invocation_id', $token)->lockForUpdate()->first();
            if ($stage !== null) {
                $log = CostLog::query()->where('novel_stage_id', $stage->id)->latest('id')->first();
                if ($log?->status === 'pending') {
                    $log->update(['status' => 'unknown', 'error_category' => 'queue_interrupted', 'error_message' => '队列中断，结果未知；未自动重发。', 'finished_at' => now()]);
                }
                $stage->update(['status' => StageStatus::Failed, 'error_message' => '大纲任务中断，请核查费用后显式继续。',
                    'output' => ['simulation' => false, 'stage' => 'outline', 'data' => ['outcome' => 'unknown', 'cost_log_id' => $log?->id]], 'finished_at' => now()]);
            }
            $plan->update(['status' => $novel->execution_count >= $novel->max_execution_count ? 'paused' : 'error', 'stop_reason' => 'queue_interrupted']);
            $novel->update(['status' => $novel->execution_count >= $novel->max_execution_count ? NovelStatus::Paused : NovelStatus::Error]);
        });
    }

    /** 显式投递并捕获回执不确定性，只能标记尚未被消费者领用的同令牌计划。 */
    private function dispatch(int $planId, string $token): void
    {
        // 自动生产正在推进本书时由它的编排器执行大纲批次，不另派任务；自动生产已结束或停下时，作者手动继续或生成下一单元要自己投递。
        if (ProductionRun::where('novel_id', NovelOutlinePlan::findOrFail($planId)->novel_id)->whereIn('status', ProductionRun::DRIVING_STATUSES)->exists()) {
            return;
        }

        try {
            Bus::dispatch(new RunOutlineBatchJob($planId, $token, MasterOutline::frozen(NovelOutlinePlan::findOrFail($planId)->config)));
        } catch (Throwable $exception) {
            $reference = NovelOutlinePlan::query()->findOrFail($planId);
            DB::transaction(function () use ($reference, $token): void {
                $novel = Novel::query()->lockForUpdate()->findOrFail($reference->novel_id);
                $plan = NovelOutlinePlan::query()->lockForUpdate()->findOrFail($reference->id);
                if ($plan->invocation_id === $token && $plan->status === 'pending') {
                    $plan->update(['status' => 'error', 'stop_reason' => 'dispatch_unconfirmed']);
                    $novel->update(['status' => NovelStatus::Error]);
                }
            });
            Log::warning('大纲投递未确认', ['plan_id' => $planId, 'error_category' => class_basename($exception)]);
        }
    }

    /** 校验同书来源、确认摘要及无正式剧情边界。 */
    private function validConfirmation(Novel $novel, NovelSettingConfirmation $confirmation, bool $rolling = false): void
    {
        // 按卷滚动的计划在写作期间继续生成后面几卷，此时已有正式章节是正常的。
        if ($novel->generation_mode !== GenerationMode::SettingReal || $confirmation->novel_id !== $novel->id || ! $confirmation->hasValidHash()
            || (! $rolling && ($novel->chapters_done !== 0 || $novel->state_version !== 0 || $novel->chapters()->exists()))) {
            $this->reject('确认版本不属于该小说、内容已变化，或小说已有正式剧情。');
        }
        $source = (new ConfirmSettingService)->source($novel);
        if ($source->id !== $confirmation->source_stage_id || ! hash_equals($confirmation->source_hash, (new ConfirmSettingService)->sourceHash($source))) {
            $this->reject('确认版本的来源设定已变化。');
        }
    }

    /** 留下操作人、上限变化及原因，不把 CLI 操作伪装成后台用户确认。
     * @return array<string, mixed>
     */
    private function control(string $action, ?int $authorId, int $oldLimit, int $newLimit, string $reason): array
    {
        return ['action' => $action, 'author_id' => $authorId, 'source' => $authorId === null ? 'cli' : 'web', 'old_limit' => $oldLimit, 'new_limit' => $newLimit, 'reason' => $reason, 'at' => now()->toIso8601String()];
    }

    /** 业务拒绝通过验证错误返回，避免暴露数据库或供应商异常。 */
    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['outline' => $message]);
    }

    /** 投递和模型调用不能被外层事务包裹。 */
    private function outsideTransaction(): void
    {
        if (DB::transactionLevel() !== 0) {
            $this->reject('请在数据库事务之外执行大纲操作。');
        }
    }
}
