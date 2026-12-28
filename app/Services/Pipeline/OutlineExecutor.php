<?php

namespace App\Services\Pipeline;

use App\Enums\GenerationMode;
use App\Enums\Stage;
use App\Models\CostLog;
use App\Models\Novel;
use App\Models\NovelOutlineChapter;
use App\Models\NovelStage;
use App\Services\Ai\AiGenerationException;
use App\Services\Ai\AiTextGenerationService;
use App\Services\Ai\TextRequestOptions;
use InvalidArgumentException;
use Throwable;

/** 只执行一次真实大纲请求，输出是候选，不能代表作者批准或正式状态。 */
final class OutlineExecutor implements StageExecutorInterface
{
    /** 复用既有先记账后请求的统一调用入口。 */
    public function __construct(private AiTextGenerationService $ai) {}

    /** 使用领用时冻结的输入，先保留响应和用量，再做严格结构校验。 */
    public function execute(Novel $novel, NovelStage $stage): StageResult
    {
        if ($novel->generation_mode !== GenerationMode::SettingReal || $stage->stage !== Stage::Outline || $stage->novel_id !== $novel->id || data_get($stage->input, 'simulation') !== false || data_get($stage->input, 'pipeline.version') !== OutlineSchema::VERSION) {
            throw new InvalidArgumentException('真实大纲执行器不能接管其他阶段或模拟小说');
        }
        $log = null;
        try {
            // 同一阶段已有调用证据时拒绝重发；重试必须创建新的阶段尝试。
            if (CostLog::query()->where('novel_stage_id', $stage->id)->exists()) {
                throw new InvalidArgumentException('本阶段已有调用记录，不能重复发送');
            }
            $config = $stage->input['generation_config'];
            $range = $stage->input['range'];
            // 全书大纲：总纲与分卷单独一次请求。
            if (($stage->input['mode'] ?? null) === 'master') {
                return $this->master($novel, $stage, $config, $range['total']);
            }
            // 细卷纲：进入一卷前为它划分单元。
            if (($stage->input['mode'] ?? null) === 'volume_detail') {
                return $this->volumeDetail($novel, $stage, $config);
            }
            // 有全书大纲的计划，章节批次不再输出全书走向。
            $withRoadmap = $range['start'] === 1 && ! MasterOutline::frozen($config);
            $options = TextRequestOptions::outline($config['temperature'], $range['start'], $range['end'], $range['total'], $config['timeout_seconds'] ?? 60);
            if (($config['max_output_tokens'] ?? null) !== $options->maxOutputTokens || ($config['timeout_seconds'] ?? null) !== $options->timeoutSeconds || ($config['schema_version'] ?? null) !== OutlineSchema::VERSION || ($config['prompt_version'] ?? null) !== 'b03-outline-prompt-v1') {
                throw new InvalidArgumentException('冻结的请求配置与当前大纲版本不一致');
            }
            // 冻结了爽点节奏的计划：结构与指令带节奏字段，前批的节奏提醒随输入交给本批。
            $rhythm = OutlineRhythm::frozen($config);
            $options = $options->withOutlineRhythm($rhythm);
            // 设定带故事根基时：每批按主线目标阶梯安排，本批包含前三章时另按开篇交代清单安排前三章。
            $options = $options->withStoryFoundation(isset($stage->input['confirmed_setting']['opening_brief']));
            // 设定里有主角优势卡、且计划冻结了这个标记：本章碰到的手艺、人和事都标上，同一项后文还可以再用。
            $edges = ProtagonistAdvantage::frozen($config) ? ProtagonistAdvantage::edges($stage->input['confirmed_setting'] ?? []) : [];
            $options = $options->withProtagonistAdvantage($edges !== [], $edges);
            // 确认设定里有社会秩序时：章纲按职权边界与时代常理安排。
            $options = $options->withSocialOrder(SocialOrder::present($stage->input['confirmed_setting'] ?? null));
            // 冻结了自动登记伏笔的计划：首批另列长程伏笔。
            $foreshadows = OutlineForeshadows::frozen($config) && $withRoadmap;
            $options = $options->withOutlineForeshadows($foreshadows);
            // 冻结了多线编排的计划：首批定义线索，后续批次沿用首批线索。
            $threads = OutlineThreads::frozen($config) ? ['threads' => $withRoadmap ? null : ($stage->input['roadmap']['threads'] ?? null), 'protagonist' => OutlineThreads::protagonist($stage->input['confirmed_setting'] ?? [])] : null;
            $options = $options->withOutlineThreads($threads !== null);
            // 冻结了推进点口径第二版的计划：变化类型多两种，核对方式按读者感受写。
            $readerPoints = ($config['reader_points'] ?? null) === OutlineSchema::READER_POINTS;
            $options = $options->withReaderPoints($readerPoints)->withVolumePlan(isset($stage->input['volume_plan']), $withRoadmap, MasterOutline::units($config))->withUnitReview(isset($stage->input['unit_review']));
            $prefix = isset($stage->input['unit_review']) ? PlanReview::outlinePromptPrefix() : '';
            $prompt = $prefix.'请按范围生成大纲候选。冻结输入 JSON：'.PlanningJson::encode(collect($stage->input)->only(['novel', 'confirmed_setting', 'decisions', 'range', 'roadmap', 'previous_chapters', 'handoff', 'rhythm_feedback', 'thread_feedback', 'author_arcs', 'volume_plan', 'unit_review', 'advantage_history'])->all());
            $log = $this->ai->generate($prompt, 'real', $config['model'], $novel->id, $stage->id, $config['prompt_version'], $options);
            $batch = OutlineSchema::parse($log->response_text, $range['start'], $range['end'], $range['total'], $rhythm, $foreshadows, $threads, $readerPoints, $withRoadmap, $edges);
            if ($edges !== []) {
                $already = [];
                foreach (is_array($stage->input['advantage_history'] ?? null) ? $stage->input['advantage_history'] : [] as $row) {
                    if (is_array($row) && is_numeric($row['chapter_number'] ?? null)) {
                        $already[(int) $row['chapter_number']] = $row['advantage_uses'] ?? [];
                    }
                }
                $problems = ProtagonistAdvantage::assignmentProblems($edges, $already, $batch['chapters'], $range['total'] - $range['end']);
                if ($problems !== []) {
                    throw new InvalidArgumentException('主角优势：'.implode('；', $problems));
                }
            }
            // 节奏只记录提醒，不让本批失败。
            $issues = $rhythm === null ? [] : ['rhythm_issues' => OutlineRhythm::issues([...($stage->input['previous_chapters'] ?? []), ...$batch['chapters']], $range['start'])];
            // 首批另查全书走向的转折间隔，同样只记提醒。
            if ($rhythm !== null && $withRoadmap && isset($batch['roadmap'])) {
                $issues['rhythm_issues'] = [...OutlineRhythm::turningPointIssues($batch['roadmap'], $range['total']), ...$issues['rhythm_issues']];
            }
            // 按卷滚动的批次写到弧末或卷末时，查弧有没有大兑现、卷末几章有没有中兑现以上，同样只记提醒。
            if ($rhythm !== null && isset($stage->input['volume_plan']['current_volume'])) {
                $issues['volume_issues'] = VolumeMilestones::outlineIssues([...self::volumeChapters($stage), ...$batch['chapters']], $stage->input['volume_plan'], $range['start'], $range['end']);
            }
            // 多线编排同样只记提醒。
            if ($threads !== null) {
                $issues['thread_issues'] = OutlineThreads::issues([...($stage->input['previous_chapters'] ?? []), ...$batch['chapters']], $threads['threads'] ?? $batch['roadmap']['threads'], $range['start'], $threads['protagonist'], $stage->input['author_arcs'] ?? []);
            }

            return StageResult::completed([
                'schema_version' => OutlineSchema::VERSION, 'candidate_status' => 'candidate',
                ...$batch, ...$issues, 'cost_log_id' => $log->id,
            ], self::cost($log));
        } catch (AiGenerationException $exception) {
            $log = $exception->costLogId === null ? null : CostLog::query()->find($exception->costLogId);

            return StageResult::failed($exception->getMessage(), [
                'schema_version' => OutlineSchema::VERSION, 'cost_log_id' => $log?->id,
                'error_category' => $exception->category, 'outcome' => $exception->status,
            ], self::cost($log));
        } catch (Throwable $exception) {
            // 保存失败可能发生在供应商已经响应之后，不能把未知结果当作可安全重发。
            $log ??= CostLog::query()->where('novel_stage_id', $stage->id)->latest('id')->first();
            $schemaFailure = $exception instanceof InvalidArgumentException && $log?->status === 'succeeded';
            $advantageFailure = $schemaFailure && str_starts_with($exception->getMessage(), '主角优势');

            return StageResult::failed($advantageFailure ? $exception->getMessage() : ($schemaFailure ? '大纲响应未通过结构校验，原始响应及费用证据已保留。' : '大纲执行结果无法确认，请检查调用记录；未自动重发。'), [
                'schema_version' => OutlineSchema::VERSION, 'cost_log_id' => $log?->id,
                'error_category' => $schemaFailure ? 'invalid_outline_schema' : 'outline_execution',
                'outcome' => $schemaFailure ? 'failed' : 'unknown',
            ], self::cost($log));
        }
    }

    /** 全书大纲：一次请求得到总纲与分卷；分卷整理后交给结算存为卷弧规划，转折间隔照常记提醒。
     * @param  array<string, mixed>  $config
     */
    private function master(Novel $novel, NovelStage $stage, array $config, int $total): StageResult
    {
        $threads = OutlineThreads::frozen($config);
        $foreshadows = OutlineForeshadows::frozen($config);
        $units = MasterOutline::units($config);
        // 两段生成：全书大纲只写总纲和粗卷纲。
        $coarse = MasterOutline::detail($config);
        $options = TextRequestOptions::masterOutline($config['temperature'], $total, $threads, $foreshadows, $this->timeout($config), units: $units, coarse: $coarse)->withSocialOrder(SocialOrder::present($stage->input['confirmed_setting'] ?? null));
        $prompt = '请规划全书总纲与分卷。冻结输入 JSON：'.PlanningJson::encode(collect($stage->input)->only(['novel', 'confirmed_setting', 'decisions'])->all());
        // 按步骤选模型：计划冻结了单独的全书大纲模型时用它。
        $log = $this->ai->generate($prompt, 'real', $config['master_model'] ?? $config['model'], $novel->id, $stage->id, MasterOutline::VERSION, $options);
        $parsed = MasterOutline::parse($log->response_text, $total, $threads, $foreshadows, $units, $coarse);
        $turning = OutlineRhythm::frozen($config) === null ? [] : OutlineRhythm::turningPointIssues($parsed['roadmap'], $total);
        // 新书把过长的宏观目标间隔当成失败：不保存这版分卷。旧计划仍只记提醒。
        if (($config['macro_goal_block'] ?? null) === OutlineRhythm::MACRO_BLOCK && $turning !== []) {
            return StageResult::failed('宏观目标间隔过长，全书大纲未通过：'.implode('；', $turning), [
                'schema_version' => MasterOutline::VERSION, 'rhythm_issues' => $turning, 'cost_log_id' => $log->id,
                'error_category' => 'macro_goal_gap', 'outcome' => 'failed',
            ], self::cost($log));
        }

        return StageResult::completed(['schema_version' => MasterOutline::VERSION, 'candidate_status' => 'candidate', 'chapters' => [], 'handoff' => null, ...$parsed,
            ...(OutlineRhythm::frozen($config) === null ? [] : ['rhythm_issues' => $turning]),
            // 按单元滚动：单元章数不在建议区间时记分卷提醒。
            ...($units && ! $coarse ? ['volume_issues' => MasterOutline::unitIssues($parsed['volumes'])] : []), 'cost_log_id' => $log->id], self::cost($log));
    }

    /** 细卷纲：一次请求为一卷划分单元；整理后交给结算存进卷弧规划，单元章数不在建议区间时记分卷提醒。
     * @param  array<string, mixed>  $config
     */
    private function volumeDetail(Novel $novel, NovelStage $stage, array $config): StageResult
    {
        $threads = OutlineThreads::frozen($config);
        $volume = $stage->input['volume_detail']['volume'];
        $options = TextRequestOptions::volumeDetail($config['temperature'], $volume, $threads, $this->timeout($config))->withSocialOrder(SocialOrder::present($stage->input['confirmed_setting'] ?? null));
        $prompt = '请为这一卷划分剧情单元。冻结输入 JSON：'.PlanningJson::encode(collect($stage->input)->only(['novel', 'confirmed_setting', 'decisions', 'roadmap', 'handoff', 'previous_chapters', 'volume_detail'])->all());
        $log = $this->ai->generate($prompt, 'real', $config['master_model'] ?? $config['model'], $novel->id, $stage->id, MasterOutline::DETAIL_VERSION, $options);
        $units = MasterOutline::parseVolumeDetail($log->response_text, $volume, $threads);
        $number = (int) $stage->input['volume_detail']['volume_number'];

        return StageResult::completed(['schema_version' => MasterOutline::DETAIL_VERSION, 'candidate_status' => 'candidate', 'chapters' => [], 'handoff' => $stage->input['handoff'] ?? null,
            'volume_units' => $units, 'volume_issues' => MasterOutline::unitIssues(array_fill(0, $number - 1, ['title' => '', 'arcs' => []]) + [$number - 1 => [...$volume, 'arcs' => $units]]),
            'cost_log_id' => $log->id], self::cost($log));
    }

    /** 本卷在本批之前已生成的章纲，用来判断跨批的弧有没有大兑现。
     * @return list<array<string, mixed>>
     */
    private static function volumeChapters(NovelStage $stage): array
    {
        return NovelOutlineChapter::query()->where('outline_plan_id', $stage->input['outline_plan_id'])
            ->whereBetween('chapter_number', [(int) $stage->input['volume_plan']['current_volume']['start'], (int) $stage->input['range']['start'] - 1])
            ->orderBy('chapter_number')->get(['chapter_number', 'rhythm'])->map(fn (NovelOutlineChapter $chapter): array => $chapter->only(['chapter_number', 'rhythm']))->all();
    }

    /** 本批冻结的等待时间。旧计划的60秒、180秒仍然有效，新的长等待是300秒。
     * @param  array<string, mixed>  $config
     */
    private function timeout(array $config): int
    {
        $timeout = (int) ($config['timeout_seconds'] ?? 60);

        return in_array($timeout, [60, 180, TextRequestOptions::EXTENDED_TIMEOUT_SECONDS], true) ? $timeout : 60;
    }

    /** 将持久化计费可信度带回阶段，不把真实未知金额改为模拟零费用。
     * @return array{billing_status: string, currency: ?string, estimated_cost: ?string, actual_cost: ?string}|null
     */
    private static function cost(?CostLog $log): ?array
    {
        return $log === null ? null : $log->only(['billing_status', 'currency', 'estimated_cost', 'actual_cost']);
    }
}
