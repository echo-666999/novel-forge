<?php

namespace App\Services\Pipeline;

use App\Enums\NovelStatus;
use App\Enums\ProductionFailure;
use App\Jobs\PrepareChapterSubmissionJob;
use App\Models\Chapter;
use App\Models\ChapterEventExtraction;
use App\Models\ChapterGenerationRun;
use App\Models\ChapterOpenItemExtraction;
use App\Models\ChapterProgressionCheck;
use App\Models\ChapterReview;
use App\Models\ChapterSubmissionRun;
use App\Models\ChapterSubmissionValidation;
use App\Models\ChapterVersion;
use App\Models\CostLog;
use App\Models\Novel;
use App\Models\NovelSettingConfirmation;
use App\Models\NovelStage;
use App\Models\StoryEntity;
use App\Models\StoryStateProjection;
use App\Models\User;
use App\Services\Ai\AiGenerationException;
use App\Services\Ai\AiTextGenerationService;
use App\Services\Ai\ModelProfiles;
use App\Services\Ai\TextRequestOptions;
use App\Settings\GeneralSettings;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/** 有限提交准备：评审和提取各一次，不续写、不替代作者批准。 */
final class ChapterSubmissionService
{
    /** 每轮明确授权最多两次请求；只有显式指定失败前驱才建立不可变后继。 */
    /** 失败准备的作者可读原因：步骤、停止原因与具体说明。具体说明优先取失败时的记录；
     * 早于记录功能的失败按已保存的模型响应重新校验得出，不发送请求，也不改写任何记录。
     */
    public function failureReason(ChapterSubmissionRun $run): ?string
    {
        if ($run->status !== 'failed' || $run->stop_reason === null) {
            return null;
        }
        $step = match ($run->step) {
            'review' => '独立评审', 'extract' => '事件提取', 'ledger' => '待核台账', default => '提交准备',
        };
        $detail = $this->failureDetail($run);

        return $step.'失败：'.ProductionFailure::detailLabel($run->stop_reason).($detail === null ? '' : '——'.$detail);
    }

    /** 失败的具体说明：优先取失败时的记录，没有记录时按已保存响应重新校验。 */
    private function failureDetail(ChapterSubmissionRun $run): ?string
    {
        $recorded = collect($run->control_history ?? [])->last(fn (array $entry): bool => ($entry['action'] ?? null) === 'step_failed');

        // 旧失败记录未保存具体原因时，按已保存的响应重放当前校验补出原因。
        return ($recorded['detail'] ?? null) ?? $this->replayedDetail($run);
    }

    /** 按失败步骤保存的成功响应重新执行同一本地校验，取出具体原因；找不到响应或校验未报出具体原因时返回 null。 */
    private function replayedDetail(ChapterSubmissionRun $run): ?string
    {
        if (! in_array($run->step, ['review', 'extract', 'ledger'], true)) {
            return null;
        }
        $log = CostLog::where('novel_id', $run->novel_id)->where('route_version', 'like', 'submission-%-'.$run->step.'-%')->where('status', 'succeeded')
            ->whereBetween('created_at', [$run->created_at, $run->updated_at])->latest('id')->first();
        if ($log === null) {
            return null;
        }
        $body = ChapterVersion::findOrFail($run->version_id)->body;
        try {
            $data = ContentSchema::decode($log->response_text);
            match ($run->step) {
                'review' => SubmissionContract::review($data, $body, ReviewTiers::frozen($run)),
                'ledger' => app(SubmissionValidator::class)->normalizeOpenItems($data, $body),
                default => self::repairedExtraction($run, app(SubmissionValidator::class)->normalize($data, $body, $run->snapshot['state'], SubmissionValidator::repairsCategories($run))),
            };
        } catch (SubmissionRejection $exception) {
            return $exception->detail;
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /** 已付费的提取只因段落编号写法无效而失败时，按当前规则重放该响应并继续提交。不发送提取请求。
     * 编号仍对不上、已有后继运行，或正文与冻结来源已变时，原运行保持失败。
     */
    public function adoptSavedExtraction(int $id): ChapterSubmissionRun
    {
        if (DB::transactionLevel() !== 0) {
            throw new InvalidArgumentException('OUTER_TRANSACTION');
        }
        $run = ChapterSubmissionRun::findOrFail($id);
        $log = $this->savedExtractLog($run);
        $result = self::repairedExtraction($run, app(SubmissionValidator::class)->normalize(
            ContentSchema::decode($log->response_text), $run->version->body, $run->snapshot['state'], SubmissionValidator::repairsCategories($run)));
        $continue = DB::transaction(function () use ($id, $log, $result): ?string {
            $reference = ChapterSubmissionRun::findOrFail($id);
            Novel::lockForUpdate()->findOrFail($reference->novel_id);
            $run = ChapterSubmissionRun::lockForUpdate()->findOrFail($id);
            $freshLog = CostLog::find($log->id);
            if ($run->status !== 'failed' || $run->stop_reason !== 'EVIDENCE_INVALID' || $run->step !== 'extract'
                || ChapterEventExtraction::where('submission_run_id', $run->id)->exists()
                || ChapterSubmissionRun::where('chapter_id', $run->chapter_id)->where('id', '>', $run->id)->exists()
                || $freshLog === null || $freshLog->status !== 'succeeded' || $freshLog->novel_id !== $run->novel_id
                || ($freshLog->request_parameters['submission_run_id'] ?? null) !== $run->id
                || ($freshLog->request_parameters['purpose'] ?? null) !== 'extract'
                || ($freshLog->request_parameters['body_hash'] ?? null) !== $run->body_hash
                || $freshLog->response_text !== $log->response_text) {
                throw new InvalidArgumentException('SAVED_EXTRACTION_UNAVAILABLE');
            }
            $this->assertCurrent($run);
            $normalized = self::repairedExtraction($run, app(SubmissionValidator::class)->normalize(
                ContentSchema::decode($freshLog->response_text), $run->version->body, $run->snapshot['state'], SubmissionValidator::repairsCategories($run)));
            if (PlanningJson::hash($normalized) !== PlanningJson::hash($result)) {
                throw new InvalidArgumentException('ARTIFACT_RESPONSE_CHANGED');
            }
            $extraction = ChapterEventExtraction::create(['submission_run_id' => $run->id, 'novel_id' => $run->novel_id, 'chapter_id' => $run->chapter_id, 'version_id' => $run->version_id,
                'body_hash' => $run->body_hash, 'verdict' => 'extracted', 'result' => $normalized, 'result_hash' => PlanningJson::hash($normalized), 'cost_log_id' => $freshLog->id, 'created_at' => now()]);
            $history = [...($run->control_history ?? []), ['action' => 'adopt_saved_extract', 'step' => 'extract', 'cost_log_id' => $freshLog->id, 'at' => now()->toIso8601String()]];
            if (self::hasLedgerStep($run)) {
                $run->update(['status' => 'pending', 'step' => 'ledger', 'stop_reason' => null, 'invocation_id' => (string) Str::uuid7(), 'control_history' => $history]);

                return 'ledger';
            }
            $validation = $this->validateArtifacts($run, $extraction, []);
            $run->update(['status' => match ($validation->verdict) {
                'pass' => 'ready', 'requires_approval' => 'awaiting_approval', default => 'failed',
            }, 'stop_reason' => $validation->verdict === 'blocked' ? 'EVENT_VALIDATION_BLOCKED' : $validation->verdict, 'control_history' => $history]);

            return null;
        });
        $run = ChapterSubmissionRun::findOrFail($id);
        if ($continue === 'ledger') {
            $this->dispatch($run);
        } else {
            $this->autoCommit($run);
        }

        return $run->refresh();
    }

    /** 失败记录指向的、尚未被新请求替换的成功提取响应。 */
    private function savedExtractLog(ChapterSubmissionRun $run): CostLog
    {
        $entry = collect($run->control_history ?? [])->last(fn (array $item): bool => ($item['action'] ?? null) === 'step_failed' && ($item['step'] ?? null) === 'extract' && ($item['stop_reason'] ?? null) === 'EVIDENCE_INVALID');
        $log = CostLog::find(is_array($entry) ? ($entry['cost_log_id'] ?? 0) : 0);
        if ($log === null || $log->status !== 'succeeded' || ! is_string($log->response_text) || $log->response_text === '') {
            throw new InvalidArgumentException('SAVED_EXTRACTION_UNAVAILABLE');
        }

        return $log;
    }

    /**
     * @param  array{reason: string}|null  $autoCommit  作者一并授权的正式提交：评审通过且没有待批准的新实体时自动提交。
     */
    public function prepare(int $versionId, User $operator, int $expectedState, string $reason, ?int $executionLimit = null, bool $dispatch = true, ?int $retryOf = null, ?string $modelOverride = null, ?array $autoCommit = null): ChapterSubmissionRun
    {
        if ($autoCommit !== null) {
            ContentSchema::text($autoCommit['reason'] ?? null);
        }
        if (DB::transactionLevel() !== 0) {
            throw new InvalidArgumentException('OUTER_TRANSACTION');
        }
        ContentSchema::text($reason);
        if ($expectedState < 0) {
            throw new InvalidArgumentException('STATE_INVALID');
        }
        $version = ChapterVersion::findOrFail($versionId);
        [$run, $created] = DB::transaction(function () use ($version, $operator, $expectedState, $reason, $executionLimit, $retryOf, $modelOverride, $autoCommit): array {
            $novel = Novel::lockForUpdate()->findOrFail($version->chapter->novel_id);
            $predecessor = null;
            if ($retryOf !== null) {
                $predecessor = ChapterSubmissionRun::lockForUpdate()->findOrFail($retryOf);
                if ($predecessor->version_id !== $version->id || $predecessor->expected_state_version !== $expectedState
                    || ! app(BookAuthorship::class)->allows($version->chapter->novel_id, $operator, $predecessor->config['operator_id']) || $predecessor->status !== 'failed') {
                    throw new InvalidArgumentException('RETRY_SOURCE_INVALID');
                }
                if ($executionLimit === null) {
                    throw new InvalidArgumentException('EXECUTION_LIMIT_CONFIRMATION_REQUIRED');
                }
            }
            $existingQuery = ChapterSubmissionRun::where('version_id', $version->id)->where('expected_state_version', $expectedState);
            $existing = $retryOf === null ? $existingQuery->where('attempt', 1)->first() : $existingQuery->where('predecessor_id', $retryOf)->first();
            if ($existing !== null) {
                if (! app(BookAuthorship::class)->allows($version->chapter->novel_id, $operator, $existing->config['operator_id'])) {
                    throw new InvalidArgumentException('AUTHOR_MISMATCH');
                }

                return [$existing, false];
            }
            $bodyRun = $this->acceptedBodyRun($version);
            app(ContentGenerationService::class)->assertSourcesAllowingManualPriorEdits($bodyRun);
            $confirmation = NovelSettingConfirmation::findOrFail($bodyRun->snapshot['confirmation_id']);
            if (! app(BookAuthorship::class)->allows($version->chapter->novel_id, $operator, $confirmation->confirmed_by)) {
                throw new InvalidArgumentException('本书由账号「'.app(BookAuthorship::class)->requiredAccountName($version->chapter->novel_id, $confirmation->confirmed_by).'」负责，只能由该账号正式提交，请换用该账号登录，或在小说页接管本书');
            }
            if ($bodyRun->stop_reason !== 'b04_accepted') {
                throw new InvalidArgumentException('AUTHOR_OR_CONTENT_NOT_READY');
            }
            foreach ($confirmation->setting['characters'] as $character) {
                $definition = ['name' => $character['name'], 'type' => 'character', 'aliases' => [], 'description' => $character];
                $entity = StoryEntity::where('novel_id', $novel->id)->where('type', 'character')->where('normalized_name', SubmissionValidator::name($character['name']))->first();
                if ($entity === null) {
                    StoryEntity::create(['novel_id' => $novel->id, 'type' => 'character', 'name' => $character['name'], 'normalized_name' => SubmissionValidator::name($character['name']),
                        'aliases' => [], 'definition' => $definition, 'definition_hash' => PlanningJson::hash($definition),
                        'origin' => ['kind' => 'confirmed_setting', 'confirmation_id' => $confirmation->id, 'confirmation_hash' => $confirmation->content_hash],
                        'approved_by' => $confirmation->confirmed_by, 'approved_at' => $confirmation->confirmed_at]);
                } elseif ($entity->definition_hash !== PlanningJson::hash($definition)) {
                    throw new InvalidArgumentException('ENTITY_DEFINITION_CHANGED');
                }
            }
            $snapshot = $this->source($version, $expectedState);
            // 后继只替换请求契约，不能借重试切换正文、实体目录或前序故事状态。
            if ($predecessor !== null && (PlanningJson::hash([$predecessor->snapshot, $predecessor->config]) !== $predecessor->input_hash
                || PlanningJson::hash($snapshot) !== PlanningJson::hash($predecessor->snapshot))) {
                throw new InvalidArgumentException('RETRY_SOURCE_STALE');
            }
            $settings = app(GeneralSettings::class);
            // 显式单次模型选择冻结到运行，不改全局设置及前驱记录。
            // 没指定本次模型时按本书的检查与评审模型。
            $model = $modelOverride === null ? StageModels::model($novel->generation_config, 'review') : trim($modelOverride);
            if ($model === '' || strlen($model) > 128) {
                throw new InvalidArgumentException('MODEL_INVALID');
            }
            // 冻结了待核台账的正文：台账单独请求，准备多一步、多一次请求。
            $ledger = array_key_exists('open_items', $snapshot['content_sources']);
            $requestLimit = $ledger ? 3 : 2;
            $limit = $executionLimit ?? $novel->max_execution_count;
            if ($limit < $novel->max_execution_count || $limit < $novel->execution_count + $requestLimit || $limit > 2147483647) {
                throw new InvalidArgumentException('EXECUTION_LIMIT_CONFIRMATION_REQUIRED');
            }
            $config = ['version' => SubmissionContract::VERSION, 'model' => $model, 'temperature' => 0, 'request_limit' => $requestLimit,
                'operator_id' => $operator->id, 'reason' => $reason, 'protocol' => array_map(fn (string $step): string => hash('sha256', SubmissionContract::instructions($step)), array_combine(self::steps($ledger), self::steps($ledger)))];
            if ($ledger) {
                $config['open_item_step'] = true;
            }
            // 评审分级随本书严格度冻结，之后修改严格度只影响新的准备运行。
            if (($tier = ReviewTiers::config($novel)) !== null) {
                $config['review_tier'] = $tier;
                // 宽松与标准书同时冻结提取纠正：人物陈述被标成客观确认时改记为人物所信，不整章拦下。
                $config['extraction_repair'] = SubmissionValidator::CATEGORY_REPAIR;
                // 重复报埋设的伏笔改记为强化，同样只在宽松与标准书上冻结。
                $config['foreshadow_repair'] = SubmissionValidator::FORESHADOW_REPAIR;
            }
            // 评审推理强度来自模型配置并冻结在本次准备中，避免将文本提示直接复制成阻塞结论。
            $reasoning = ModelProfiles::profile($model)['review_reasoning'];
            if ($reasoning !== null) {
                $config['review_reasoning_effort'] = $reasoning;
            }
            // 一键提交时冻结作者的提交授权与幂等键，评审与提取完成后由程序按同一授权提交。
            if ($autoCommit !== null) {
                $config['auto_commit'] = ['operator_id' => $operator->id, 'reason' => $autoCommit['reason'], 'idempotency_key' => (string) Str::uuid7(), 'at' => now()->toIso8601String()];
            }
            if ($predecessor !== null) {
                $config['predecessor'] = ['id' => $predecessor->id, 'input_hash' => $predecessor->input_hash, 'stop_reason' => $predecessor->stop_reason];
                $config['repair_feedback'] = $this->repairFeedback($predecessor);
            }
            $run = ChapterSubmissionRun::create(['novel_id' => $novel->id, 'chapter_id' => $version->chapter_id, 'version_id' => $version->id, 'body_hash' => $version->body_hash,
                'attempt' => ($predecessor?->attempt ?? 0) + 1, 'predecessor_id' => $retryOf,
                'expected_state_version' => $expectedState, 'snapshot' => $snapshot, 'config' => $config, 'input_hash' => PlanningJson::hash([$snapshot, $config]),
                'status' => 'pending', 'step' => 'review', 'invocation_id' => (string) Str::uuid7(), 'requests_used' => 0, 'request_limit' => $requestLimit,
                'control_history' => [['action' => 'authorize_preparation', 'operator_id' => $operator->id, 'reason' => $reason, 'request_limit' => $requestLimit,
                    'old_execution_limit' => $novel->max_execution_count, 'new_execution_limit' => $limit, 'at' => now()->toIso8601String()]]]);
            $novel->update(['max_execution_count' => $limit]);

            return [$run, true];
        });
        if ($created && $dispatch) {
            $this->dispatch($run);
        }

        return $run->refresh();
    }

    /** 当前批准实体目录按稳定编号排序，并校验定义未被绕过模型直接覆盖。
     * @return array<string, array<string, mixed>>
     */
    public function catalog(int $novelId): array
    {
        $catalog = [];
        $number = Novel::findOrFail($novelId)->chapters_done + 1;
        foreach (StoryEntity::where('novel_id', $novelId)->orderBy('id')->get() as $entity) {
            if ($entity->definition_hash !== PlanningJson::hash($entity->definition) || $entity->normalized_name !== SubmissionValidator::name($entity->name) || $entity->name !== $entity->definition['name'] || $entity->type !== $entity->definition['type']
                || PlanningJson::hash($entity->aliases) !== PlanningJson::hash($entity->definition['aliases'])) {
                throw new InvalidArgumentException('ENTITY_DEFINITION_CHANGED');
            }
            // 新实体审批版本供当前准备使用；已有冻结快照仍保留原定义与摘要。
            $effective = app(EntityDefinitions::class)->effective($entity, $number);
            $catalog['entity-'.$entity->id] = ['id' => $entity->id, 'name' => $entity->name, 'type' => $entity->type, 'aliases' => $effective['aliases'],
                'definition' => $effective, 'definition_hash' => PlanningJson::hash($effective), 'origin' => $entity->origin, 'approved_by' => $entity->approved_by, 'approved_at' => $entity->approved_at->toIso8601String()];
        }
        ksort($catalog, SORT_STRING);

        return $catalog;
    }

    /** 来源包含正文、规划、推进、实体及前序状态，不包含可变消费计数。
     * @return array<string, mixed>
     */
    public function source(ChapterVersion $version, int $expectedState): array
    {
        $version->refresh();
        $chapter = $version->chapter->fresh();
        $novel = $chapter->novel->fresh();
        $bodyRun = $this->acceptedBodyRun($version);
        if ($novel->status !== NovelStatus::Paused) {
            throw new InvalidArgumentException('NOVEL_NOT_PAUSED');
        }
        // 预期状态与活动基线链中上一章提交比较；状态序号全书单调，不再等于章号。
        if (! app(CanonicalBaselines::class)->writable($novel, $chapter->number) || app(CanonicalBaselines::class)->activeStateBefore($novel, $chapter->number) !== $expectedState) {
            throw new InvalidArgumentException('STALE_STATE');
        }
        if ($chapter->current_candidate_version_id !== $version->id || $chapter->formal_version_id !== null || $bodyRun->stop_reason !== 'b04_accepted') {
            throw new InvalidArgumentException('CONTENT_STALE');
        }
        app(ContentGenerationService::class)->assertSourcesAllowingManualPriorEdits($bodyRun);
        if (($chapter->progression_result['version_id'] ?? null) !== $version->id || ($chapter->progression_result['verdict'] ?? null) !== 'pass'
            || hash('sha256', $version->body) !== $version->body_hash || ContentSchema::count($version->body) !== $version->character_count) {
            throw new InvalidArgumentException('CONTENT_STALE');
        }
        $projection = $expectedState === 0 ? null : StoryStateProjection::where('novel_id', $novel->id)->where('state_version', $expectedState)->first();
        if ($expectedState > 0 && ($projection === null || $projection->state_hash !== PlanningJson::hash($projection->state))) {
            throw new InvalidArgumentException('STATE_PROJECTION_INVALID');
        }

        return ['version_id' => $version->id, 'body_hash' => $version->body_hash, 'body_run_id' => $bodyRun->id, 'body_run_input_hash' => $bodyRun->input_hash,
            'body_plan' => $bodyRun->plan_data ?? $bodyRun->snapshot['source_chapter'], 'content_sources' => app(ContentGenerationService::class)->submissionContentSources($bodyRun),
            'progression_hash' => PlanningJson::hash($chapter->progression_result), 'expected_state_version' => $expectedState,
            'entity_catalog' => $this->catalog($novel->id), 'state' => $projection?->state ?? ['entities' => []], 'state_hash' => $projection?->state_hash ?? PlanningJson::hash(['entities' => []])];
    }

    /** 原文复查不复制版本；仅允许当前检查指向已通过且摘要一致的受控复查运行。 */
    private function acceptedBodyRun(ChapterVersion $version): ChapterGenerationRun
    {
        $original = ChapterGenerationRun::findOrFail($version->run_id);
        if ($original->stop_reason === 'b04_accepted') {
            return $original;
        }
        $check = ChapterProgressionCheck::find($version->chapter->progression_result['check_id'] ?? 0);
        $stage = $check === null ? null : NovelStage::find($check->source_stage_id);
        $recheck = $stage === null ? null : ChapterGenerationRun::find(data_get($stage->input, 'run_id'));
        if ($check?->version_id !== $version->id || $check?->body_hash !== $version->body_hash || $check?->verdict !== 'pass'
            || $recheck?->chapter_id !== $version->chapter_id || $recheck?->source_version_id !== $version->id
            || $recheck?->stop_reason !== 'b04_accepted' || $recheck?->status !== 'completed'
            || data_get($recheck?->config, 'automated_ending_recheck.body_hash') !== $version->body_hash) {
            return $original;
        }
        app(ContentExecutionService::class)->validate($recheck);

        return $recheck;
    }

    /** 每次发送及提交前重验冻结来源，正文或实体改变即失效。 */
    public function assertCurrent(ChapterSubmissionRun $run): void
    {
        $ledger = self::hasLedgerStep($run);
        $expected = $ledger ? 3 : 2;
        if ($run->config['version'] !== SubmissionContract::VERSION || $run->request_limit !== $expected || $run->requests_used > $expected
            || PlanningJson::hash([$run->snapshot, $run->config]) !== $run->input_hash) {
            throw new InvalidArgumentException('SUBMISSION_CONTRACT_CHANGED');
        }
        foreach (self::steps($ledger) as $step) {
            if ($run->config['protocol'][$step] !== hash('sha256', SubmissionContract::instructions($step))) {
                throw new InvalidArgumentException('SUBMISSION_CONTRACT_CHANGED');
            }
        }
        if (PlanningJson::hash($run->snapshot) !== PlanningJson::hash($this->source($run->version, $run->expected_state_version))) {
            throw new InvalidArgumentException('SOURCE_STALE');
        }
    }

    /** 本地结构失败不发送请求；领用提交后才执行外部HTTP。 */
    public function execute(int $id, string $token, bool $dispatchNext = true): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new InvalidArgumentException('OUTER_TRANSACTION');
        }
        $claim = DB::transaction(function () use ($id, $token): ?array {
            $reference = ChapterSubmissionRun::findOrFail($id);
            $novel = Novel::lockForUpdate()->findOrFail($reference->novel_id);
            $run = ChapterSubmissionRun::lockForUpdate()->findOrFail($id);
            if ($run->status !== 'pending' || $run->invocation_id !== $token) {
                return null;
            }
            try {
                $this->assertCurrent($run);
                $issues = SubmissionContract::structuralIssues($run->version->body, $run->snapshot['content_sources']['novel']['chapter_length_policy']);
                if ($issues !== []) {
                    throw new InvalidArgumentException('STRUCTURE_BLOCKED:'.implode(',', $issues));
                }
                if ($run->requests_used >= $run->request_limit || $novel->execution_count >= $novel->max_execution_count) {
                    throw new InvalidArgumentException('REQUEST_BUDGET_EXHAUSTED');
                }
                if (CostLog::where('novel_id', $novel->id)->storyRequests()->where('status', 'pending')->exists()
                    || ChapterSubmissionRun::where('novel_id', $novel->id)->where('status', 'running')->exists()) {
                    throw new InvalidArgumentException('REQUEST_ALREADY_ACTIVE');
                }
            } catch (InvalidArgumentException $exception) {
                $run->update(['status' => 'failed', 'stop_reason' => $exception->getMessage()]);

                return null;
            }
            $run->update(['status' => 'running', 'requests_used' => $run->requests_used + 1]);
            $novel->update(['execution_count' => $novel->execution_count + 1]);

            return [$run, $run->version];
        });
        if ($claim === null) {
            return;
        }
        [$run, $version] = $claim;
        $purpose = $run->step;
        $log = null;
        $result = null;
        $error = null;
        $detail = null;
        try {
            $anchors = ContentSchema::anchors($version->body);
            $context = ['anchors' => $anchors, 'entity_catalog' => $run->snapshot['entity_catalog'], 'run_id' => $run->id, 'version_id' => $version->id, 'body_hash' => $version->body_hash];
            // 本章存在长程伏笔时，提取结构增加伏笔流转字段，编号只能取冻结上下文中的伏笔。
            if ($purpose === 'extract' && ($ids = self::longRangeForeshadowIds($run)) !== []) {
                $context['foreshadow_ids'] = $ids;
            }
            // 冻结了待核台账的运行：评审和提取都读取台账，提取的台账字段只能引用本章待核编号。
            // 冻结了待核台账的运行：评审检查台账约束；台账字段由单独的台账请求输出（早期运行由提取一并输出），编号只能取本章待核目录。
            if (array_key_exists('open_items', $run->snapshot['content_sources'])) {
                $reportsLedger = self::hasLedgerStep($run) ? $purpose === 'ledger' : $purpose === 'extract';
                $context['open_items'] = $purpose === 'review' || $reportsLedger;
                if ($reportsLedger) {
                    $context['open_item_ids'] = OpenItemLedger::pendingIds($run->snapshot['content_sources']['open_items']);
                }
            }
            // 冻结了评审分级的运行：评审结构增加硬伤类别，提示词附加本书严格度。
            if ($purpose === 'review' && ($tier = ReviewTiers::frozen($run)) !== null) {
                $context['review_tier'] = $tier;
            }
            if ($purpose === 'review' && isset($run->config['review_reasoning_effort'])) {
                $context['deepseek_reasoning_effort'] = $run->config['review_reasoning_effort'];
            }
            // 评审与提取继承正文冻结预算，并保留各自提交来源摘要。
            if (isset($run->snapshot['content_sources']['context_policy'])) {
                $context['context_policy'] = $run->snapshot['content_sources']['context_policy'];
                $context['context_source'] = ['submission_run_id' => $run->id, 'input_hash' => $run->input_hash, 'version_id' => $version->id, 'chapter_number' => $run->chapter->number];
            }
            $payload = ['prior_context' => $run->snapshot['content_sources']['prior_context'] ?? null, 'version_id' => $version->id, 'body_hash' => $version->body_hash, 'evidence_catalog' => $anchors, 'word_policy' => $run->snapshot['content_sources']['novel']['chapter_length_policy'],
                // 字数使用与本地硬门禁相同的确定性计数，避免模型按段数估计而误拒合格正文。
                'body_measurement' => ['visible_non_whitespace_characters' => ContentSchema::count($version->body),
                    'method' => 'Unicode可见非空白正文字符，包含标点，不包含标题；字数判断使用此程序实测值，不按段数或Token估算。'],
                'confirmed_setting' => $run->snapshot['content_sources']['confirmed_setting'], 'author_decisions' => $run->snapshot['content_sources']['decisions'],
                'chapter_plan' => $run->snapshot['body_plan'], 'rule_catalog' => ContentQualityContract::rules($run->snapshot['content_sources']),
                'entity_catalog' => $run->snapshot['entity_catalog'], 'prior_state' => $run->snapshot['state'], 'reading_hints' => ContentReadingAudit::inspect($version->body)];
            if (in_array($purpose, ['extract', 'ledger'], true) && isset($run->config['repair_feedback'])) {
                $payload['rejected_extraction'] = $run->config['repair_feedback'];
            }
            // 评审与提取使用同一份章前伏笔输入，旧快照不补写新字段。
            if (array_key_exists('foreshadow_context', $run->snapshot['content_sources'])) {
                $payload['foreshadow_context'] = $run->snapshot['content_sources']['foreshadow_context'];
            }
            if (array_key_exists('open_items', $run->snapshot['content_sources'])) {
                $payload['open_items'] = $run->snapshot['content_sources']['open_items'];
            }
            $log = app(AiTextGenerationService::class)->generate('冻结提交输入：'.PlanningJson::encode($payload), 'real', $run->config['model'], $run->novel_id, null,
                'submission-'.$purpose.'-'.SubmissionContract::VERSION, TextRequestOptions::submission($purpose, $context));
            if (preg_match('/^'.preg_quote($run->config['model'], '/').'(-\d{4}-\d{2}-\d{2})?$/D', $log->model ?? '') !== 1) {
                throw new InvalidArgumentException('MODEL_MISMATCH');
            }
            $data = ContentSchema::decode($log->response_text);
            $result = match ($purpose) {
                'review' => SubmissionContract::review($data, $version->body, ReviewTiers::frozen($run)),
                'ledger' => app(SubmissionValidator::class)->normalizeOpenItems($data, $version->body),
                default => self::repairedExtraction($run, app(SubmissionValidator::class)->normalize($data, $version->body, $run->snapshot['state'], SubmissionValidator::repairsCategories($run))),
            };
        } catch (AiGenerationException $exception) {
            $log = $exception->costLogId === null ? null : CostLog::find($exception->costLogId);
            // 上下文超限发生在请求前、余额不足是供应商402，二者都单独标出，不混为通用供应商失败。
            $error = match (true) {
                in_array($exception->category, ['budget_exhausted', 'budget_price_unknown'], true) => 'BUDGET_EXHAUSTED',
                $exception->category === 'context_capacity' => 'CONTEXT_CAPACITY',
                $exception->status === 'unknown' => 'UNKNOWN_RESPONSE',
                $exception->category === 'http_402' => 'INSUFFICIENT_BALANCE',
                default => 'PROVIDER_FAILED',
            };
        } catch (Throwable $exception) {
            $error = $exception instanceof InvalidArgumentException ? $exception->getMessage() : ($log?->status === 'succeeded' ? 'INVALID_RESPONSE' : 'AUDIT_OR_LOCAL_FAILURE');
            $detail = $exception instanceof SubmissionRejection ? $exception->detail : null;
        }
        $next = DB::transaction(function () use ($id, $token, $purpose, $result, $log, $error, $detail): bool {
            $reference = ChapterSubmissionRun::findOrFail($id);
            Novel::lockForUpdate()->findOrFail($reference->novel_id);
            $run = ChapterSubmissionRun::lockForUpdate()->findOrFail($id);
            if ($run->status !== 'running' || $run->invocation_id !== $token || $run->step !== $purpose) {
                return false;
            }
            try {
                $this->assertCurrent($run);
            } catch (InvalidArgumentException $exception) {
                $run->update(['status' => 'failed', 'stop_reason' => $exception->getMessage()]);

                return false;
            }
            if ($error !== null) {
                // 具体失败原因随失败记录保存，重跑弹窗据此回填，不必再翻原始响应。
                $run->update(['status' => 'failed', 'stop_reason' => $error, 'control_history' => [...($run->control_history ?? []),
                    ['action' => 'step_failed', 'step' => $purpose, 'stop_reason' => $error, 'detail' => $detail, 'cost_log_id' => $log?->id, 'at' => now()->toIso8601String()]]]);

                return false;
            }
            $identity = ['submission_run_id' => $run->id, 'novel_id' => $run->novel_id, 'chapter_id' => $run->chapter_id, 'version_id' => $run->version_id,
                'body_hash' => $run->body_hash, 'result' => $result, 'result_hash' => PlanningJson::hash($result), 'cost_log_id' => $log->id, 'created_at' => now()];
            if ($purpose === 'review') {
                ChapterReview::create([...$identity, 'verdict' => $result['verdict']]);
                if ($result['verdict'] !== 'pass') {
                    $run->update(['status' => 'failed', 'stop_reason' => 'REVIEW_NOT_PASSED']);

                    return false;
                }
                $run->update(['status' => 'pending', 'step' => 'extract', 'invocation_id' => (string) Str::uuid7()]);

                return true;
            }
            if ($purpose === 'extract') {
                $extraction = ChapterEventExtraction::create([...$identity, 'verdict' => 'extracted']);
                // 台账单独请求时先保存事件提取，台账完成后再统一验证。
                if (self::hasLedgerStep($run)) {
                    $run->update(['status' => 'pending', 'step' => 'ledger', 'invocation_id' => (string) Str::uuid7()]);

                    return true;
                }
            } else {
                ChapterOpenItemExtraction::create($identity);
                $extraction = ChapterEventExtraction::where('submission_run_id', $run->id)->firstOrFail();
            }
            $validation = $this->validateArtifacts($run, $extraction, []);
            $run->update(['status' => match ($validation->verdict) {
                'pass' => 'ready', 'requires_approval' => 'awaiting_approval', default => 'failed'
            },
                'stop_reason' => $validation->verdict === 'blocked' ? 'EVENT_VALIDATION_BLOCKED' : $validation->verdict]);

            return false;
        });
        if ($next && $dispatchNext) {
            $this->dispatch(ChapterSubmissionRun::findOrFail($id));
        }
        $this->autoCommit(ChapterSubmissionRun::findOrFail($id));
    }

    /** 一键提交：准备完成且无需批准新实体时按冻结授权正式提交；失败只留档，保持可手动提交。 */
    private function autoCommit(ChapterSubmissionRun $run): void
    {
        $grant = $run->config['auto_commit'] ?? null;
        if ($grant === null || $run->status !== 'ready' || Chapter::findOrFail($run->chapter_id)->formal_version_id !== null) {
            return;
        }
        try {
            app(CanonicalCommitService::class)->commit($run->version_id, ChapterReview::where('submission_run_id', $run->id)->sole()->id,
                ChapterEventExtraction::where('submission_run_id', $run->id)->sole()->id,
                ChapterSubmissionValidation::where('submission_run_id', $run->id)->oldest('id')->firstOrFail()->id,
                $run->expected_state_version, $grant['idempotency_key'], User::findOrFail($grant['operator_id']), $grant['reason'], [], true);
        } catch (Throwable $exception) {
            $message = $exception instanceof InvalidArgumentException ? $exception->getMessage() : class_basename($exception);
            $run->refresh()->update(['control_history' => [...$run->control_history, ['action' => 'auto_commit_failed', 'operator_id' => $grant['operator_id'], 'error' => $message, 'at' => now()->toIso8601String()]]]);
            report($exception);
        }
    }

    /** 保存B05原文阅读回执；拒绝时只终止本运行，原始提取及验证结果保持不变。
     * @param  list<string>  $findings
     */
    public function recordEventReading(int $runId, int $extractionId, string $resultHash, User $operator, bool $accepted, array $findings): ChapterSubmissionRun
    {
        ContentSchema::listing($findings);
        if ($findings === []) {
            throw new InvalidArgumentException('READING_EVIDENCE_REQUIRED');
        }
        foreach ($findings as $finding) {
            ContentSchema::text($finding);
        }

        return DB::transaction(function () use ($runId, $extractionId, $resultHash, $operator, $accepted, $findings): ChapterSubmissionRun {
            $reference = ChapterSubmissionRun::findOrFail($runId);
            Novel::lockForUpdate()->findOrFail($reference->novel_id);
            $run = ChapterSubmissionRun::lockForUpdate()->findOrFail($runId);
            $extraction = ChapterEventExtraction::findOrFail($extractionId);
            if (! in_array($run->status, ['ready', 'awaiting_approval'], true) || ! app(BookAuthorship::class)->allows($run->novel_id, $operator, $run->config['operator_id'])
                || $extraction->submission_run_id !== $run->id || $extraction->result_hash !== $resultHash
                || PlanningJson::hash($extraction->result) !== $resultHash) {
                throw new InvalidArgumentException('EVENT_READING_SOURCE_INVALID');
            }
            $this->assertCurrent($run);
            $receipt = ['action' => 'event_reading', 'extraction_id' => $extractionId, 'result_hash' => $resultHash,
                'body_hash' => $run->body_hash, 'accepted' => $accepted, 'findings' => $findings, 'operator_id' => $operator->id, 'at' => now()->toIso8601String()];
            $run->update(['control_history' => [...$run->control_history, $receipt],
                'status' => $accepted ? $run->status : 'failed', 'stop_reason' => $accepted ? $run->stop_reason : 'EVENT_READING_REJECTED']);

            return $run->refresh();
        });
    }

    /** 冻结前驱的真实失败反馈；只提供纠错上下文，不能修改或放行旧产物。
     * @return array<string, mixed>
     */
    private function repairFeedback(ChapterSubmissionRun $predecessor): array
    {
        $extraction = ChapterEventExtraction::where('submission_run_id', $predecessor->id)->first();
        $validation = ChapterSubmissionValidation::where('submission_run_id', $predecessor->id)->latest('id')->first();
        if ($extraction === null || $validation === null) {
            // 中间评审失败不丢弃最近一次真实提取的纠错反馈，沿严格递减轮次回溯。
            if ($predecessor->predecessor_id !== null) {
                $ancestor = ChapterSubmissionRun::findOrFail($predecessor->predecessor_id);
                if ($ancestor->attempt >= $predecessor->attempt || PlanningJson::hash($ancestor->snapshot) !== PlanningJson::hash($predecessor->snapshot)) {
                    throw new InvalidArgumentException('RETRY_SOURCE_INVALID');
                }

                return $this->repairFeedback($ancestor);
            }

            // 提取结果未通过校验而未保存时，附上具体原因，重跑的模型才知道要避开什么。
            $detail = $this->failureDetail($predecessor);

            return ['stop_reason' => $predecessor->stop_reason, ...($detail === null ? [] : ['detail' => $detail])];
        }
        if ($extraction->result_hash !== PlanningJson::hash($extraction->result) || $validation->extraction_id !== $extraction->id
            || $extraction->version_id !== $predecessor->version_id || $extraction->body_hash !== $predecessor->body_hash) {
            throw new InvalidArgumentException('RETRY_ARTIFACT_STALE');
        }
        $result = $extraction->result;
        foreach (['events', 'proposed_entities'] as $field) {
            foreach ($result[$field] as &$item) {
                unset($item['evidence']);
            }
            unset($item);
        }

        $reading = array_values(array_filter($predecessor->control_history, fn (array $entry): bool => ($entry['action'] ?? null) === 'event_reading' && ($entry['accepted'] ?? true) === false));

        return ['extraction_id' => $extraction->id, 'result_hash' => $extraction->result_hash, 'validation_id' => $validation->id,
            'reading_findings' => $reading === [] ? [] : $reading[array_key_last($reading)]['findings'],
            'uncovered_evidence_ids' => array_values(array_diff(array_keys(ContentSchema::anchors($predecessor->version->body)), array_merge(...array_column($result['events'], 'evidence_ids')))),
            'validation_hash' => PlanningJson::hash($validation->result), 'rejected_result' => $result,
            'errors' => $validation->result['errors'], 'error_details' => self::errorDetails($validation->result['errors'], $extraction->result, $predecessor->snapshot['entity_catalog']),
            'stop_reason' => $predecessor->stop_reason,
            'rules' => ['PATCH_SOURCE_INVALID' => '补丁entity_ref和value_ref必须出现在来源事件actor_ref或target_refs中。新地点必须在该事件target_refs中给完整定义，补丁重复使用相同定义。',
                'LOCATION_EVENT_REQUIRED' => '位置补丁只能引用location_change事件；静态观察不能产生位置变化补丁。',
                'PATCH_PRECONDITION_FAILED' => 'before_ref须与按事件顺序重放得到的原位置或原物主完全一致，未知才为空。',
                'PATCH_VALUE_INVALID' => 'location的value_ref必须是地点实体（type为location），不能用人物代替地点；item_owner的entity_ref必须是物品、value_ref必须是人物或群体；value_text保持为空。去往的地点不在entity_catalog中时，在该事件target_refs里给出完整的地点定义。',
                'UNKNOWN_ENTITY' => '既有实体使用目录编号，新实体每次引用给完整内联定义，禁止new-N字符串。',
                'OPEN_ITEM_UNKNOWN' => 'confirm与refute的item_id只能取open_items.pending中的编号；新出现的待核事项用open且item_id为空。',
                'OPEN_ITEM_DUPLICATE' => '同一待核事项一章只能确认或推翻一次。']];
    }

    /** 把补丁类错误的编号翻成实体名称与类型，重跑时模型知道哪一处、错在哪里；不属于补丁编号的错误不加说明。
     * @param  list<array{code: string, reference: string}>  $errors
     * @param  array<string, mixed>  $extraction
     * @param  array<string, array<string, mixed>>  $catalog
     * @return list<string>
     */
    public static function errorDetails(array $errors, array $extraction, array $catalog): array
    {
        $types = ['character' => '人物', 'location' => '地点', 'item' => '物品', 'group' => '群体', 'animal' => '动物'];
        $entities = $catalog;
        foreach ($extraction['proposed_entities'] ?? [] as $proposal) {
            $entities[$proposal['key']] = $proposal;
        }
        $describe = fn (string $ref): string => isset($entities[$ref]) ? $ref.'「'.$entities[$ref]['name'].'」（'.($types[$entities[$ref]['type']] ?? $entities[$ref]['type']).'）' : $ref.'（不在实体目录中）';
        $details = [];
        foreach ($errors as $error) {
            if (preg_match('/^(event-\d+):((?:entity|new)-\d+):(\w+)$/', $error['reference'], $parts) !== 1) {
                continue;
            }
            [, $event, $ref, $property] = $parts;
            $patch = collect($extraction['patch'] ?? [])->first(fn (array $item): bool => $item['source_event_key'] === $event && $item['entity_ref'] === $ref && $item['property'] === $property);
            $value = ($patch['value_ref'] ?? '') === '' ? '空' : $describe($patch['value_ref']);
            $details[] = $error['code'].'：'.$event.'把'.$describe($ref).'的'.$property.'设为'.$value.match (true) {
                $error['code'] === 'PATCH_VALUE_INVALID' && $property === 'location' => '，location只能指向地点实体；目的地不在实体目录中时，在该事件target_refs里给出完整的地点定义',
                $error['code'] === 'PATCH_VALUE_INVALID' && $property === 'item_owner' => '，item_owner的对象必须是物品、持有者必须是人物或群体',
                default => '',
            }.'。';
        }

        return $details;
    }

    /** 同版本评审、提取和验证全部有摘要，不能只换编号借用其他章节产物。 */
    public function validateArtifacts(ChapterSubmissionRun $run, ChapterEventExtraction $extraction, array $approvedKeys): ChapterSubmissionValidation
    {
        $review = ChapterReview::where('submission_run_id', $run->id)->firstOrFail();
        $ledger = self::hasLedgerStep($run) ? ChapterOpenItemExtraction::where('submission_run_id', $run->id)->firstOrFail() : null;
        foreach (array_filter([$review, $extraction, $ledger]) as $artifact) {
            if ($artifact->submission_run_id !== $run->id || $artifact->version_id !== $run->version_id || $artifact->body_hash !== $run->body_hash
                || $artifact->result_hash !== PlanningJson::hash($artifact->result)) {
                throw new InvalidArgumentException('ARTIFACT_STALE');
            }
        }
        foreach (array_filter([[$review, 'review'], [$extraction, 'extract'], $ledger === null ? null : [$ledger, 'ledger']]) as [$artifact, $purpose]) {
            $log = CostLog::find($artifact->cost_log_id);
            if ($log === null || $log->status !== 'succeeded' || $log->novel_id !== $run->novel_id
                || ($log->request_parameters['submission_run_id'] ?? null) !== $run->id
                || ($log->request_parameters['purpose'] ?? null) !== $purpose
                || ($log->request_parameters['body_hash'] ?? null) !== $run->body_hash) {
                throw new InvalidArgumentException('ARTIFACT_REQUEST_INVALID');
            }
            $raw = ContentSchema::decode($log->response_text);
            $normalized = match ($purpose) {
                'review' => SubmissionContract::review($raw, $run->version->body, ReviewTiers::frozen($run)),
                'ledger' => app(SubmissionValidator::class)->normalizeOpenItems($raw, $run->version->body),
                default => self::repairedExtraction($run, app(SubmissionValidator::class)->normalize($raw, $run->version->body, $run->snapshot['state'], SubmissionValidator::repairsCategories($run))),
            };
            if (PlanningJson::hash($normalized) !== $artifact->result_hash) {
                throw new InvalidArgumentException('ARTIFACT_RESPONSE_CHANGED');
            }
        }
        if ($review->verdict !== 'pass' || $review->result['verdict'] !== 'pass') {
            throw new InvalidArgumentException('REVIEW_NOT_PASSED');
        }
        $result = app(SubmissionValidator::class)->validate(self::validationData($run, $extraction), $run->snapshot['entity_catalog'], $run->snapshot['state'], $approvedKeys, self::longRangeForeshadowContext($run), self::pendingOpenItemIds($run));

        return ChapterSubmissionValidation::create(['submission_run_id' => $run->id, 'review_id' => $review->id, 'extraction_id' => $extraction->id,
            'verdict' => $result['verdict'], 'input_hash' => self::validationInputHash($run, $review, $extraction, $approvedKeys), 'result' => $result, 'created_at' => now()]);
    }

    /** 验证摘要：冻结输入与各产物结果摘要；台账单独请求时包含台账结果，旧运行的摘要保持不变。
     * @param  list<string>  $approvedKeys
     */
    public static function validationInputHash(ChapterSubmissionRun $run, ChapterReview $review, ChapterEventExtraction $extraction, array $approvedKeys): string
    {
        $hashed = [$run->input_hash, $review->result_hash, $extraction->result_hash, $approvedKeys];

        return PlanningJson::hash(self::hasLedgerStep($run) ? [...$hashed, ChapterOpenItemExtraction::where('submission_run_id', $run->id)->firstOrFail()->result_hash] : $hashed);
    }

    /** 专用队列只执行一次请求，不启用自动重试。 */
    public function dispatch(ChapterSubmissionRun $run): void
    {
        try {
            Bus::dispatch(new PrepareChapterSubmissionJob($run->id, $run->invocation_id));
        } catch (Throwable) {
            $this->interrupted($run->id, $run->invocation_id);
        }
    }

    /** 迟到失败回调不能覆盖成功产物；未确认结果永久保留费用记录。 */
    public function interrupted(int $id, string $token): void
    {
        DB::transaction(function () use ($id, $token): void {
            $run = ChapterSubmissionRun::lockForUpdate()->find($id);
            if ($run === null || $run->invocation_id !== $token || ! in_array($run->status, ['pending', 'running'], true)) {
                return;
            }
            $log = CostLog::where('request_parameters->submission_run_id', $run->id)->where('request_parameters->purpose', $run->step)->latest('id')->first();
            if ($log?->status === 'pending') {
                $log->update(['status' => 'unknown', 'error_category' => 'submission_interrupted', 'error_message' => '提交准备结果未知，未自动重发', 'finished_at' => now()]);
            }
            $run->update(['status' => 'failed', 'stop_reason' => $log === null ? 'DISPATCH_FAILED' : 'UNKNOWN_RESPONSE']);
        });
    }

    /** 本章冻结上下文中带回收窗口的伏笔编号；旧快照或没有长程伏笔时为空。
     * @return list<int>
     */
    public static function longRangeForeshadowIds(ChapterSubmissionRun $run): array
    {
        return array_values(array_map(fn (array $item): int => (int) $item['id'], array_filter($run->snapshot['content_sources']['foreshadow_context']['items'] ?? [], fn (array $item): bool => isset($item['payoff_to']))));
    }

    /** 准备运行是否带独立的台账步骤（冻结时决定）。 */
    public static function hasLedgerStep(ChapterSubmissionRun $run): bool
    {
        return ($run->config['open_item_step'] ?? false) === true;
    }

    /** 准备运行依次执行的步骤。
     * @return list<string>
     */
    private static function steps(bool $ledger): array
    {
        return $ledger ? ['review', 'extract', 'ledger'] : ['review', 'extract'];
    }

    /** 确定性验证的输入：事件提取结果，台账单独请求时并入台账结果。
     * @return array<string, mixed>
     */
    public static function validationData(ChapterSubmissionRun $run, ChapterEventExtraction $extraction): array
    {
        if (! self::hasLedgerStep($run)) {
            return $extraction->result;
        }

        return [...$extraction->result, 'open_items' => ChapterOpenItemExtraction::where('submission_run_id', $run->id)->firstOrFail()->result['open_items']];
    }

    /** 冻结了待核台账时返回本章待核编号供门禁使用；旧快照为 null，验证结果保持不变。
     * @return list<string>|null
     */
    public static function pendingOpenItemIds(ChapterSubmissionRun $run): ?array
    {
        return array_key_exists('open_items', $run->snapshot['content_sources']) ? OpenItemLedger::pendingIds($run->snapshot['content_sources']['open_items']) : null;
    }

    /** 冻结了伏笔纠正的运行，提取结果整理后再把重复的埋设改记为强化；旧运行原样返回。
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function repairedExtraction(ChapterSubmissionRun $run, array $data): array
    {
        return SubmissionValidator::repairsForeshadows($run) ? SubmissionValidator::repairForeshadows($data, self::longRangeForeshadowContext($run)) : $data;
    }

    /** 有长程伏笔时返回冻结上下文供确定性门禁使用，否则为空，旧验证结果保持不变。
     * @return array<string, mixed>|null
     */
    public static function longRangeForeshadowContext(ChapterSubmissionRun $run): ?array
    {
        if (self::longRangeForeshadowIds($run) === []) {
            return null;
        }
        $context = $run->snapshot['content_sources']['foreshadow_context'];

        // 冻结了伏笔纠正的运行允许晚埋（还没到回收窗口时）；旧运行的门禁不变。
        return SubmissionValidator::repairsForeshadows($run) ? [...$context, 'late_plant' => true] : $context;
    }
}
