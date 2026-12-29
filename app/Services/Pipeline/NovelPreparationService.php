<?php

namespace App\Services\Pipeline;

use App\Enums\GenerationMode;
use App\Enums\NovelStatus;
use App\Enums\ProductionFailure;
use App\Enums\ReviewStrictness;
use App\Enums\Stage;
use App\Enums\StageStatus;
use App\Models\CostLog;
use App\Models\Novel;
use App\Models\NovelDraft;
use App\Models\NovelOutlinePlan;
use App\Models\NovelPreparation;
use App\Models\NovelStage;
use App\Models\SettingRevision;
use App\Models\StoryStructureVersion;
use App\Models\User;
use App\Services\Ai\CostForecast;
use App\Services\Ai\ModelProfiles;
use App\Services\Ai\TextRequestOptions;
use App\Settings\GeneralSettings;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** 引导建书的后段：按原有流程的进度决定能进哪一步，暂存作者的审定内容，付费生成仍交给原有服务。 */
final class NovelPreparationService
{
    /** 后段步骤，按先后排列。
     * @var array<string, string>
     */
    public const STEPS = [
        'generate' => '生成设定',
        'questions' => '回答待确认问题',
        'setting' => '审定设定',
        'master' => '审定全书大纲',
        'chapters' => '审定开头章纲',
        'launch' => '确认开书',
    ];

    /** 审定设定的分段：名称与这一段能改的设定字段。
     * @var array<string, array{0: string, 1: list<string>}>
     */
    public const PARTS = [
        'world' => ['世界与社会秩序', ['world', 'social_order']],
        'characters' => ['人物与主角优势', ['characters', 'protagonist_advantages']],
        'goals' => ['目标阶梯与开篇交代', ['core_conflict', 'protagonist_situation', 'goal_ladder', 'opening_brief', 'preserved_details']],
        'tone' => ['叙事视角与节奏', ['tone']],
    ];

    /** 分卷里能调整的文字字段。 */
    public const VOLUME_FIELDS = ['title' => '卷名', 'goal' => '本卷目标', 'turning_point' => '转折（主要对手与矛盾）', 'climax' => '本卷高潮', 'ending_state' => '卷末状态'];

    public const MANUAL = 'manual';

    public const AUTOMATIC = 'automatic';

    public function __construct(
        private ConfirmSettingService $settings,
        private OutlineGenerationService $outlines,
    ) {}

    /** 用原有建书服务创建小说并在同一事务里标为筹备中，随后把设定生成交给队列。
     * @param  array<string, mixed>  $input
     * @param  array{answers: array<string, mixed>, composed_premise: ?string}  $draft
     */
    public function begin(array $input, User $author, array $draft, ?string $model = null): NovelCreationResult
    {
        unset($input['review_strictness']);

        return app(CreateNovelService::class)->createAndStart([...$input, 'generation_mode' => GenerationMode::SettingReal->value], modelOverride: $model,
            onCreated: function (Novel $novel) use ($author, $draft): void {
                NovelPreparation::query()->create(['novel_id' => $novel->id, 'user_id' => $author->id, 'step' => 'generate', 'draft' => $draft]);
            });
    }

    /** 现在能进入的步骤；最后一项是流程走到的位置。
     * @return list<string>
     */
    public function reachable(Novel $novel): array
    {
        $steps = array_keys(self::STEPS);
        $plan = $this->plan($novel);
        $last = match (true) {
            $plan !== null && in_array($plan->status, NovelOutlinePlan::USABLE, true) => 'launch',
            $plan !== null && $this->awaitingMasterReview($plan) => 'master',
            $plan !== null => 'chapters',
            $this->hasSetting($novel) => 'setting',
            default => 'generate',
        };

        return array_slice($steps, 0, array_search($last, $steps, true) + 1);
    }

    /** 作者当前所在步骤：记下的步骤走不到或已经落后于流程时，落到流程当前位置。 */
    public function currentStep(Novel $novel): string
    {
        $reachable = $this->reachable($novel);
        $furthest = end($reachable);
        $stored = $this->preparation($novel)->step;
        $default = match ($furthest) {
            'setting' => $this->questions($novel) === [] ? 'setting' : 'questions',
            'launch' => 'chapters',
            default => $furthest,
        };
        $choices = match ($furthest) {
            'setting' => ['questions', 'setting'],
            'launch' => ['chapters', 'launch'],
            default => [$furthest],
        };

        return in_array($stored, $choices, true) ? $stored : $default;
    }

    /** 记下作者所在步骤；回看已锁定的内容不改变记下的进度。 */
    public function moveTo(Novel $novel, string $step): string
    {
        if (! in_array($step, $this->reachable($novel), true)) {
            $this->reject('这一步现在还不能进入。');
        }
        $preparation = $this->preparation($novel);
        $previous = $preparation->step;
        $preparation->step = $step;
        if ($this->currentStep($novel) === $step) {
            $preparation->save();
        } else {
            $preparation->step = $previous;
        }

        return $step;
    }

    /** 设定或大纲是否正在排队或生成。 */
    public function isBusy(Novel $novel): bool
    {
        return in_array($novel->status, [NovelStatus::Pending, NovelStatus::Running], true)
            || SettingRevision::query()->where('novel_id', $novel->id)->whereIn('status', ['pending', 'running'])->exists()
            || $novel->stages()->where('status', StageStatus::Running->value)->exists()
            || $novel->outlinePlans()->whereIn('status', ['pending', 'running'])->exists();
    }

    /** 生成进度：给筹备页的进度卡片。
     * @return array{state: string, headline: string, detail: string, started_at: ?int, limit: int, done: int, total: ?int}
     */
    public function progress(Novel $novel): array
    {
        $plan = $this->plan($novel);
        $stage = $novel->stages()->where('stage', $plan === null ? Stage::Setting->value : Stage::Outline->value)->latest('id')->first();
        $limit = $plan === null ? (int) ($novel->generation_config['timeout_seconds'] ?? 180) : 300;
        $base = ['started_at' => null, 'limit' => $limit, 'done' => $plan === null ? 0 : $plan->next_chapter - 1, 'total' => $plan?->outline_through];
        $busy = $plan === null ? in_array($novel->status, [NovelStatus::Pending, NovelStatus::Running], true) : in_array($plan->status, ['pending', 'running'], true);
        if ($busy) {
            $running = $stage?->status === StageStatus::Running;
            $headline = match (true) {
                ! $running => '已排队，等待后台开始',
                $plan === null => '正在生成设定',
                default => '正在'.app(NovelProgressQuery::class)->outlineRequest($novel, $plan),
            };

            return [...$base, 'state' => 'running', 'headline' => $headline, 'started_at' => $running ? $stage->started_at?->getTimestamp() : null,
                'detail' => '每次请求最多等 '.intdiv(max(60, $limit), 60).' 分钟，写完就返回。可以离开这一页，之后在小说书架点「继续筹备」回来。'];
        }
        if ($plan === null) {
            if ($this->hasSetting($novel)) {
                return [...$base, 'state' => 'done', 'headline' => '设定已生成', 'detail' => '设定生成成功后不能重新生成。要大改创意或篇幅，请点右上角「另起一份筹备」。'];
            }
            $failed = $stage?->status === StageStatus::Failed;

            return [...$base, 'state' => 'stopped', 'headline' => $failed ? '设定生成失败' : '设定还没有生成',
                'detail' => ($failed ? rtrim((string) (ProductionFailure::detailLabel($stage->error_message) ?: '这次请求没有得到可用的设定'), '。').'。' : '生成任务没有开始，或在开始前被暂停。')
                    .'点「重新生成设定」再试一次，已有的记录和费用会保留。'];
        }
        if (in_array($plan->status, NovelOutlinePlan::USABLE, true) || $this->canEditVolumes($plan)) {
            return [...$base, 'state' => 'done', 'headline' => '已生成', 'detail' => ''];
        }
        $stopped = app(NovelProgressQuery::class)->stoppedOutline($novel, $plan);

        $detail = $plan->stop_reason === 'budget_exhausted' ? '点进度下方的「打开工作台」，在右上角「更多」里点「调整预算」，或登记单价后，回来点“继续大纲”再发这一次。已完成的部分会保留。' : $stopped['detail'];

        return [...$base, 'state' => 'stopped', 'headline' => $stopped['headline'],
            'detail' => str_replace(['“继续大纲”', '“已核查未知调用”', '先看全书页的请求记录', '先看费用记录'], ['「继续生成」', '「已核查未知调用」', '先点右上角「费用明细」', '先点右上角「费用明细」核对'], $detail)];
    }

    /** 重试设定或继续大纲前是否要确认未知结果，与原有服务的拦截条件一致。 */
    public function resultUnknown(Novel $novel): bool
    {
        $latest = $this->plan($novel) === null
            ? $novel->stages()->latest('id')->first()
            : $novel->stages()->where('stage', Stage::Outline->value)->latest('id')->first();

        return CostLog::query()->where('novel_id', $novel->id)->whereIn('status', ['unknown', 'pending'])->exists()
            || data_get($latest?->output, 'data.outcome') === 'unknown';
    }

    /** 停下的设定或大纲从断点再发一次。返回队列是否确认收到。 */
    public function resume(Novel $novel, User $author, bool $confirmUnknown = false): bool
    {
        return $this->exclusive($novel, function (Novel $novel) use ($author, $confirmUnknown): bool {
            if ($this->resultUnknown($novel) && ! $confirmUnknown) {
                $this->reject('上一次请求的结果未知，可能已经计费。请先勾选「已核查未知调用」。');
            }
            $plan = $this->plan($novel);
            if ($plan === null) {
                return app(RetrySettingService::class)->retry($novel->id, $confirmUnknown)->startupConfirmed;
            }
            if ($this->canEditVolumes($plan)) {
                $this->reject('全书大纲已经生成，请先审定分卷。');
            }

            return $this->outlines->continue($plan->id, $confirmUnknown, null, '筹备中从断点继续大纲', $author->id)->status !== 'error';
        });
    }

    /** 设定来源里的待确认问题。
     * @return list<array{question: string, impact: string, blocking: bool}>
     */
    public function questions(Novel $novel): array
    {
        return array_values($this->settings->source($novel)->output['data']['setting']['open_questions']);
    }

    /** 尚未锁定的审定内容；来源变了就从候选重新开始。
     * @return array{source_hash: string, setting: array<string, mixed>, answers: list<string>, part: string}
     */
    public function review(Novel $novel): array
    {
        $draft = $this->settings->draft($novel);
        $stored = (array) ($this->preparation($novel)->review ?? []);
        if (($stored['source_hash'] ?? null) !== $draft['source_hash']) {
            $stored = [];
        }

        return [
            'source_hash' => $draft['source_hash'],
            'setting' => $stored['setting'] ?? $draft['setting'],
            'answers' => array_map(fn (array $answer, int $index): string => (string) ($stored['answers'][$index] ?? $answer['answer']), $draft['answers'], array_keys($draft['answers'])),
            'part' => array_key_exists((string) ($stored['part'] ?? ''), self::PARTS) ? $stored['part'] : 'world',
        ];
    }

    /** 暂存回答；要求完整时阻塞问题必须回答。
     * @param  array<int, mixed>  $answers
     */
    public function saveAnswers(Novel $novel, array $answers, bool $complete = true): void
    {
        $this->assertReviewable($novel);
        $review = $this->review($novel);
        $clean = [];
        foreach ($this->questions($novel) as $index => $question) {
            $answer = is_string($answers[$index] ?? null) ? trim($answers[$index]) : '';
            if ($complete && $question['blocking'] && preg_match('/(*UCP)\S/u', $answer) !== 1) {
                throw ValidationException::withMessages(['answers.'.$index => '这是阻塞问题，必须回答。']);
            }
            $clean[] = $answer;
        }
        $this->store($novel, [...$review, 'answers' => $clean]);
    }

    /** 还有没回答的阻塞问题。 */
    public function hasUnanswered(Novel $novel): bool
    {
        $answers = $this->review($novel)['answers'];
        foreach ($this->questions($novel) as $index => $question) {
            if ($question['blocking'] && preg_match('/(*UCP)\S/u', $answers[$index] ?? '') !== 1) {
                return true;
            }
        }

        return false;
    }

    /** 校验并暂存一段设定，其余段落不变。
     * @param  array<string, mixed>  $changes
     */
    public function savePart(Novel $novel, string $part, array $changes, ?string $next = null): void
    {
        $this->assertReviewable($novel);
        $this->assertNoOpenRevision($novel);
        if (! array_key_exists($part, self::PARTS)) {
            $this->reject('没有这一段设定。');
        }
        $review = $this->review($novel);
        $allowed = array_intersect(self::PARTS[$part][1], array_keys($review['setting']));
        $merged = [...$review['setting'], ...array_intersect_key($changes, array_flip($allowed))];
        try {
            $setting = SettingSchema::parse(PlanningJson::encode($merged));
        } catch (InvalidArgumentException $exception) {
            $this->reject('「'.self::PARTS[$part][0].'」还不能保存：'.rtrim($exception->getMessage(), '。').'。');
        }
        $this->store($novel, [...$review, 'setting' => $setting, 'part' => array_key_exists((string) $next, self::PARTS) ? $next : $part]);
    }

    /** 在独占操作里读取审定中的设定，供 AI 修改稿使用。
     * @template T
     *
     * @param  Closure(Novel, array{source_hash: string, setting: array<string, mixed>, answers: list<string>, part: string}): T  $operation
     * @return T
     */
    public function withReview(Novel $novel, Closure $operation): mixed
    {
        return $this->exclusive($novel, function (Novel $novel) use ($operation): mixed {
            $this->assertReviewable($novel);

            return $operation($novel, $this->review($novel));
        });
    }

    /** 整份替换审定中的设定；只在 withReview 里调用。
     * @param  array<string, mixed>  $setting
     */
    public function replaceSetting(Novel $novel, array $setting): void
    {
        $this->store($novel, [...$this->review($novel), 'setting' => SettingSchema::parse(PlanningJson::encode($setting))]);
    }

    /** AI 修改稿还在生成或等作者处理时，不能改设定或锁定。 */
    public function assertNoOpenRevision(Novel $novel): void
    {
        $status = SettingRevision::query()->where('novel_id', $novel->id)->whereIn('status', SettingRevision::OPEN)->value('status');
        if ($status !== null) {
            $this->reject($status === 'ready' ? '还有一份 AI 修改稿没处理，请先在「审定设定」里采纳或放弃。' : 'AI 正在修改设定，请等它结束后再操作。');
        }
    }

    /** 锁定设定并开始生成全书大纲。 */
    public function lock(Novel $novel, User $author): NovelOutlinePlan
    {
        return $this->exclusive($novel, function (Novel $novel) use ($author): NovelOutlinePlan {
            $this->assertReviewable($novel);
            $this->assertNoOpenRevision($novel);
            if ($this->hasUnanswered($novel)) {
                $this->reject('还有阻塞问题没回答，请回到「回答待确认问题」补上。');
            }
            if ($novel->status !== NovelStatus::Paused || $novel->current_stage !== Stage::Outline || $this->isBusy($novel)) {
                $this->reject('小说现在不能开始生成大纲，请稍后刷新再试。');
            }
            $review = $this->review($novel);
            try {
                $confirmation = $this->settings->confirm($novel, $author, ['source_hash' => $review['source_hash'], 'setting' => $review['setting'],
                    'answers' => array_map(fn (string $answer): array => ['answer' => $answer], $review['answers']), 'acknowledged' => true]);
            } catch (InvalidArgumentException $exception) {
                $this->reject('设定还不能锁定：'.rtrim($exception->getMessage(), '。').'。');
            }
            $plan = $this->outlines->start($novel, $confirmation->id, $author);
            $this->preparation($novel)->update(['step' => 'master', 'review' => null]);

            return $plan;
        });
    }

    /** 全书大纲已生成、章纲还没开始时可以调整分卷。 */
    public function canEditVolumes(?NovelOutlinePlan $plan): bool
    {
        return $plan !== null && $plan->status === 'paused' && $plan->stop_reason === 'master_ready';
    }

    public function structure(Novel $novel): ?StoryStructureVersion
    {
        return StoryStructureVersion::query()->where('novel_id', $novel->id)->where('status', 'frozen')->latest('id')->first();
    }

    /** 保存调整后的分卷：只填每卷的结束章，下一卷自动接上；没有变化时不新增版本。
     * @param  array<int|string, array<string, mixed>>  $volumes
     */
    public function saveVolumes(Novel $novel, User $author, array $volumes, ?int $expectedId): bool
    {
        $this->preparation($novel);
        $plan = $this->plan($novel);
        if (! $this->canEditVolumes($plan)) {
            $this->reject('章纲已经开始生成，这里不能再调整分卷。');
        }
        $current = $this->structure($novel);
        $latestId = StoryStructureVersion::query()->where('novel_id', $novel->id)->latest('id')->value('id');
        if ($current === null || $current->id !== $expectedId) {
            $this->reject('分卷已有新版本，请刷新页面后再调整。');
        }
        $volumes = array_values($volumes);
        $count = count($current->structure);
        if (count($volumes) !== $count) {
            $this->reject('分卷数量与当前全书大纲不一致，请刷新页面后再调整。');
        }
        $tree = [];
        $start = 1;
        foreach ($current->structure as $index => $old) {
            $input = (array) $volumes[$index];
            $label = '第'.($index + 1).'卷';
            $end = $index === $count - 1 ? $novel->target_chapters : filter_var($input['end'] ?? null, FILTER_VALIDATE_INT);
            $max = $novel->target_chapters - ($count - 1 - $index);
            if ($end === false || $end < $start || $end > $max) {
                throw ValidationException::withMessages(['volumes.'.$index.'.end' => $label.'的结束章要在第'.$start.'至'.$max.'章之间。']);
            }
            $node = ['start' => $start, 'end' => $end];
            foreach (self::VOLUME_FIELDS as $field => $name) {
                $value = is_string($input[$field] ?? null) ? trim($input[$field]) : '';
                if ($value === '' || mb_strlen($value) > 2000) {
                    throw ValidationException::withMessages(['volumes.'.$index.'.'.$field => '请填写'.$label.'的'.$name.'，不超过2000字。']);
                }
                $node[$field] = $value;
            }
            $node += array_intersect_key($old, ['threads_in_play' => true]);
            $node['arcs'] = $this->arcsFor($plan, $old, $node, $label);
            $tree[] = $node;
            $start = $end + 1;
        }
        $comparable = fn (array $items): string => PlanningJson::hash(array_map(fn (array $item): array => array_map(fn (mixed $value): string => trim((string) $value), array_intersect_key($item, ['start' => 1, 'end' => 1, ...self::VOLUME_FIELDS])), $items));
        if ($comparable($tree) === $comparable($current->structure)) {
            return false;
        }
        app(StoryStructure::class)->save($novel->id, $author, $tree, true, '筹备时调整分卷', $latestId);

        return true;
    }

    /** 分卷审定后开始划分第一卷的单元并生成开头章纲。 */
    public function startChapters(Novel $novel, User $author, bool $confirmUnknown = false): NovelOutlinePlan
    {
        return $this->exclusive($novel, function (Novel $novel) use ($author, $confirmUnknown): NovelOutlinePlan {
            $plan = $this->plan($novel);
            if (! $this->canEditVolumes($plan)) {
                $this->reject('开头章纲已经开始生成，或全书大纲还没生成完。');
            }
            if ($this->resultUnknown($novel) && ! $confirmUnknown) {
                $this->reject('之前有请求的结果未知，可能已经计费。请先勾选「已核查未知调用」。');
            }
            $plan = $this->outlines->continue($plan->id, $confirmUnknown, null, '筹备中审定分卷后生成开头章纲', $author->id);
            $this->preparation($novel)->update(['step' => 'chapters']);

            return $plan;
        });
    }

    /** 开书页的选择；没选过时沿用通用设置的默认生产方式。
     * @return array{mode: string, count: int, review_strictness: string}
     */
    public function launchChoice(Novel $novel): array
    {
        $stored = (array) data_get($this->preparation($novel)->review, 'launch', []);
        $default = app(GeneralSettings::class)->default_production_mode;
        $limit = ProductionRunService::launchLimit($novel);
        $mode = $stored['mode'] ?? (in_array($default, ['auto_first', 'auto_ten'], true) ? self::AUTOMATIC : self::MANUAL);
        $count = (int) ($stored['count'] ?? ($default === 'auto_ten' ? $limit : 1));

        return ['mode' => $mode === self::AUTOMATIC ? self::AUTOMATIC : self::MANUAL, 'count' => max(1, min($limit, $count)),
            'review_strictness' => (ReviewStrictness::tryFrom((string) ($stored['review_strictness'] ?? '')) ?? $novel->review_strictness)->value];
    }

    /** @param  array<string, mixed>  $choice */
    public function saveLaunchChoice(Novel $novel, array $choice): void
    {
        $this->store($novel, ['launch' => array_intersect_key($choice, array_flip(['mode', 'count', 'review_strictness']))]);
    }

    /** 确认开书：记下评审严格度，开始写正文，并清除筹备标记。返回开书后要去的页面。 */
    public function launch(Novel $novel, User $author, string $mode, int $count, string $strictness, bool $confirmUnknown = false): string
    {
        return $this->exclusive($novel, function (Novel $novel) use ($author, $mode, $count, $strictness, $confirmUnknown): string {
            $plan = $this->plan($novel);
            if ($plan === null || ! in_array($plan->status, NovelOutlinePlan::USABLE, true)) {
                $this->reject('开头章纲还没生成完，不能开书。');
            }
            $level = ReviewStrictness::tryFrom($strictness);
            if (! in_array($mode, [self::MANUAL, self::AUTOMATIC], true) || $level === null) {
                $this->reject('请选择生产方式和评审严格度。');
            }
            $content = app(ContentGenerationService::class);
            if (! $confirmUnknown && $content->unacknowledgedUnknownIds($novel) !== []) {
                $this->reject('之前有请求的结果未知，可能已经计费。请先勾选「已核查未知调用」。');
            }
            $authorship = app(BookAuthorship::class);
            if (! $authorship->allows($novel->id, $author, $plan->confirmation->confirmed_by)) {
                $this->reject('本书设定由账号「'.$authorship->requiredAccountName($novel->id, $plan->confirmation->confirmed_by).'」锁定，只能由该账号开书。请换用该账号登录，或点上方「打开工作台」，在「更多」里接管本书。');
            }
            $previous = $novel->review_strictness;
            $novel->update(['review_strictness' => $level]);
            try {
                if ($mode === self::AUTOMATIC) {
                    app(ProductionRunService::class)->startFromConfirmedPlan($novel->id, $author, $count, '确认开书，授权自动生成前'.$count.'章', $confirmUnknown);
                } else {
                    $content->start($novel, $author, self::bodyTokens(), reason: '确认开书，生成第1章候选', confirmUnknown: $confirmUnknown);
                }
            } catch (InvalidArgumentException|ValidationException $exception) {
                $novel->update(['review_strictness' => $previous]);

                throw $exception;
            }
            NovelPreparation::query()->where('novel_id', $novel->id)->update(['launched_at' => now(), 'step' => 'launch', 'review' => null]);

            return $mode === self::AUTOMATIC ? 'run' : 'content';
        });
    }

    /** 大改创意或篇幅：把前段填写带回一份新草稿，旧的筹备归档并保留费用。 */
    public function restart(Novel $novel, User $author): NovelDraft
    {
        return $this->exclusive($novel, fn (Novel $novel): NovelDraft => DB::transaction(function () use ($novel, $author): NovelDraft {
            $novel = Novel::query()->lockForUpdate()->findOrFail($novel->id);
            $preparation = $this->preparation($novel);
            if ($this->isBusy($novel)) {
                $this->reject('还有生成任务在进行，等它结束后再另起一份。');
            }
            $answers = (array) ($preparation->draft['answers'] ?? []);
            if (! isset($answers['guide'])) {
                $answers['guide'] = ['mode' => GuidedPremise::PASTE, 'pasted' => $novel->premise_raw];
            }
            $profile = (array) ($novel->story_profile ?? []);
            // 筹备期间改过的题材、文风、模型和预算一并带回。
            $answers = [...$answers,
                'title' => $novel->title, 'premise_raw' => $novel->premise_raw, 'target_chapters' => $novel->target_chapters,
                'expected_words' => $novel->expected_words, 'chapter_length_policy' => $novel->chapter_length_policy, 'creative_brief' => (array) ($novel->creative_brief ?? []),
                'genre_pack' => $profile['genre']['key'] ?? null, 'style_preset' => $profile['style']['key'] ?? null,
                'style_intensity' => StoryProfile::intensityPosition($profile['style_intensity'] ?? 'mid'),
                'style_layers' => array_column($profile['style_layers'] ?? [], 'key'), 'style_boosts' => $profile['style_boosts'] ?? [],
                'story_elements' => array_column($profile['elements'] ?? [], 'key'), 'era_preset' => $profile['era']['key'] ?? null,
                'stage_models' => StageModels::configured($novel->generation_config),
                'budget_amount' => $novel->budget_amount === null ? null : (string) $novel->budget_amount,
                'budget_currency' => $novel->budget_currency ?? ($answers['budget_currency'] ?? app(GeneralSettings::class)->default_budget_currency),
            ];
            $draft = NovelDraft::query()->create(['user_id' => $author->id, 'client_key' => (string) Str::uuid(), 'title' => $novel->title, 'step' => 'idea',
                'answers' => $answers, 'composed_premise' => $preparation->draft['composed_premise'] ?? GuidedPremise::compose($answers)]);
            app(NovelArchiveService::class)->setArchived($novel->id, $author, true, '另起一份筹备，修改创意或篇幅');

            return $draft;
        }));
    }

    /** 某一步生成的费用估算文字。 */
    public function forecast(Novel $novel, string $what, string $mode = self::MANUAL, int $count = 1): string
    {
        $config = $novel->generation_config;
        $plan = $this->plan($novel);
        [$model, $min, $max, $tokens] = match ($what) {
            'setting' => [StageModels::model($config, 'setting'), 1, 1, 4096],
            'revision' => [StageModels::model($config, 'setting'), 1, 1, TextRequestOptions::SETTING_LONG_OUTPUT],
            'master' => [(string) ($plan?->config['master_model'] ?? $plan?->config['model'] ?? StageModels::model($config, 'master_outline')), 1, 1, 16384],
            'chapters' => [$plan === null ? StageModels::model($config, 'outline') : (StageModels::explicit($config, 'outline') ?? OutlineGenerationService::outlineModel($plan)), ...$this->chapterRequests($novel, $plan), 16384],
            default => [StageModels::model($config, 'draft'), ...$this->contentRequests($novel, $plan, $mode, $count), ModelProfiles::extendedOutputTokens(StageModels::model($config, 'draft')) ?? self::bodyTokens()],
        };

        $text = str_replace('预计'.$min.'～'.$max.'次', '预计'.($min === $max ? $min : $min.'～'.$max).'次', app(CostForecast::class)->range($model, $min, $max, $tokens)['text']);

        return '模型 '.$model.'。'.$text;
    }

    public function plan(Novel $novel): ?NovelOutlinePlan
    {
        return $novel->outlinePlans()->latest('id')->first();
    }

    public static function bodyTokens(): int
    {
        return min(8192, max(1, app(GeneralSettings::class)->max_tokens_per_chapter));
    }

    /** @return array{int, int} */
    private function chapterRequests(Novel $novel, ?NovelOutlinePlan $plan): array
    {
        $done = $plan === null ? 0 : $plan->next_chapter - 1;
        if ($plan?->outline_through !== null) {
            $left = max(1, (int) ceil(($plan->outline_through - $done) / 10));

            return [$left, $left + 1];
        }
        $first = $this->structure($novel)?->structure[0] ?? ['start' => 1, 'end' => $novel->target_chapters];
        $length = (int) $first['end'] - (int) $first['start'] + 1;
        $detail = MasterOutline::detail($plan?->config) ? 1 : 0;

        return [$detail + (int) ceil(min($length, MasterOutline::UNIT_MIN * MasterOutline::LEAD_UNITS) / 10),
            $detail + (int) ceil(min($length, MasterOutline::UNIT_MAX * MasterOutline::LEAD_UNITS) / 10)];
    }

    /** 与工作台相同的估算口径。
     * @return array{int, int}
     */
    private function contentRequests(Novel $novel, ?NovelOutlinePlan $plan, string $mode, int $count): array
    {
        if ($mode === self::AUTOMATIC) {
            $count = max(1, min(ProductionRunService::launchLimit($novel), $count));

            return [5 * $count, 7 * $count];
        }
        $floor = data_get($plan?->config, 'enable_fine_outline', true) ? 3 : 2;
        $retries = ContentGenerationService::revisionBudget(app(GeneralSettings::class)->auto_revise_on_check_failure);

        return [$floor, $floor + 2 * ($retries + ContentGenerationService::extraCycles($novel->generation_config))];
    }

    /** 粗卷纲的占位单元跟着卷走；已经划好的多个单元保持原样。
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $node
     * @return list<array<string, mixed>>
     */
    private function arcsFor(NovelOutlinePlan $plan, array $old, array $node, string $label): array
    {
        if (count($old['arcs']) === 1 && MasterOutline::detail($plan->config)) {
            return [[...$old['arcs'][0], ...array_intersect_key($node, ['start' => 1, 'end' => 1, ...self::VOLUME_FIELDS])]];
        }
        if ((int) $old['start'] !== $node['start'] || (int) $old['end'] !== $node['end']) {
            $this->reject($label.'已经划分了多个单元，这里只能改文字，不能改范围。');
        }

        return $old['arcs'];
    }

    private function awaitingMasterReview(NovelOutlinePlan $plan): bool
    {
        return $this->canEditVolumes($plan) || (MasterOutline::frozen($plan->config) && $plan->roadmap === null);
    }

    private function hasSetting(Novel $novel): bool
    {
        $stage = $novel->stages()->where('stage', Stage::Setting->value)->where('status', StageStatus::Completed->value)->latest('id')->first();

        return $stage instanceof NovelStage && data_get($stage->output, 'simulation') === false;
    }

    private function assertReviewable(Novel $novel): void
    {
        $this->preparation($novel);
        if ($novel->outlinePlans()->exists()) {
            $this->reject('设定已经锁定，不能再修改。');
        }
        if (! $this->hasSetting($novel)) {
            $this->reject('设定还没生成完。');
        }
    }

    /** @param  array<string, mixed>  $values */
    private function store(Novel $novel, array $values): void
    {
        $preparation = $this->preparation($novel);
        $preparation->update(['review' => [...(array) $preparation->review, ...$values]]);
    }

    private function preparation(Novel $novel): NovelPreparation
    {
        if (! $novel->isPreparing()) {
            $this->reject('这本书已经不在筹备中，请回书架查看。');
        }

        return $novel->preparation;
    }

    /** 同一本书的推进操作一次只处理一个，避免重复点击发出两次请求。
     * @template T
     *
     * @param  Closure(Novel): T  $operation
     * @return T
     */
    private function exclusive(Novel $novel, Closure $operation): mixed
    {
        $lock = Cache::lock('novel-preparation-'.$novel->id, 60);
        if (! $lock->get()) {
            $this->reject('上一个操作还在处理，请稍候刷新页面。');
        }
        try {
            $fresh = Novel::query()->findOrFail($novel->id);
            $this->preparation($fresh);

            return $operation($fresh);
        } finally {
            $lock->release();
        }
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['preparation' => $message]);
    }
}
