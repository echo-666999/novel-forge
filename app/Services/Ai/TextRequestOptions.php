<?php

namespace App\Services\Ai;

use App\Services\Pipeline\ContentExecutionContract;
use App\Services\Pipeline\FormalRevisionContract;
use App\Services\Pipeline\MasterOutline;
use App\Services\Pipeline\PlanReview;
use App\Services\Pipeline\SettingRevisionService;
use App\Services\Pipeline\StorySummaries;
use App\Services\Pipeline\SubmissionContract;
use InvalidArgumentException;

/** 受限请求参数，不允许调用方绕过单次请求和阶段超时边界。 */
final readonly class TextRequestOptions
{
    /** 扩展推理请求的最长HTTP超时；长超时队列任务必须大于此值，否则请求会被任务超时打断成未知结果。 */
    public const EXTENDED_TIMEOUT_SECONDS = 300;

    /** 扩展输出容量（含推理）的上限，模型配置的 extended_output_tokens 不得超过此值。 */
    public const EXTENDED_OUTPUT_LIMIT = 32768;

    /** 参数仅由用途工厂生成；正文仅接受当前统一协议。
     * @param  array{start: int, end: int, total: int}|null  $outlineRange
     * @param  string|null  $builtinInstructions  根运行冻结的固定提示词，空值兼容历史程序文本。
     * @param  array<string, mixed>|null  $executionContext
     */
    private function __construct(public int $maxOutputTokens, public int $timeoutSeconds, public ?float $temperature, public bool $structuredSetting, public ?array $outlineRange = null, public ?string $chapterStep = null, public ?array $executionContext = null, public ?string $submissionPurpose = null, public ?array $submissionContext = null, public bool $settingDecision = false, public string $templateInstructions = '', public ?array $templateSnapshot = null, public ?string $builtinInstructions = null, public ?string $formalRevisionPurpose = null, public ?array $formalRevisionContext = null, public ?array $outlineRhythm = null, public bool $characterCards = false, public array $openingChecklist = [], public bool $storyFoundation = false, public bool $outlineForeshadows = false, public bool $outlineThreads = false, public bool $readerPoints = false, public ?array $masterOutline = null, public bool $volumePlan = false, public ?bool $withRoadmap = null, public bool $socialOrder = false, public bool $socialReference = false, public bool $unitRolling = false, public ?array $volumeDetail = null, public ?array $storySummary = null, public bool $unitReview = false, public ?array $volumeReview = null, public bool $productionAssistant = false, public bool $styleSamples = false, public bool $premiseAssistant = false, public bool $protagonistAdvantage = false, public array $advantageEdges = [], public ?array $settingRevision = null, public bool $guidedField = false) {}

    /** 冻结了社会秩序的书：设定与设定决策结构带社会秩序；确认设定里有社会秩序时，大纲指令附加职权与常理要求。 */
    public function withSocialOrder(bool $socialOrder, bool $reference = false): self
    {
        return new self(...[...get_object_vars($this), 'socialOrder' => $socialOrder, 'socialReference' => $socialOrder && $reference]);
    }

    /** 冻结了扩展人物卡的书：设定与设定决策结构带扩展字段，指令附加字段说明。 */
    public function withCharacterCards(bool $cards): self
    {
        return new self(...[...get_object_vars($this), 'characterCards' => $cards]);
    }

    /** 冻结了开篇交代的书：设定与设定决策结构带开篇交代清单，指令附加说明与题材必备项；大纲批次包含前三章时附加安排要求。
     * @param  list<string>  $checklist
     */
    public function withStoryFoundation(bool $storyFoundation, array $checklist = []): self
    {
        return new self(...[...get_object_vars($this), 'storyFoundation' => $storyFoundation, 'openingChecklist' => $storyFoundation ? $checklist : []]);
    }

    /** 冻结了主角优势、且本书是重生或穿越时：设定另列优势卡；大纲批次带上要逐字安排的优势原文。
     * @param  list<string>  $edges
     */
    public function withProtagonistAdvantage(bool $protagonistAdvantage, array $edges = []): self
    {
        return new self(...[...get_object_vars($this), 'protagonistAdvantage' => $protagonistAdvantage, 'advantageEdges' => $protagonistAdvantage ? array_values($edges) : []]);
    }

    /** 冻结了推进点口径第二版的大纲计划：变化类型增加兑现与情绪立场，核对方式写读者能感受到的变化。 */
    public function withReaderPoints(bool $readerPoints): self
    {
        return new self(...[...get_object_vars($this), 'readerPoints' => $readerPoints]);
    }

    /** 按卷滚动的章节批次：附分卷要求；有全书大纲时章节批次不输出全书走向。 */
    public function withVolumePlan(bool $volumePlan, bool $withRoadmap, bool $units = false): self
    {
        return new self(...[...get_object_vars($this), 'volumePlan' => $volumePlan, 'withRoadmap' => $withRoadmap, 'unitRolling' => $volumePlan && $units]);
    }

    /** 本批章纲带有上一单元的摘要和落点检查。 */
    public function withUnitReview(bool $unitReview): self
    {
        return new self(...[...get_object_vars($this), 'unitReview' => $unitReview]);
    }

    /** 冻结了多线编排的大纲计划：首批 roadmap 定义线索，每章标线索、视角与短切镜头。 */
    public function withOutlineThreads(bool $threads): self
    {
        return new self(...[...get_object_vars($this), 'outlineThreads' => $threads]);
    }

    /** 冻结了自动登记伏笔的大纲计划：首批 roadmap 另列长程伏笔，指令附加要求。 */
    public function withOutlineForeshadows(bool $foreshadows): self
    {
        return new self(...[...get_object_vars($this), 'outlineForeshadows' => $foreshadows]);
    }

    /** 冻结了爽点节奏的大纲计划：本批结构增加 rhythm 字段，指令附加节奏要求。
     * @param  array{version: string, payoff_types: list<string>}|null  $rhythm
     */
    public function withOutlineRhythm(?array $rhythm): self
    {
        return new self(...[...get_object_vars($this), 'outlineRhythm' => $rhythm]);
    }

    /** 复制不可变选项并附加根运行冻结模板；正文和审计引用使用同一份快照。 */
    public function withTemplates(array $snapshot, array $variables): self
    {
        // 正式稿修订只使用程序固定指令，不套用设定或正文模板。
        if ($this->formalRevisionPurpose !== null) {
            return $this;
        }
        $scope = match (true) {
            $this->settingDecision => 'decision',
            $this->submissionPurpose !== null => $this->submissionPurpose,
            $this->chapterStep !== null => $this->chapterStep,
            $this->outlineRange !== null, $this->masterOutline !== null => 'outline',
            default => 'setting',
        };
        $instructions = app(PromptTemplateManager::class)->instructions($snapshot, $scope, $variables);

        return new self(...[...get_object_vars($this), 'templateInstructions' => $instructions, 'templateSnapshot' => $snapshot, 'builtinInstructions' => $snapshot['items']['builtin_'.$scope]['body'] ?? null]);
    }

    /** 正式稿修订：suggest 给出逐条润色建议，equivalence 核对润色前后事实等价；均为零温度单次结构化请求。 */
    public static function formalRevision(string $purpose, array $context): self
    {
        if (! in_array($purpose, ['suggest', 'equivalence'], true) || ($context['paragraph_count'] ?? 0) < 1) {
            throw new InvalidArgumentException('正式稿修订用途或正文段落无效');
        }

        return new self($purpose === 'suggest' ? 6144 : 8192, 180, 0.0, false, formalRevisionPurpose: $purpose, formalRevisionContext: $context);
    }

    /** 自动授权下的设定决策仍经过独立结构化请求与计费审计。 */
    public static function decision(bool $long = false): self
    {
        // 冻结了社会秩序的书，修订后的设定更长，输出上限放到16384。
        return new self($long ? self::SETTING_LONG_OUTPUT : 8192, 180, 0.0, true, settingDecision: true);
    }

    /** 按作者意见修改设定：只输出允许修改的字段和一段修改说明。
     * @param  list<string>  $fields  允许修改的设定字段
     * @param  array{norms: int, institutions: int}  $socialLimits  社会秩序条数上限，容纳作者已保存的条目
     */
    public static function settingRevision(float $temperature, array $fields, array $socialLimits): self
    {
        self::setting($temperature);
        if ($fields === []) {
            throw new InvalidArgumentException('设定修改至少要有一个字段');
        }

        return new self(self::SETTING_LONG_OUTPUT, self::EXTENDED_TIMEOUT_SECONDS, $temperature, true, settingRevision: ['fields' => array_values($fields), ...$socialLimits]);
    }

    /** 冻结了社会秩序的书：设定与设定决策的输出上限。 */
    public const SETTING_LONG_OUTPUT = 16384;

    /** 章节大纲单批输出上限。十章带推进点、节奏和多线时，8192 会被截断。 */
    public const OUTLINE_OUTPUT = 16384;

    /** 独立提交准备用途，不与B04步骤或额度混用。 */
    public static function submission(string $purpose, array $context): self
    {
        if (! in_array($purpose, ['review', 'extract', 'ledger'], true) || ($context['anchors'] ?? []) === []) {
            throw new InvalidArgumentException('提交准备用途或正文目录无效');
        }
        ksort($context['anchors'], SORT_STRING);

        $thinkingReview = $purpose === 'review' && ($context['deepseek_reasoning_effort'] ?? null) === 'low';

        return new self($thinkingReview ? 16384 : ($purpose === 'review' ? RequestMargin::tokens(4096, 8192) : 8192), $thinkingReview ? self::EXTENDED_TIMEOUT_SECONDS : 180, 0.0, false, submissionPurpose: $purpose, submissionContext: $context);
    }

    /** 新旧协议选项隔离；统一执行器显式冻结版本并稳定JSONB目录顺序。 */
    public static function executionChapter(string $step, float $temperature, array $context, int $bodyTokens = 8192): self
    {
        self::setting($temperature);
        // 仅显式单段修复，或运行已冻结扩展输出容量（含旧验收分支）的细纲、正文、修订、复查允许扩展推理容量，其他请求保持原上限。
        $repairThinking = ($context['deepseek_reasoning_effort'] ?? null) === 'low'
            && (($step === 'draft' && isset($context['draft_repair_slot'])) || (in_array($step, ['fine', 'draft', 'revise', 'check'], true) && (($context['accepted_branch_continuation'] ?? false) || ($context['extended_output'] ?? false))));
        if (! in_array($step, ['fine', 'draft', 'revise', 'check'], true) || $bodyTokens < 1 || $bodyTokens > ($repairThinking ? self::EXTENDED_OUTPUT_LIMIT : 8192)) {
            throw new InvalidArgumentException('统一正文步骤无效');
        }
        foreach (['anchors', 'rules', 'findings'] as $field) {
            ksort($context[$field], SORT_STRING);
        }
        $context['version'] = ContentExecutionContract::VERSION;

        return new self(($step === 'fine' || $step === 'check') && ! $repairThinking ? RequestMargin::tokens(4096, 8192) : $bodyTokens, $repairThinking && $bodyTokens > 8192 ? self::EXTENDED_TIMEOUT_SECONDS : 180, $step === 'check' ? 0.0 : $temperature, false, null, $step, $context);
    }

    /** 正文请求的版本固定，不再根据已退役的策略字段推测版本。 */
    public function chapterVersion(): string
    {
        return ContentExecutionContract::VERSION;
    }

    /** 文风示范段落：单独的短文本代理，输出上限 2048。连通测试的 128 写不完三段。 */
    public static function styleSamples(): self
    {
        return new self(2048, 120, 0.9, false, styleSamples: true);
    }

    /** 保持 A03 短文本连通验证的原有行为。 */
    public static function probe(): self
    {
        return new self(128, 30, null, false);
    }

    /** 生产问题助手：一次短文本，不写结构，也不进入正文或大纲协议。 */
    public static function productionAssistant(): self
    {
        return new self(2048, 90, 0.2, false, productionAssistant: true);
    }

    /** 整理原始创意：建书前的短文本，不进入设定、大纲或正文协议。 */
    public static function premiseAssistant(): self
    {
        return new self(2048, 90, 0.4, false, premiseAssistant: true);
    }

    /** 引导建书里起草一个输入框：短文本，不进入设定、大纲或正文协议。 */
    public static function guidedField(): self
    {
        return new self(1024, 60, 0.7, false, guidedField: true);
    }

    /** 人物简卡草稿：一次短请求，返回文本，由人物卡服务自己校验。 */
    public static function cardDraft(): self
    {
        return new self(1024, 60, 0.2, false);
    }

    /** 全书大纲：单次结构化请求，输出总纲与分卷；章数越多分卷越多，输出上限放到16384。
     */
    public static function masterOutline(float $temperature, int $total, bool $threads, bool $foreshadows, int $timeoutSeconds = 180, bool $units = false, bool $coarse = false): self
    {
        self::setting($temperature);
        if ($total < 1 || ! in_array($timeoutSeconds, [60, 180, self::EXTENDED_TIMEOUT_SECONDS], true)) {
            throw new InvalidArgumentException('全书大纲参数不合法');
        }

        return new self(16384, $timeoutSeconds, $temperature, false, masterOutline: ['total' => $total, 'threads' => $threads, 'foreshadows' => $foreshadows, 'units' => $units, 'coarse' => $coarse]);
    }

    /** 细卷纲：为一卷划分单元，一次请求。
     * @param  array<string, mixed>  $volume  本卷粗卷纲（含起止章）
     */
    public static function volumeDetail(float $temperature, array $volume, bool $threads, int $timeoutSeconds = 180): self
    {
        self::setting($temperature);
        if (! in_array($timeoutSeconds, [60, 180, self::EXTENDED_TIMEOUT_SECONDS], true) || (int) ($volume['start'] ?? 0) < 1 || (int) ($volume['end'] ?? 0) < (int) $volume['start']) {
            throw new InvalidArgumentException('细卷纲参数不合法');
        }

        return new self(8192, $timeoutSeconds, $temperature, false, volumeDetail: ['volume' => $volume, 'threads' => $threads]);
    }

    /** 单元摘要或卷摘要：一次请求。
     * @param  array{start: int, end: int, title: string}  $range
     */
    public static function storySummary(string $scope, array $range): self
    {
        if (! in_array($scope, ['unit', 'volume'], true) || (int) ($range['start'] ?? 0) < 1 || (int) ($range['end'] ?? 0) < (int) $range['start']) {
            throw new InvalidArgumentException('摘要参数不合法');
        }

        return new self(RequestMargin::tokens(4096, 8192), 180, 0.2, false, storySummary: ['scope' => $scope, 'start' => (int) $range['start'], 'end' => (int) $range['end'], 'title' => (string) ($range['title'] ?? '')]);
    }

    /** 冻结一卷复盘的范围。 */
    public static function volumeReview(int $start, int $end): self
    {
        if ($start < 1 || $end < $start) {
            throw new InvalidArgumentException('卷复盘范围不合法');
        }

        return new self(RequestMargin::tokens(4096, 8192), 180, 0.2, false, volumeReview: ['start' => $start, 'end' => $end]);
    }

    /** 扩展人物卡每张约多一倍字段，输出上限与等待时间相应放宽，仍小于设定任务的执行时限。 */
    public static function setting(float $temperature, bool $cards = false, ?int $timeoutSeconds = null, ?int $maxOutputTokens = null): self
    {
        if (! is_finite($temperature) || $temperature < 0 || $temperature > 2) {
            throw new InvalidArgumentException('设定生成温度必须在0至2之间');
        }
        // 扩展人物卡的设定输出约六千Token，DeepSeek约一分钟，GPT等模型常超过80秒；新书冻结180秒，旧书仍按80秒核对。
        if ($cards && $timeoutSeconds !== null && ! in_array($timeoutSeconds, [80, self::SETTING_LONG_TIMEOUT], true)) {
            throw new InvalidArgumentException('设定请求等待时间不合法');
        }

        if ($cards && $maxOutputTokens !== null && ! in_array($maxOutputTokens, [8192, self::SETTING_LONG_OUTPUT], true)) {
            throw new InvalidArgumentException('设定输出上限不合法');
        }

        return new self($cards ? ($maxOutputTokens ?? 8192) : RequestMargin::tokens(4096, 8192), $cards ? ($timeoutSeconds ?? 80) : 45, $temperature, true);
    }

    /** 新书设定请求的等待时间（扩展人物卡）。 */
    public const SETTING_LONG_TIMEOUT = 180;

    /** 冻结大纲单批范围和调用边界，不允许任意扩展 Schema 或批次大小。 */
    public static function outline(float $temperature, int $start, int $end, int $total, int $timeoutSeconds = 60): self
    {
        self::setting($temperature);
        if (! in_array($timeoutSeconds, [60, 180, self::EXTENDED_TIMEOUT_SECONDS], true) || $start < 1 || $end < $start || $end > $total || $end - $start >= 10) {
            throw new InvalidArgumentException('大纲批次范围不合法');
        }

        return new self(self::OUTLINE_OUTPUT, $timeoutSeconds, $temperature, false, ['start' => $start, 'end' => $end, 'total' => $total]);
    }

    /** 区分结构化文本与原有短文本，不改变 B02 的布尔兼容属性。 */
    public function isStructured(): bool
    {
        return $this->structuredSetting || $this->volumeDetail !== null || $this->storySummary !== null || $this->volumeReview !== null || $this->masterOutline !== null || $this->outlineRange !== null || $this->chapterStep !== null || $this->submissionPurpose !== null || $this->formalRevisionPurpose !== null;
    }

    /** 保存实际非敏感参数，默认请求保持原有三字段结构。
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $parameters = ['max_output_tokens' => $this->maxOutputTokens, 'timeout_seconds' => $this->timeoutSeconds, 'attempt_limit' => 1];

        if ($this->settingRevision !== null) {
            return [...$parameters, 'temperature' => $this->temperature, 'schema_version' => SettingRevisionService::VERSION, 'strict' => true, 'fields' => $this->settingRevision['fields']];
        }

        if ($this->settingDecision) {
            return [...$parameters, 'temperature' => 0.0, 'schema_version' => 'b10-setting-decision-v1', 'strict' => true];
        }

        if ($this->submissionPurpose !== null) {
            return [...$parameters, 'temperature' => 0.0, 'schema_version' => SubmissionContract::VERSION, 'purpose' => $this->submissionPurpose,
                'submission_run_id' => $this->submissionContext['run_id'], 'version_id' => $this->submissionContext['version_id'], 'body_hash' => $this->submissionContext['body_hash'], 'strict' => true];
        }

        if ($this->formalRevisionPurpose !== null) {
            return [...$parameters, 'temperature' => 0.0, 'schema_version' => FormalRevisionContract::VERSION, 'strict' => true, 'revision_purpose' => $this->formalRevisionPurpose,
                'formal_revision_id' => $this->formalRevisionContext['revision_id'], 'chapter_number' => $this->formalRevisionContext['chapter_number']];
        }

        if ($this->chapterStep !== null) {
            return [...$parameters, 'temperature' => $this->temperature, 'schema_version' => $this->chapterVersion(), 'strict' => true, 'step' => $this->chapterStep];
        }

        if ($this->storySummary !== null) {
            return [...$parameters, 'temperature' => $this->temperature, 'schema_version' => StorySummaries::VERSION, 'strict' => true,
                'summary' => ['scope' => $this->storySummary['scope'], 'start' => $this->storySummary['start'], 'end' => $this->storySummary['end']]];
        }

        if ($this->volumeReview !== null) {
            return [...$parameters, 'temperature' => $this->temperature, 'schema_version' => PlanReview::VERSION, 'strict' => true,
                'volume' => ['start' => $this->volumeReview['start'], 'end' => $this->volumeReview['end']]];
        }

        if ($this->volumeDetail !== null) {
            return [...$parameters, 'temperature' => $this->temperature, 'schema_version' => MasterOutline::DETAIL_VERSION, 'strict' => true,
                'volume' => ['start' => (int) $this->volumeDetail['volume']['start'], 'end' => (int) $this->volumeDetail['volume']['end']]];
        }

        if ($this->masterOutline !== null) {
            return [...$parameters, 'temperature' => $this->temperature, 'schema_version' => MasterOutline::VERSION, 'strict' => true, 'total' => $this->masterOutline['total']];
        }

        if ($this->outlineRange !== null) {
            return [...$parameters, 'temperature' => $this->temperature, 'schema_version' => 'b03-outline-v1', 'strict' => true, 'range' => $this->outlineRange];
        }

        if ($this->productionAssistant) {
            return [...$parameters, 'temperature' => $this->temperature, 'purpose' => 'production-assistant'];
        }

        if ($this->premiseAssistant) {
            return [...$parameters, 'temperature' => $this->temperature, 'purpose' => 'premise-assistant'];
        }

        if ($this->guidedField) {
            return [...$parameters, 'temperature' => $this->temperature, 'purpose' => 'guided-field'];
        }

        return $this->structuredSetting ? [...$parameters, 'temperature' => $this->temperature, 'schema_version' => 'b02-setting-v1', 'strict' => true] : $parameters;
    }
}
