<?php

namespace App\Services\Pipeline;

use App\Enums\ChapterStatus;
use App\Enums\NovelStatus;
use App\Enums\Stage;
use App\Enums\StageStatus;
use App\Jobs\RunChapterStepJob;
use App\Models\ChapterGenerationRun;
use App\Models\ChapterProgressionCheck;
use App\Models\ChapterVersion;
use App\Models\CostLog;
use App\Models\Novel;
use App\Models\NovelStage;
use App\Models\ProductionRun;
use App\Models\User;
use App\Services\Ai\AiGenerationException;
use App\Services\Ai\AiTextGenerationService;
use App\Services\Ai\TextRequestOptions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/** 首次与恢复共用的有限执行器；一次消息最多一次HTTP，不自动创建后继。 */
final class ContentExecutionService
{
    /** 正文篇幅或分段未通过、仍在本运行额度内继续修复的请求结果标记。 */
    public const IN_RUN_REPAIR = 'draft_repair_in_run';

    /** 由程序对当前正文重新检测的问题类型；与产生它的正文版本绑定。 */
    /** 首稿章名取章纲章名：新运行冻结 config.chapter_title。 */
    public const OUTLINE_TITLE = 'c-outline-title-v1';

    private const LOCAL_FINDING_TYPES = ['plan_copy', 'echoed_dialogue', 'meta_text', 'length', 'readability_dialogue', 'readability_process', 'repeated_text', 'possible_time_order', 'time_opening', 'banned_word', 'prop_cap'];

    /** 每次领用和回写均核对规划、版本、预算、细纲及受检正文。 */
    public function validate(ChapterGenerationRun $run): void
    {
        app(LegacyContentSources::class)->assertPlanningSources($run);
        $config = $run->config;
        $initial = $config['initial_step'] ?? null;
        $manual = $initial === 'check' && isset($config['manual_edit']);
        // 已认可对照稿是新分支独立来源，必须重新检查，不能借用旧版推进结论。
        $imported = $initial === 'check' && isset($config['accepted_comparison']);
        $endingRecheck = $initial === 'check' && isset($config['automated_ending_recheck']);
        $base = ($manual || $imported || $endingRecheck) ? 1 : ($initial === 'fine' ? 3 : 2);
        // 修订与生成正文都可多留一次请求，用于格式不合格时的运行内补发；生成起点另按设置的重试次数放宽。阅读重写和默认润色只加在冻结了开关的首轮生成上。
        $extra = in_array($initial, ['fine', 'draft'], true) ? ContentGenerationService::extraCycles($config) : 0;
        $reviseExtra = max(1, 2 * (int) ($config['max_retries'] ?? 0) - 1);
        $cap = $base + ($initial === 'check' ? 2 * ($config['max_retries'] ?? 0) : ($initial === 'revise' ? $reviseExtra : 2 * (($config['max_retries'] ?? 0) + $extra) + 1));
        if (! ContentExecutionContract::readable($config['version'] ?? null) || $run->request_limit !== ($config['request_cap'] ?? null)
            || ! in_array($config['max_retries'] ?? null, [0, 1, 2, 3], true) || $run->retry_count > $config['max_retries']
            || ! in_array($initial, ['fine', 'draft', 'revise', 'check'], true) || ($initial === 'check' && ((! $manual && ! $imported && ! $endingRecheck) || $config['max_retries'] !== 0 || (($manual || $endingRecheck) && $run->parent_run_id === null) || ($imported && $run->parent_run_id !== null))) || ($initial === 'fine' && ! $config['enable_fine_outline'])
            || $run->requests_used < 0 || $run->requests_used > $run->request_limit || $run->request_limit < $base || $run->request_limit > $cap || $run->length_repair_count !== 0
            || data_get($config, 'authorization.scope') !== 'bounded_content') {
            throw new InvalidArgumentException('正文协议或冻结额度无效');
        }
        // 冻结版本运行只读核验其冻结摘要；新请求只由当前版本发出。
        foreach (ContentExecutionContract::protocol($config['version']) as $step => $hash) {
            if (($config['protocol'][$step] ?? null) !== $hash) {
                throw new InvalidArgumentException('冻结指令已变化');
            }
        }
        if ($run->parent_run_id !== null) {
            $parent = ChapterGenerationRun::where('chapter_id', $run->chapter_id)->findOrFail($run->parent_run_id);
            $recovery = $run->snapshot['recovery'];
            if ($parent->input_hash !== $recovery['parent_input_hash'] || PlanningJson::hash([$parent->snapshot, $parent->config]) !== $parent->input_hash
                || $parent->status !== $recovery['parent_status'] || $parent->stop_reason !== $recovery['parent_stop_reason']) {
                throw new InvalidArgumentException('恢复父运行已变化');
            }
            if ($run->source_version_id !== null) {
                $source = ChapterVersion::where('chapter_id', $run->chapter_id)->findOrFail($run->source_version_id);
                if ($source->body_hash !== $recovery['source_body_hash'] || hash('sha256', $source->body) !== $source->body_hash
                    || PlanningJson::hash(app(LegacyContentSources::class)->sourceLineage($parent, $source)) !== PlanningJson::hash($recovery['source_lineage'])) {
                    throw new InvalidArgumentException('恢复正文祖先链已变化');
                }
            }
            if ($recovery['fine_stage_id'] !== null && ($run->fine_stage_id !== $recovery['fine_stage_id'] || PlanningJson::hash($run->plan_data) !== $recovery['plan_hash'])) {
                throw new InvalidArgumentException('复用细纲已变化');
            }
        }
        if ($run->config['enable_fine_outline'] && $run->plan_data !== null) {
            $fine = NovelStage::findOrFail($run->fine_stage_id);
            if ($fine->novel_id !== $run->chapter->novel_id || $fine->stage !== Stage::FineOutline || $fine->status !== StageStatus::Completed
                || PlanningJson::hash(data_get($fine->output, 'data.result')) !== PlanningJson::hash($run->plan_data)
                || ($run->parent_run_id === null && data_get($fine->input, 'run_id') !== $run->id)) {
                throw new InvalidArgumentException('细纲产物与来源不一致');
            }
            ContentSchema::fine($run->plan_data, array_column($run->snapshot['source_chapter']['progression_points'], 'id'), minScenes: self::styleRules($run) ? ContentStyleRules::MIN_SCENES : 3);
        } elseif (! $run->config['enable_fine_outline'] && PlanningJson::hash($run->plan_data) !== PlanningJson::hash($run->snapshot['source_chapter'])) {
            throw new InvalidArgumentException('关闭细纲时必须直接沿用B03章计划');
        }
        $version = $this->candidate($run);
        if ($endingRecheck && ($version === null || $version->id !== $run->source_version_id
            || $version->id !== $config['automated_ending_recheck']['version_id'] || $version->body_hash !== $config['automated_ending_recheck']['body_hash']
            || ContentExecutionContract::incompleteParagraphs($version->body) !== [])) {
            throw new InvalidArgumentException('自动段尾复查来源无效');
        }
        // 人工候选绑定独立来源阶段、作者及正文摘要，不复用旧模型评审。
        if ($manual) {
            $edit = $config['manual_edit'];
            $stage = $version === null ? null : NovelStage::find($version->source_stage_id);
            if ($version === null || $version->run_id !== $run->id || $version->parent_version_id !== $run->source_version_id
                || $edit['source_version_id'] !== $run->source_version_id || $stage?->stage !== Stage::Content || $stage?->status !== StageStatus::Completed
                || $version->body_hash !== $edit['body_hash'] || $version->title !== $edit['title'] || $edit['author_id'] !== $config['author_id']
                || $stage?->novel_id !== $run->chapter->novel_id || data_get($stage?->input, 'run_id') !== $run->id
                || data_get($stage?->input, 'author_id') !== $config['author_id'] || data_get($stage?->output, 'mode') !== 'manual_edit'
                || data_get($stage?->output, 'body_hash') !== $version->body_hash) {
                throw new InvalidArgumentException('人工候选来源或正文不一致');
            }
        }
        if ($imported) {
            $lineage = $config['accepted_comparison'];
            $stage = $version === null ? null : NovelStage::find($version->source_stage_id);
            $source = ChapterVersion::find($lineage['source_version_id'] ?? 0);
            if ($version === null || $version->run_id !== $run->id || $version->body_hash !== ($lineage['body_hash'] ?? null)
                || hash('sha256', $version->body) !== $version->body_hash || $version->character_count !== ContentSchema::count($version->body)
                || $source === null || $source->chapter->novel_id !== ($lineage['source_novel_id'] ?? null)
                || $source->chapter->novel_id === $run->chapter->novel_id || $source->body_hash !== hash('sha256', $source->body)
                || data_get($lineage, 'approval.body_sha256') !== $version->body_hash || data_get($lineage, 'approval.actor_id') !== $config['author_id']
                || data_get($lineage, 'approval.decision') !== 'approve' || $run->chapter->number !== 1
                || PlanningJson::hash($lineage) !== PlanningJson::hash(data_get($run->chapter->novel->generation_config, 'acceptance_branch'))
                || $stage?->novel_id !== $run->chapter->novel_id || $stage?->stage !== Stage::Content || $stage?->status !== StageStatus::Completed
                || data_get($stage?->input, 'run_id') !== $run->id || data_get($stage?->input, 'mode') !== 'accepted_comparison_import'
                || data_get($stage?->output, 'body_hash') !== $version->body_hash) {
                throw new InvalidArgumentException('验收分支正文来源或作者认可不一致');
            }
        }
        $result = $run->chapter->progression_result;
        if ($result !== null) {
            $check = ChapterProgressionCheck::where('chapter_id', $run->chapter_id)->findOrFail($result['check_id']);
            if ($version === null || $check->version_id !== $version->id || $check->body_hash !== $version->body_hash
                || $result['version_id'] !== $version->id || $result['body_hash'] !== $version->body_hash
                || PlanningJson::hash($check->result) !== PlanningJson::hash(collect($result)->except(['check_id', 'version_id', 'body_hash'])->all())) {
                throw new InvalidArgumentException('检查与当前正文不一致');
            }
        }
    }

    /** 候选必须属于当前运行或经过祖先校验的明确源版本。 */
    private function candidate(ChapterGenerationRun $run): ?ChapterVersion
    {
        $id = $run->chapter->current_candidate_version_id;
        if ($id === null) {
            return null;
        }
        $version = ChapterVersion::where('chapter_id', $run->chapter_id)->findOrFail($id);
        if (($version->run_id !== $run->id && $version->id !== $run->source_version_id) || hash('sha256', $version->body) !== $version->body_hash || ContentSchema::count($version->body) !== $version->character_count) {
            throw new InvalidArgumentException('候选归属或摘要无效');
        }

        return $version;
    }

    /** 确定性质量问题；照搬细纲与可读性极端值只对当前协议运行检查，冻结运行的已保存结论不因新规则改变。
     * 章首以时间起句只在$openingRules为真时列出：它只值得一次修复机会，修不掉也不能让运行停下。
     *
     * @return list<array<string, mixed>>
     */
    private function qualityIssues(ChapterGenerationRun $run, string $body, bool $openingRules = false, ?bool $wordRules = null): array
    {
        $issues = ContentQualityContract::issues($body, $run->snapshot['novel']['chapter_length_policy']);
        if (($run->config['version'] ?? null) === ContentExecutionContract::VERSION) {
            $issues = [...$issues, ...ContentQualityContract::planCopies($body, $run->plan_data), ...ContentQualityContract::echoedDialogue($body, ContentQualityContract::characterNames($run->snapshot)),
                ...ContentReadabilityMetrics::issues(ContentReadabilityMetrics::measure($body)),
                ...($openingRules && self::styleRules($run) ? ContentStyleRules::openingIssues($body) : []),
                // 禁用词与对白称谓同样只在首稿闸口列出：送一次修订，修不掉也不让运行停下。
                ...(($wordRules ?? $openingRules) && ($run->config['word_check'] ?? null) === ContentStyleRules::WORD_CHECK ? self::wordIssues($run, $body) : []),
                ...(($wordRules ?? $openingRules) && ($run->config['prop_cap'] ?? null) === ContentStyleRules::PROP_CAP ? ContentStyleRules::ledgerIssues($body, $run->snapshot['source_chapter']['rhythm']['device'] ?? null) : [])];
        }

        return $issues;
    }

    /** 本书的禁用词：文风禁用词与社会秩序里不用的词全文检查，不合口语的称谓只查对白。
     * @return list<array<string, mixed>>
     */
    private static function wordIssues(ChapterGenerationRun $run, string $body): array
    {
        $language = SocialOrder::effective($run->snapshot)['language'] ?? [];
        $anywhere = array_values(array_unique([...($run->snapshot['novel']['story_profile']['style']['content']['banned_words'] ?? []), ...($language['avoid_words'] ?? [])]));
        $dialogue = [];
        foreach ($language['address'] ?? [] as $address) {
            $dialogue[$address['avoid']] = $address['say'];
        }

        return ContentStyleRules::wordIssues($body, $anywhere, $dialogue);
    }

    /** 合并当前风险和已保存意见；规则提示不直接裁定语义错误。章首问题只在送修订时列出，检查步骤不据此判定。
     * @return array<string, array<string, mixed>>
     */
    public function findings(ChapterGenerationRun $run, ?ChapterVersion $version, bool $openingRules = false): array
    {
        $issues = $version === null ? [] : [...$this->qualityIssues($run, $version->body, $openingRules), ...ContentReadingAudit::inspect($version->body)['issues']];
        foreach ($run->control_history as $control) {
            if (($control['action'] ?? null) === 'automated_finding' && ($control['body_hash'] ?? null) === $version?->body_hash) {
                $issues[] = ['type' => 'automated_finding', 'reason' => $control['reason'], 'quote' => $control['quote']];
            }
            if (($control['action'] ?? null) === 'full_read_failed') {
                foreach ($control['notes'] as $note) {
                    $issues[] = ['type' => 'full_read', 'reason' => $note];
                }
            }
        }
        $result = $run->chapter->progression_result ?? [];
        foreach ([...($result['points'] ?? []), $result['hook'] ?? []] as $point) {
            if (($point['met'] ?? true) === false) {
                $issues[] = ['type' => 'progression', 'reason' => $point['reason']];
            }
        }
        // 当前协议的检查问题带上证据段号，修订范围才能被限制在问题附近；冻结运行保持原问题编号不变。
        $located = ($run->config['version'] ?? null) === ContentExecutionContract::VERSION;
        foreach ([...($result['conflicts'] ?? []), ...($result['continuity_issues'] ?? [])] as $issue) {
            $issues[] = ['type' => 'check', 'reason' => $issue['reason'], ...($located && isset($issue['evidence_ids']) ? ['evidence_ids' => $issue['evidence_ids']] : [])];
        }
        foreach ($result['reading_reviews'] ?? [] as $review) {
            if (! $review['fixed']) {
                $issues[] = ['type' => 'review', 'reason' => $review['reason']];
            }
        }
        // 开篇交代补写：只在为此送修订的运行里列出，检查只记录时不影响其他修订。
        if (self::openingRevisionRequested($run, $version)) {
            $issues = [...$issues, ...OpeningBrief::revisionFindings($result['opening_review'] ?? [], OpeningBrief::chapterItems($run->snapshot['confirmed_setting'], $run->chapter->number))];
        }
        // 主角优势补写：只在为此送修订的运行里列出。只说了来历或没写才补，失手的不改回去。
        if (self::advantageRevisionRequested($run, $version)) {
            $issues = [...$issues, ...ProtagonistAdvantage::revisionFindings(is_array($result['advantage_review'] ?? null) ? $result['advantage_review'] : [])];
        }
        // 阅读重写和文风润色只写进为此送修订的那一版，复查不再重复。
        if (self::passRequested($run, $version, 'reading_rewrite')) {
            $parsed = ReadingQuality::parse($result['reading_quality'] ?? null);
            if ($parsed !== null) {
                $issues[] = ReadingQuality::rewriteFinding($parsed);
            }
        }
        if (self::passRequested($run, $version, 'style_polish')) {
            $issues[] = ['type' => 'style_polish', 'reason' => StoryProfile::polishIntent($run->snapshot['novel']['story_profile'] ?? [])];
        }
        // 本地检测的段落级问题针对的是产生它的那版正文；正文已换版时旧问题的段号对不上，丢弃后由当前正文重新检测。
        $findings = array_filter($run->config['recovery_findings'] ?? [], fn (array $finding): bool => ! in_array($finding['type'] ?? null, self::LOCAL_FINDING_TYPES, true)
            || ! isset($finding['source_body_hash']) || $finding['source_body_hash'] === $version?->body_hash);
        foreach ($issues as $issue) {
            $issue['source_body_hash'] = $version?->body_hash;
            $findings['finding-'.substr(PlanningJson::hash($issue), 0, 16)] = $issue;
        }
        // 只从当前正文的复查结论移除已解决项目；旧运行配置与检查记录仍完整保留。
        if ($version !== null && ($result['body_hash'] ?? null) === $version->body_hash) {
            foreach ($result['reading_reviews'] ?? [] as $review) {
                if (($review['fixed'] ?? false) && in_array($review['disposition'] ?? null, ['resolved', 'benign'], true)) {
                    unset($findings[$review['id']]);
                }
            }
        }
        if ($findings === []) {
            $findings['whole-chapter'] = ['type' => 'whole_chapter', 'reason' => '核对完整推进、连贯时序与章末钩子'];
        }
        ksort($findings, SORT_STRING);

        return $findings;
    }

    /** 请求上下文由已冻结输入和不可变产物推导，不修改运行配置。
     * @return array{payload: array<string, mixed>, context: array<string, mixed>}
     */
    private function request(ChapterGenerationRun $run, ?ChapterVersion $version): array
    {
        $step = $run->next_step;
        $fine = $run->config['enable_fine_outline'];
        $budget = $step === 'fine' ? null : ContentExecutionContract::budget($run->snapshot['novel']['chapter_length_policy'], $run->plan_data, $fine);
        // 自动首章要求每个生成段落完整结束，避免定长解码在句中截断。
        if ($budget !== null && ProductionRun::coveringChapter($run->chapter->novel_id, $run->chapter->number) !== null) {
            $budget['complete_paragraphs'] = true;
        }
        $context = ['chapter_number' => $run->chapter->number, 'accepted_branch_continuation' => $run->chapter->number > 1 && isset($run->snapshot['acceptance_branch']), 'anchors' => $version === null ? [] : ContentSchema::anchors($version->body), 'rules' => ContentQualityContract::rules($run->snapshot),
            'findings' => $this->findings($run, $version, $step === 'revise'), 'budget' => $budget];
        // 冻结了待核台账的运行在细纲、正文、修订与检查指令中说明台账约束。
        if (array_key_exists('open_items', $run->snapshot)) {
            $context['open_items'] = true;
        }
        // 新运行冻结场景状态：细纲为每个场景给出在场人物与物件持有，正文按上一场结束状态衔接并自检。
        if (($run->config['scene_state'] ?? false) === true) {
            $context['scene_state'] = true;
        }
        // 新运行冻结文风规则：细纲与正文按章轮换开场方式，正文与修订避开套话、人物不念写作规则。
        if (self::styleRules($run)) {
            $context['style_rules'] = true;
            if (in_array($step, ['fine', 'draft'], true)) {
                $context['opening_mode'] = ContentStyleRules::openingMode($run->chapter->number);
            }
        }
        // 建书时冻结了题材包或文风预设：首稿、文字修复和修订附加写法要求。
        $profile = $run->snapshot['novel']['story_profile'] ?? null;
        if ($profile !== null && in_array($step, ['draft', 'revise'], true)) {
            $context['story_profile'] = $profile;
            if (($run->config['sample_instruction'] ?? null) === StoryProfile::SAMPLE_VERSION) {
                $context['sample_instruction'] = true;
            }
        }
        // 章纲带爽点节奏时，细纲与首稿写明本章兑现点和情绪最高点；修复与修订不重复。
        if (isset($run->snapshot['source_chapter']['rhythm']) && in_array($step, ['fine', 'draft'], true)) {
            $context['chapter_rhythm'] = $run->snapshot['source_chapter']['rhythm'];
        }
        // 章纲带多线编排时，细纲与首稿写明本章主推线索、视角人物和短切镜头；修复与修订不重复。
        if (isset($run->snapshot['source_chapter']['threads']) && in_array($step, ['fine', 'draft'], true)) {
            $context['chapter_threads'] = ['plan' => $run->snapshot['source_chapter']['threads'], 'threads' => $run->snapshot['roadmap']['threads'] ?? [],
                'protagonist' => OutlineThreads::protagonist($run->snapshot['confirmed_setting']), 'arc_threads' => $run->snapshot['author_structure']['arc']['threads_in_play'] ?? []];
        }
        // 扩展人物卡的书：首稿与修订带本章出场人物的声纹。
        $voices = in_array($step, ['draft', 'revise'], true) ? SettingSchema::voiceCards($run->snapshot['confirmed_setting'], PlanningJson::encode($run->plan_data ?? $run->snapshot['source_chapter'])) : [];
        if ($voices !== []) {
            $context['voice_cards'] = true;
        }
        // 设定带开篇交代清单的书：前三章细纲与首稿写明本章要交代的背景，检查逐项记录是否交代清楚。
        $openingItems = OpeningBrief::chapterItems($run->snapshot['confirmed_setting'], $run->chapter->number);
        if ($openingItems !== [] && in_array($step, ['fine', 'draft'], true)) {
            $context['opening_items'] = $openingItems;
        }
        if ($openingItems !== [] && $step === 'check') {
            $context['opening_review'] = $openingItems;
        }
        // 冻结了主角优势：本章章纲点名的几张卡交给细纲、首稿和检查。没点名的也提醒，碰到这门手艺、这些人或这件事就按前世了解做选择。用过的不收回，失手的不再当真。
        $advantageCards = [];
        if (($run->config['protagonist_advantage'] ?? null) === ProtagonistAdvantage::VERSION) {
            $broken = is_array($run->snapshot['advantage_state']['broken'] ?? null) ? $run->snapshot['advantage_state']['broken'] : [];
            $advantageCards = array_values(array_filter(
                ProtagonistAdvantage::chapterCards($run->snapshot['confirmed_setting'] ?? [], $run->snapshot['source_chapter']['advantage_uses'] ?? null),
                fn (array $card): bool => ! in_array($card['edge'], $broken, true),
            ));
        }
        if ($advantageCards !== [] && in_array($step, ['fine', 'draft'], true)) {
            $context['advantage_card'] = $advantageCards;
        }
        if ($advantageCards !== [] && $step === 'check') {
            $context['advantage_review'] = $advantageCards;
        }
        if (isset($run->snapshot['advantage_state']) && in_array($step, ['fine', 'draft'], true)) {
            $named = array_column($advantageCards, 'edge');
            $hold = $run->snapshot['advantage_state'];
            $hold['remaining'] = array_values(array_filter(
                is_array($hold['remaining'] ?? null) ? $hold['remaining'] : [],
                fn (string $edge): bool => ! in_array($edge, $named, true),
            ));
            if (($hold['remaining'] ?? []) !== [] || (is_array($hold['broken'] ?? null) && $hold['broken'] !== [])) {
                $context['advantage_hold'] = $hold;
                if ($openingItems !== []) {
                    $context['advantage_hold_opening'] = true;
                }
            }
        }
        // 冻结了章末交接的运行：细纲与首稿先接住上一章的约定、章末不另起约定；检查记下本章的交接。
        if (ChapterHandoff::frozen($run->config) && in_array($step, ['fine', 'draft'], true)) {
            $context['chapter_handoff'] = $run->snapshot['previous_handoff'] ?? [];
            if (ChapterHandoff::whereabouts($run->config)) {
                $context['handoff_whereabouts'] = true;
            }
            // 第二版另带近几章用过的小动作，本章避开；单场景修复不重复。
            if (($run->snapshot['recent_gestures'] ?? []) !== []) {
                $context['recent_gestures'] = $run->snapshot['recent_gestures'];
            }
        }
        if (ChapterHandoff::frozen($run->config) && $step === 'check') {
            $context['handoff_review'] = ChapterHandoff::whereabouts($run->config) ? 'whereabouts' : (ChapterHandoff::gestures($run->config) ? 'gestures' : true);
            if (is_array($run->snapshot['previous_handoff'] ?? null) && $run->snapshot['previous_handoff'] !== []) {
                $context['previous_handoff'] = $run->snapshot['previous_handoff'];
            }
            if (is_string($run->snapshot['prior_context']['previous_ending'] ?? null)) {
                $context['previous_ending'] = $run->snapshot['prior_context']['previous_ending'];
            }
        }
        // 上一章停在半截场面：细纲、首稿和检查都要在开头演完。后段修复不重复整段结尾。
        if (is_array($run->snapshot['unfinished_opening'] ?? null) && in_array($step, ['fine', 'draft', 'check'], true)) {
            $context['unfinished_opening'] = $run->snapshot['unfinished_opening'];
        }
        // 冻结了提示词重排的运行：首稿写法要求放在系统指令最前面。
        if ($step === 'draft' && ($run->config['prompt_order'] ?? null) === ContentExecutionContract::WRITING_FIRST) {
            $context['writing_first'] = true;
        }
        // 章纲有兑现或情绪立场类推进点时，检查以人物反应和后果判断是否完成。
        if ($step === 'check' && collect($run->snapshot['source_chapter']['progression_points'] ?? [])->contains(fn (array $point): bool => in_array($point['change_type'] ?? null, ['payoff', 'emotion'], true))) {
            $context['reader_points'] = true;
        }
        // 冻结了场景承接的运行：细纲每场写承接，首稿每场开头写出过渡。
        if (self::sceneTransition($run) && in_array($step, ['fine', 'draft'], true)) {
            $context['scene_transition'] = true;
        }
        // 确认设定里有社会秩序：细纲、首稿、修订与检查按职权边界、时代常理与口语用词。
        if (SocialOrder::effective($run->snapshot) !== null) {
            $context['social_order'] = true;
        }
        // 作者勘误：细纲、首稿、修订与检查都按勘误为准。
        if (($run->snapshot['errata'] ?? []) !== []) {
            $context['errata'] = $run->snapshot['errata'];
        }
        // 情绪调色：细纲与首稿带近章情绪提醒，检查记下本章情绪。
        if (($run->snapshot['emotion_reminders'] ?? []) !== [] && in_array($step, ['fine', 'draft'], true)) {
            $context['emotion_reminders'] = $run->snapshot['emotion_reminders'];
        }
        if (($run->snapshot['scene_streak_reminder'] ?? '') !== '' && in_array($step, ['fine', 'draft'], true)) {
            $context['scene_streak'] = $run->snapshot['scene_streak_reminder'];
        }
        if (EmotionPalette::frozen($run->config) && $step === 'check') {
            $context['emotion_review'] = true;
        }
        // 阅读体验评审：检查顺带打分，只记录。
        if (ReadingQuality::frozen($run->config) && $step === 'check') {
            $context['reading_quality'] = true;
        }
        // 冻结了卷末检查的运行：弧或卷的最后一章，细纲与首稿写明要落地的结束状态，检查顺带判断写到没有。
        $milestone = VolumeMilestones::frozen($run->config) ? VolumeMilestones::milestone($run->snapshot['author_structure'] ?? null, $run->chapter->number) : null;
        if ($milestone !== null && in_array($step, ['fine', 'draft'], true)) {
            $context['chapter_milestone'] = $milestone;
        }
        if ($milestone !== null && $step === 'check') {
            $context['milestone_review'] = $milestone;
        }
        // 冻结了章内自洽的运行：细纲与首稿写明现场、不新加硬事实；检查另列章内矛盾，第一章或大兑现章的兑现要求更高。
        if (ChapterCoherence::frozen($run->config) && in_array($step, ['fine', 'draft', 'check'], true)) {
            $context['coherence'] = ['chapter' => $run->chapter->number, 'strict' => ChapterCoherence::strictPayoff($run->chapter->number, $run->snapshot['source_chapter']['rhythm'] ?? null),
                'calibration' => $run->snapshot['reading_calibration'] ?? []];
        }
        // 独立检查顺带判断兑现点是否写出：只记录，不影响检查结论。
        if ($step === 'check' && OutlineRhythm::reviewable($run->snapshot['source_chapter']['rhythm'] ?? null)) {
            $context['payoff_review'] = $run->snapshot['source_chapter']['rhythm'];
        }
        // 细纲与正文首稿把到期伏笔写进系统指令；单场景修复只改一个场景，不重复要求。
        if (in_array($step, ['fine', 'draft'], true)) {
            $obligations = ContentExecutionContract::foreshadowObligations($run->snapshot['foreshadow_context'] ?? null);
            if ($obligations !== []) {
                $context['foreshadow_obligations'] = $obligations;
            }
        }
        if (($step === 'fine' && isset($run->config['fine_max_output_tokens'])) || ($step === 'draft' && isset($run->config['draft_max_output_tokens'])) || ($step === 'revise' && isset($run->config['revision_max_output_tokens'])) || ($step === 'check' && isset($run->config['check_max_output_tokens']))) {
            $context['deepseek_reasoning_effort'] = 'low';
            // 运行冻结了扩展输出容量，请求选项据此放行超过8192的上限。
            $context['extended_output'] = true;
        }
        // 原始创意保留具体时间、视角和限制；失败反馈只用于修复响应，不成为故事事实。
        $payload = ['chapter_number' => $run->chapter->number, 'prior_context' => $run->snapshot['prior_context'] ?? null, 'writing_requirements' => ['原始创意中的时间、人物称谓及具体限制不得被规划摘要覆盖。', '以可观察的具体行动、对白、阻力及结果推进，每段须有新信息；不反复宣告调查方向明确或决心坚定。', '不得输出故事将在后续展开、待续等写作说明。每段必须以完整句子的结束标点收束，不允许为满足字数而在句中截断或把半句拆到下一段。'], 'author_idea' => $run->snapshot['novel']['premise_raw'], ...(isset($run->snapshot['novel']['creative_brief']) ? ['creative_brief' => $run->snapshot['novel']['creative_brief']] : []),
            ...($profile !== null && $step !== 'check' ? ['story_profile' => StoryProfile::bodyPayload($profile)] : []), ...($voices === [] ? [] : ['voice_cards' => $voices]), 'previous_response_failure' => $run->config['recovery_validation_error'] ?? null, 'author_decisions' => $run->snapshot['decisions'], 'confirmed_setting' => SocialOrder::effectiveSetting($run->snapshot), 'candidate_roadmap' => $run->snapshot['roadmap'],
            'rule_catalog' => $context['rules'], 'chapter_plan' => $run->plan_data ?? $run->snapshot['source_chapter'], 'word_policy' => $run->snapshot['novel']['chapter_length_policy'],
            'progression_points' => $run->snapshot['source_chapter']['progression_points'], 'findings' => $context['findings'], 'count_rule' => ContentSchema::COUNT_VERSION];
        // 单元与卷摘要：更早的前情按摘要回顾。
        if (isset($run->snapshot['story_summaries'])) {
            $payload['story_summaries'] = $run->snapshot['story_summaries'];
        }
        // 章内自洽：后面几章的章纲供对照新加的硬事实。
        if (isset($context['coherence']) && ($run->snapshot['upcoming_outline'] ?? []) !== []) {
            $payload['upcoming_outline'] = $run->snapshot['upcoming_outline'];
        }
        // 字数失败时提供原段和实际计数错误，避免后继请求看不到失败正文而盲目重写。
        // 修复依据先取恢复运行冻结的失败草稿，再按本运行内已失败的正文请求更新。
        $recovery = $step === 'draft' ? $this->draftSource($run) : null;
        if (isset($recovery['draft'])) {
            $payload['previous_failed_draft'] = $recovery['draft'];
        }
        if (isset($recovery['validation_error'])) {
            $payload['previous_response_failure'] = $recovery['validation_error'];
        }
        // 修订段落格式未通过后的补发：给出上次的具体错误，范围与问题编号仍按原契约。
        if ($step === 'revise' && ($revisionError = $this->inRunRetry($run, 'revise')) !== null) {
            $payload['previous_response_failure'] = $revisionError;
            $payload['retry_instruction'] = '上次修订未通过，按previous_response_failure逐条修正后重新给出全部范围替换：范围只覆盖问题段及前后'.ContentExecutionContract::REVISION_SLACK.'段，每个范围列出它处理的findings编号并真正改动原文，范围外原文保持不变；人物原话必须放在对白段，叙述段不得引用或转述人物原话。';
        }
        if ($step === 'fine') {
            // 场景数随冻结篇幅确定，细纲不能排出每场只够写流程摘要的密集场景。
            $context['scene_range'] = ContentExecutionContract::sceneRange($run->snapshot['novel']['chapter_length_policy'], self::styleRules($run));
            $payload['scene_range'] = $context['scene_range'];
            // 细纲action过长后的补发：给出实测字数，要求压缩为事件节拍。
            if (($fineError = $this->inRunRetry($run, 'fine')) !== null) {
                $payload['previous_response_failure'] = $fineError;
                $payload['retry_instruction'] = match (true) {
                    str_starts_with($fineError, ContentExecutionContract::PLAN_HOOK_ERROR) => '上次细纲未通过，按previous_response_failure调整场景顺序：最后一个场景写出章末钩子那一幕，保留全部推进点与情节事实，其余字段要求不变。',
                    str_starts_with($fineError, ChapterHandoff::BRIDGE_ERROR) => '上次细纲未通过，按previous_response_failure把第一场place改成上一章结束地点的原文，action写出上一问在该地点的当场结果，再从后面的场景进入本章地点；场景数仍须落在scene_range内，保留全部推进点与情节事实。',
                    default => '上次细纲未通过，按previous_response_failure把每个场景的action压缩为'.ContentExecutionContract::PLAN_ACTION_CHARACTERS.'字以内的事件节拍，保留全部推进点与情节事实，其余字段要求不变。',
                };
            }
        }
        if ($step === 'check') {
            // 复核同一证据不等于重演行动；疑问必须保留为张力，不能伪装成已确认缺陷。
            $payload['evaluation_guidance'] = ['逐项以当前evidence_catalog阅读全文判断，不复述前轮findings作为本轮事实。',
                '对同一编号、姓名或物品的必要复核、交接与引用可以重复出现；只有没有新增动作、证据或结果而重新演示已经完成的事件，才报告重复行动。',
                'continuity_issues必须是已确认的具体错误，说明哪两处动作或时序不相容，或哪些完整语句只是无效复述。需要区分、可能重复、建议压缩不属于已确认错误；未决疑点放入story_tensions。',
                'finding_reviews与continuity_issues不得自相矛盾；认为旧问题benign或resolved时，不把相同证据与相同理由重新列为缺陷。实际存在的新问题仍必须明确报告并引用当前段落。'];
        }
        if ($budget !== null) {
            $payload['budget'] = $budget;
            $payload['slot_plan'] = [];
            foreach ($budget['slots'] as $index => $slot) {
                $payload['slot_plan'][$slot] = ['order' => $index + 1, 'role' => $index === $budget['count'] - 1 ? '本章推进完成后停在冻结钩子的当下悬念' : '推进新的冲突、信息及结果，不重演已经完成的动作'];
                if ($fine) {
                    $payload['slot_plan'][$slot] += $run->plan_data['scenes'][$index];
                    // 上一场结束时的在场人物与物件持有由程序接力给本场，作为开场状态。
                    $previous = $index > 0 ? ($run->plan_data['scenes'][$index - 1] ?? null) : null;
                    if (is_array($previous) && array_key_exists('present', $previous)) {
                        $payload['slot_plan'][$slot]['opening_state'] = ['present' => $previous['present'], 'props' => $previous['props']];
                    }
                }
            }
            $payload['effective_chapter_contract'] = ['progression_points' => $run->snapshot['source_chapter']['progression_points'], 'hook' => $run->plan_data['hook'], 'hook_transition' => $run->plan_data['hook_transition'] ?? null];
        }
        if (in_array($step, ['revise', 'check'], true)) {
            if ($version === null) {
                throw new InvalidArgumentException('修订或检查缺少当前正文');
            }
            $payload[$step === 'check' ? 'evidence_catalog' : 'available_anchors'] = $context['anchors'];
            $payload['body_hash'] = $version->body_hash;
            $policy = $run->snapshot['novel']['chapter_length_policy'];
            $payload['character_budget'] = ['current' => $version->character_count, 'minimum_change' => $policy['min_characters'] - $version->character_count,
                'maximum_change' => $policy['max_characters'] - $version->character_count, 'target_change' => intdiv($policy['min_characters'] + $policy['max_characters'], 2) - $version->character_count];
        }

        // 只读取冻结快照，恢复和重试不能混入后续账本变更。
        // 卷弧为作者未来约束，来自冻结快照而非当前可变规划。
        // 作者场景也进入细纲、正文及检查请求，不能读取后来修订的版本。
        // 作者关系和规则保留作者视角，与正式状态分栏传递。
        if (array_key_exists('author_entity_definitions', $run->snapshot)) {
            $payload['author_entity_definitions'] = $run->snapshot['author_entity_definitions'];
        }
        if (array_key_exists('author_scene_plan', $run->snapshot)) {
            $payload['author_scene_plan'] = $run->snapshot['author_scene_plan'];
        }
        if (array_key_exists('author_structure', $run->snapshot)) {
            $payload['author_structure'] = $run->snapshot['author_structure'];
        }
        if (array_key_exists('foreshadow_context', $run->snapshot)) {
            $payload['foreshadow_context'] = $run->snapshot['foreshadow_context'];
        }
        if (array_key_exists('open_items', $run->snapshot)) {
            $payload['open_items'] = $run->snapshot['open_items'];
            // 已揭示事实埋在共享资料里时容易被忽略：按本章计划挑出最相关的几条连同原文单列，供写作与检查逐条对照。
            $focus = OpenItemLedger::relevantRevealed($run->snapshot['open_items'], PlanningJson::encode($run->plan_data ?? $run->snapshot['source_chapter']));
            if ($focus !== []) {
                $payload['revealed_focus'] = $focus;
            }
        }
        // 跨章文风信号只给写作和修订作避免模板化的提示，检查步骤不据此判定问题。
        if (array_key_exists('style_signals', $run->snapshot) && in_array($step, ['draft', 'revise'], true)) {
            $payload['style_signals'] = $run->snapshot['style_signals'];
        }
        // 检索到的早前原文只供细纲、写作和修订保持细节一致；检查步骤按本章正文判定，不需要。
        if (array_key_exists('long_term_memory', $run->snapshot) && in_array($step, ['fine', 'draft', 'revise'], true)) {
            $payload['long_term_memory'] = $run->snapshot['long_term_memory'];
        }

        // 分支恢复按实测失败槽位逐段修复，其他段逐字保留，整章最终仍执行原契约。
        // 新运行按冻结的模型能力决定；旧运行没有该字段时沿用原验收分支判定。
        // 来自冻结版本的失败草稿按旧槽位或旧文本格式切分，与当前段落列表不一致时只作参考，改为整章重写。
        if ($step === 'draft' && self::slotRepair($run) && isset($recovery['draft']['response']['paragraphs'])
            && self::sameSlots($recovery['draft']['response']['paragraphs'], $budget['slots'])) {
            $draft = $recovery['draft']['response'];
            $repairSlot = null;
            // 照搬细纲、转述对白等文字问题同样按场景修复，与正文校验使用同一检查，避免合格判定前后不一致。
            $quality = self::draftQualityGate($run) ? ContentExecutionContract::slotQuality($draft['paragraphs'], $budget['slots'], $run->plan_data, ContentQualityContract::characterNames($run->snapshot), self::styleRules($run) && $this->hasRepairQuota($run, $run->chapter->novel)) : [];
            $bodyFailed = [];
            $lengthOnly = [];
            foreach ($budget['slots'] as $slot) {
                try {
                    ContentExecutionContract::body(['title' => $draft['title'], 'paragraphs' => [$slot => $draft['paragraphs'][$slot]]], ContentExecutionContract::repairBudget($budget, $slot));
                } catch (InvalidArgumentException) {
                    $bodyFailed[$slot] = true;
                    // 分段合格、只有字数越界的场景可与其他同类场景合并扩写或压缩。
                    // 截断后未写出的空场景同样按篇幅类处理，可与其他场景合并补写。
                    $lengthOnly[$slot] = $draft['paragraphs'][$slot] === [] || ContentExecutionContract::formatValid($draft['paragraphs'][$slot], $budget);
                }
                if ($repairSlot === null && (isset($bodyFailed[$slot]) || isset($quality[$slot]))) {
                    $repairSlot = $slot;
                }
            }
            // 同类问题的场景合并为一次请求修复，避免一个场景占用一次额度而耗尽修复次数：
            // 篇幅与分段合格、只有文字问题的场景一起改写；分段合格、只有字数越界的场景一起扩写或压缩。分段问题仍逐场景修复。
            $repairSlots = $repairSlot === null ? [] : [$repairSlot];
            if ($repairSlot !== null && ! isset($bodyFailed[$repairSlot])) {
                $repairSlots = array_values(array_filter($budget['slots'], fn (string $slot): bool => isset($quality[$slot]) && ! isset($bodyFailed[$slot])));
            } elseif ($repairSlot !== null && ($lengthOnly[$repairSlot] ?? false)) {
                $repairSlots = array_values(array_filter($budget['slots'], fn (string $slot): bool => $lengthOnly[$slot] ?? false));
            }
            $wholeValid = false;
            $byTotal = false;
            if ($repairSlot === null) {
                try {
                    ContentExecutionContract::body($draft, $budget);
                    $wholeValid = true;
                } catch (InvalidArgumentException) {
                    // 各场景都在容差内而整章合计越界时，修离原区间最远的场景；都在区间内时照常整章重写。
                    $distances = [];
                    foreach ($budget['slots'] as $slot) {
                        $distances[$slot] = ContentExecutionContract::lengthDistance(ContentSchema::count(ContentExecutionContract::slotText($draft['paragraphs'][$slot])), $budget);
                    }
                    arsort($distances);
                    $repairSlot = reset($distances) > 0 ? array_key_first($distances) : null;
                    $byTotal = $repairSlot !== null;
                }
            }
            if ($repairSlot !== null && count($repairSlots) > 1) {
                $lengthBatch = isset($bodyFailed[$repairSlots[0]]);
                $context['deepseek_reasoning_effort'] = 'low';
                $context['draft_repair_slot'] = $repairSlots[0];
                $context['draft_repair_slots'] = $repairSlots;
                $context['full_draft_budget'] = $budget;
                $context['budget'] = ContentExecutionContract::repairBudget($budget, $repairSlots);
                $context['repair_direction'] = $lengthBatch ? 'length' : 'quality';
                $payload['budget'] = $context['budget'];
                $payload['slot_plan'] = array_intersect_key($payload['slot_plan'], array_flip($repairSlots));
                // 扩写要按细纲补足内容，保留完整细纲；文字问题修复改发须避开的原句清单。
                if (! $lengthBatch) {
                    $payload = $this->withoutPlanProse($payload, $run->plan_data);
                }
                $payload['draft_repair_slots'] = $repairSlots;
                $targetCount = intdiv($budget['min'] + $budget['max'], 2);
                [$lowest] = ContentExecutionContract::acceptedLength($budget);
                $sources = [];
                $counts = [];
                $directions = [];
                foreach ($repairSlots as $slot) {
                    // 篇幅修复沿用单场景的最近完整尝试，避免每次从更偏离预算的初稿重做。
                    $sources[$slot] = $lengthBatch ? ($recovery['repair']['paragraphs'][$slot] ?? $draft['paragraphs'][$slot]) : $draft['paragraphs'][$slot];
                    $counts[$slot] = ContentSchema::count(ContentExecutionContract::slotText($sources[$slot]));
                    $directions[$slot] = $lengthBatch ? ($sources[$slot] === [] ? 'write' : ($counts[$slot] < $lowest ? 'expand' : 'shorten')) : 'quality';
                }
                $context['repair_slot_counts'] = $counts;
                $context['repair_slot_directions'] = $directions;
                $payload['repair_source'] = ['slots' => $repairSlots, 'text' => $sources, 'instruction' => $lengthBatch
                    ? '只修复这些场景的篇幅；其余场景只作上下文，不得改写或复制。'
                    : '只修复这些场景中被指出的句子；其余场景只作上下文，不得改写或复制。'];
                $payload['original_title'] = $draft['title'];
                $payload['surrounding_paragraphs'] = array_diff_key($draft['paragraphs'], array_flip($repairSlots));
                $payload['repair_measurement'] = $lengthBatch
                    ? ['slots' => $repairSlots, 'actual_characters' => $counts, 'target_characters' => $targetCount,
                        'required_change' => array_map(fn (int $count): int => $targetCount - $count, $counts), 'direction' => 'length', 'directions' => $directions,
                        'instruction' => '按directions分别处理各场景：write表示该场景在上次整章输出中被截断、尚未写出，按slot_plan从头写出完整场景；expand补足在场人物的对白、反应与行动后果，不重复其他场景事件；shorten删除重复描述、流程细节与非必要动作，保留关键行动和对白。各场景按自己的required_change净增或净删。']
                    : ['slots' => $repairSlots, 'actual_characters' => $counts, 'target_characters' => $targetCount,
                        'required_change' => 0, 'direction' => 'quality',
                        'instruction' => '这些场景字数都已合格，只改写previous_response_failure指出的句子：照搬细纲的改成人物言行或自然叙述，叙述里转述对白原话的删去转述；不增删情节，每个场景篇幅保持在原范围。'];
                $payload = array_intersect_key($payload, array_flip(['chapter_number', 'author_idea', 'writing_requirements', 'rule_catalog',
                    'count_rule', 'previous_response_failure', 'original_title', 'surrounding_paragraphs', 'budget', 'slot_plan', 'draft_repair_slots', 'repair_source', 'repair_measurement', 'plan_sentences_to_avoid']));
            } elseif ($repairSlot !== null) {
                $slot = $repairSlot;
                // 单段修复默认低推理；供应商失败恢复时关闭推理，避免再次耗尽同一输出预算。
                $context['deepseek_reasoning_effort'] = isset($run->config['repair_max_output_tokens']) ? 'low' : (data_get($run->snapshot, 'recovery.parent_stop_reason') === 'provider_failed' ? 'none' : 'low');
                $context['draft_repair_slot'] = $slot;
                $context['full_draft_budget'] = $budget;
                $context['budget'] = ContentExecutionContract::repairBudget($budget, $slot);
                $payload['budget'] = $context['budget'];
                $payload['slot_plan'] = [$slot => $payload['slot_plan'][$slot]];
                $payload['draft_repair_slot'] = $slot;
                // 最近完整单段即使字数未达标也可继续压缩，避免每次从更长的初稿重做。
                $repairSource = $recovery['repair']['paragraphs'][$slot] ?? $draft['paragraphs'][$slot];
                $payload['repair_source'] = ['slot' => $slot, 'text' => $repairSource, 'instruction' => '只修复此处完整场景；其余场景只作上下文，不得改写或复制。'];
                $payload['original_title'] = $draft['title'];
                $payload['surrounding_paragraphs'] = array_diff_key($draft['paragraphs'], [$slot => true]);
                $currentCount = ContentSchema::count(ContentExecutionContract::slotText($repairSource));
                $targetCount = intdiv($budget['min'] + $budget['max'], 2);
                $context['repair_current_count'] = $currentCount;
                // 字数在接受范围内而分段规则失败时只调格式，不能被误导成扩写或压缩；因整章合计越界选中的场景按原区间增删。
                [$lowest, $highest] = $byTotal ? [$budget['min'], $budget['max']] : ContentExecutionContract::acceptedLength($budget);
                $context['repair_direction'] = match (true) {
                    $repairSource === [] => 'write',
                    $currentCount > $highest => 'shorten',
                    $currentCount < $lowest => 'expand',
                    isset($quality[$slot]) => 'quality',
                    default => 'format',
                };
                $payload['repair_measurement'] = ['slot' => $slot, 'actual_characters' => $currentCount, 'target_characters' => $targetCount,
                    'required_change' => $context['repair_direction'] === 'format' ? 0 : $targetCount - $currentCount, 'direction' => $context['repair_direction'],
                    'instruction' => match ($context['repair_direction']) {
                        'shorten' => '本场景超长，只做压缩，删除重复描述、流程细节与非必要动作，保留已有关键行动和对白，不把后文动作提前写入。',
                        'expand' => '本场景过短，补足在场人物的对白、反应与行动后果，不重复前后场景事件。',
                        'write' => '本场景在上次整章输出中被截断、尚未写出，按slot_plan从头写出完整场景，与前后场景衔接。',
                        'quality' => '本场景字数合格，只改写previous_response_failure指出的句子：照搬细纲的改成人物言行或自然叙述，叙述里转述对白原话的删去转述；不增删情节。',
                        default => '本场景字数合格，只按previous_response_failure修正分段：对白独立成段，碎句合并为完整叙述段，不增删情节。',
                    }];
                // 篇幅修复需要细纲补写或取舍内容；文字问题修复只改句子，叙述字段换成须避开的原句清单。
                if ($context['repair_direction'] === 'quality') {
                    $payload = $this->withoutPlanProse($payload, $run->plan_data);
                }
                // 局部修复保留整份草稿作邻段上下文，不重复发送未来大纲、历史事件与全量设定。
                // 这些来源仍冻结在运行中，完成后整章检查会重新读取，不能借此跳过事实校验。
                $payload = array_intersect_key($payload, array_flip(['chapter_number', 'author_idea', 'writing_requirements', 'rule_catalog',
                    'count_rule', 'previous_response_failure', 'original_title', 'surrounding_paragraphs', 'budget', 'slot_plan', 'draft_repair_slot', 'repair_source', 'repair_measurement', 'plan_sentences_to_avoid']));
            } elseif ($wholeValid) {
                // 各场景都已合格时整份草稿直接采用，不再为已合格的草稿重新付费生成。
                $context['reused_draft'] = ['cost_log_id' => $recovery['draft']['cost_log_id'] ?? null, 'merged_stage_id' => $recovery['draft']['merged_stage_id'] ?? null,
                    'hash' => PlanningJson::hash($draft)];
            }
        }

        // 统一AI入口按此冻结预算组装并保存实际请求清单。
        if (isset($run->snapshot['context_policy'])) {
            $context['context_policy'] = $run->snapshot['context_policy'];
            $context['context_source'] = ['content_run_id' => $run->id, 'input_hash' => $run->input_hash, 'chapter_number' => $run->chapter->number];
        }

        // 作者登记重新采用的已保存修订响应：原样作为本步响应，仍走完整校验，不再发送请求。
        $reusedRevision = $run->next_step === 'revise' ? $this->pendingRevisionReuse($run) : null;
        if ($reusedRevision !== null) {
            $saved = ContentSchema::decode(CostLog::where('novel_id', $run->chapter->novel_id)->findOrFail($reusedRevision['cost_log_id'])->response_text);
            if (PlanningJson::hash($saved) !== $reusedRevision['response_hash']) {
                throw new InvalidArgumentException('已保存修订响应已变化');
            }
            $context['reused_revision'] = $reusedRevision;

            return ['payload' => $payload, 'context' => $context, 'base' => $saved];
        }
        // 已保存的推进检查同样原样复验，不重发检查请求。
        $reusedCheck = $run->next_step === 'check' ? $this->pendingCheckReuse($run) : null;
        if ($reusedCheck !== null) {
            $saved = ContentSchema::decode(CostLog::where('novel_id', $run->chapter->novel_id)->findOrFail($reusedCheck['cost_log_id'])->response_text);
            if (PlanningJson::hash($saved) !== $reusedCheck['response_hash']) {
                throw new InvalidArgumentException('已保存检查响应已变化');
            }
            $context['reused_check'] = $reusedCheck;

            return ['payload' => $payload, 'context' => $context, 'base' => $saved];
        }

        return ['payload' => $payload, 'context' => $context, 'base' => $recovery['draft']['response'] ?? null];
    }

    /** 修订响应的完整本地校验，执行器与“重新校验已保存修订”共用，规则一致。
     * @param  array<string, mixed>  $response
     * @param  array<string, mixed>  $request
     * @param  list<array<string, mixed>>  $droppedRanges
     * @return array{title: string, body: string}
     */
    private function revisionBody(array $response, ChapterVersion $source, array $request, array &$droppedRanges): array
    {
        // 没有问题编号的范围不是授权修订，丢弃并留档；其余范围仍按原契约严格校验。
        [$response, $droppedRanges] = ContentExecutionContract::authorizedRanges($response);
        // 范围只能落在所处理问题的附近，合计不超过约三分之一正文，防止修一句改半章。
        ContentExecutionContract::revisionScope($response, $request['context']['anchors'], $request['context']['findings']);
        // 替换文本与正文同样按段落列表校验分段规则，避免修订把对白重新塞回叙述段。
        $response = ContentExecutionContract::revisionText($response, $request['context']['budget']['complete_paragraphs'] ?? false);

        $revised = ContentSchema::body(['title' => $source->title, 'body' => ContentContinuationContract::revise($response, $source->body, $request['context']['findings'])]);
        // 替换文字复述了范围外相邻段已写过的动作或对白时，带着位置补发一次，不让重复流到检查再被判不合格。
        $repeats = self::introducedRepeats($source->body, $revised['body']);
        if ($repeats !== []) {
            throw new InvalidArgumentException('修订引入了重复原文：'.implode('；', $repeats).'。替换文字要接着前一段往下写，不要复述前后段已经写过的动作或对白');
        }

        return $revised;
    }

    /** 修订后新出现的连续相同原文（原稿里没有重复过的片段），按段对列出位置与片段，最多三处。
     * @return list<string>
     */
    public static function introducedRepeats(string $before, string $after): array
    {
        $found = [];
        foreach (ContentReadingAudit::inspect($after)['issues'] as $issue) {
            if ($issue['type'] !== 'repeated_text' || mb_substr_count($before, $issue['evidence'][0]['quote']) > 1) {
                continue;
            }
            $found[] = 'p'.$issue['evidence'][0]['paragraph'].'与p'.$issue['evidence'][1]['paragraph'].'都有「'.$issue['evidence'][0]['quote'].'」';
        }

        return array_slice($found, 0, 3);
    }

    /** 本运行内可按当前规则重新采用的已保存修订响应：从新到旧逐个复验，返回第一个通过的登记信息；都未通过时返回最近的失败原因。
     * 只考虑本运行已付费且供应商成功返回的修订请求，已登记采用过的响应不再重复采用。
     *
     * @return array{entry: ?array{stage_id: int, cost_log_id: int, response_hash: string}, error: ?string}
     */
    public function revalidatableRevision(ChapterGenerationRun $run): array
    {
        $source = $this->candidate($run);
        if ($source === null || $run->next_step !== 'revise') {
            return ['entry' => null, 'error' => '当前运行没有待修订的候选正文'];
        }
        $used = array_column(array_filter($run->control_history ?? [], fn (array $item): bool => ($item['action'] ?? null) === 'revalidate_revision'), 'stage_id');
        $request = $this->request($run, $source);
        $error = null;
        $stages = NovelStage::where('novel_id', $run->chapter->novel_id)->where('input->run_id', $run->id)->where('input->step', 'revise')
            ->where('status', StageStatus::Failed->value)->orderByDesc('id')->get();
        foreach ($stages as $stage) {
            if (in_array($stage->id, $used, true) || isset($stage->input['reused_revision'])) {
                continue;
            }
            $log = CostLog::where('novel_stage_id', $stage->id)->whereKey(data_get($stage->output, 'data.cost_log_id') ?? 0)->where('status', 'succeeded')->first();
            if ($log === null) {
                continue;
            }
            try {
                $response = ContentSchema::decode($log->response_text);
                $dropped = [];
                $this->revisionBody($response, $source, $request, $dropped);

                return ['entry' => ['stage_id' => $stage->id, 'cost_log_id' => $log->id, 'response_hash' => PlanningJson::hash($response)], 'error' => null];
            } catch (InvalidArgumentException $exception) {
                $error ??= $exception->getMessage();
            }
        }

        return ['entry' => null, 'error' => $error ?? '本运行没有可重新校验的已保存修订响应'];
    }

    /** 本运行内可按当前规则重新采用的已保存推进检查：从新到旧逐个复验，返回第一个通过的登记信息；都未通过时返回最近的失败原因。
     * 只采用针对当前候选正文、且供应商已经成功返回的检查，已登记采用过的响应不再重复采用。
     *
     * @return array{entry: ?array{stage_id: int, cost_log_id: int, response_hash: string}, error: ?string}
     */
    public function revalidatableCheck(ChapterGenerationRun $run): array
    {
        $source = $this->candidate($run);
        if ($source === null || $run->next_step !== 'check') {
            return ['entry' => null, 'error' => '当前运行没有待检查的候选正文'];
        }
        $used = array_column(array_filter($run->control_history ?? [], fn (array $item): bool => ($item['action'] ?? null) === 'revalidate_check'), 'stage_id');
        $request = $this->request($run, $source);
        $error = null;
        $stages = NovelStage::where('novel_id', $run->chapter->novel_id)->where('input->run_id', $run->id)->where('input->step', 'check')
            ->where('status', StageStatus::Failed->value)->orderByDesc('id')->get();
        foreach ($stages as $stage) {
            if (in_array($stage->id, $used, true) || isset($stage->input['reused_check']) || data_get($stage->input, 'body_hash') !== $source->body_hash) {
                continue;
            }
            $log = CostLog::where('novel_stage_id', $stage->id)->whereKey(data_get($stage->output, 'data.cost_log_id') ?? 0)->where('status', 'succeeded')->first();
            if ($log === null) {
                continue;
            }
            try {
                $response = ContentSchema::decode($log->response_text);
                $this->checkResult($response, $source->body, $run, $request['context']);

                return ['entry' => ['stage_id' => $stage->id, 'cost_log_id' => $log->id, 'response_hash' => PlanningJson::hash($response)], 'error' => null];
            } catch (InvalidArgumentException $exception) {
                $error ??= $exception->getMessage();
            }
        }

        return ['entry' => null, 'error' => $error ?? '本运行没有可重新校验的已保存检查响应'];
    }

    /** 已登记重新采用、但尚未被执行器消费的修订响应。 */
    private function pendingRevisionReuse(ChapterGenerationRun $run): ?array
    {
        $entry = collect($run->control_history ?? [])->last(fn (array $item): bool => ($item['action'] ?? null) === 'revalidate_revision');
        if ($entry === null || NovelStage::where('novel_id', $run->chapter->novel_id)->where('input->run_id', $run->id)->where('input->reused_revision->stage_id', $entry['stage_id'])->exists()) {
            return null;
        }

        return ['stage_id' => $entry['stage_id'], 'cost_log_id' => $entry['cost_log_id'], 'response_hash' => $entry['response_hash']];
    }

    /** 已登记重新采用、但尚未被执行器消费的推进检查响应。
     * @return array{stage_id: int, cost_log_id: int, response_hash: string}|null
     */
    private function pendingCheckReuse(ChapterGenerationRun $run): ?array
    {
        $entry = collect($run->control_history ?? [])->last(fn (array $item): bool => ($item['action'] ?? null) === 'revalidate_check');
        if ($entry === null || NovelStage::where('novel_id', $run->chapter->novel_id)->where('input->run_id', $run->id)->where('input->reused_check->stage_id', $entry['stage_id'])->exists()) {
            return null;
        }

        return ['stage_id' => $entry['stage_id'], 'cost_log_id' => $entry['cost_log_id'], 'response_hash' => $entry['response_hash']];
    }

    /** 修复依据的失败草稿：先取恢复运行冻结的草稿，再按本运行内继续修复的正文请求依次更新；只读不可变产物，不修改运行配置。
     * repair 是各场景最接近预算的一次单场景尝试，未通过也只作下次修复输入，绝不合入正文。
     *
     * @return array{draft: ?array<string, mixed>, repair: ?array<string, mixed>, validation_error: ?string, in_run: bool}|null
     */
    public function draftSource(ChapterGenerationRun $run): ?array
    {
        $draft = $run->config['recovery_draft'] ?? null;
        $repair = $run->config['recovery_repair'] ?? null;
        $error = $run->config['recovery_validation_error'] ?? null;
        $inRun = false;
        $stages = NovelStage::where('novel_id', $run->chapter->novel_id)->where('input->run_id', $run->id)->where('input->step', 'draft')
            ->where('status', StageStatus::Failed->value)->orderBy('id')->get();
        foreach ($stages as $stage) {
            $data = data_get($stage->output, 'data', []);
            if (($data['outcome'] ?? null) !== self::IN_RUN_REPAIR) {
                continue;
            }
            $error = $data['validation_error'] ?? $error;
            $log = CostLog::where('novel_stage_id', $stage->id)->whereKey($data['cost_log_id'] ?? 0)->where('status', 'succeeded')->first();
            $parts = $log?->structured_output['paragraphs'] ?? null;
            if (is_array($data['truncated_draft']['response'] ?? null)) {
                // 整章输出被截断：已完整的场景作为草稿保留，未写完的场景为空，下一次请求按细纲补写。
                $draft = ['cost_log_id' => $data['truncated_draft']['cost_log_id'], 'response' => $data['truncated_draft']['response']];
                $repair = null;
                $inRun = true;
            } elseif (is_array($data['repaired_draft']['response'] ?? null)) {
                // 修复已合入，其余场景逐字保留；多场景修复中未达标的场景按尝试保留，作下次修复输入。
                $draft = ['cost_log_id' => $data['cost_log_id'] ?? null, 'response' => $data['repaired_draft']['response'], 'merged_stage_id' => $stage->id, 'merged_hash' => $data['repaired_draft']['hash']];
                $repair = is_array($parts) && isset($data['repair_slots'])
                    ? self::closerAttempts(null, $draft['response'], $parts, $this->draftBudget($run), $log->id) : null;
                $inRun = true;
            } elseif (! isset($data['repair_slot'])) {
                // 整章草稿未通过时以该次完整响应为下次修复依据。
                if (is_array($parts)) {
                    $draft = ['cost_log_id' => $log->id, 'response' => $log->structured_output];
                    $repair = null;
                    $inRun = true;
                }
            } elseif (is_array($parts)) {
                // 修复本身未通过：保留原草稿，各场景只在更接近预算时更新下次修复输入。
                $repair = self::closerAttempts($repair, $draft['response'] ?? null, $parts, $this->draftBudget($run), $log->id);
            }
        }

        return $draft === null && $error === null ? null : ['draft' => $draft, 'repair' => $repair, 'validation_error' => $error, 'in_run' => $inRun];
    }

    /** 未合入正文的修复尝试按场景比较，只在更接近预算时取代此前的尝试或原草稿，作为下次修复输入；已合入草稿的场景不再记录。
     * 字数同样合格时取最近一次，分段或文字修正得以延续。
     *
     * @param  array<string, mixed>|null  $repair
     * @param  array<string, mixed>|null  $draftResponse
     * @param  array<string, mixed>  $parts
     * @param  array<string, mixed>  $budget
     * @return array<string, mixed>|null
     */
    public static function closerAttempts(?array $repair, ?array $draftResponse, array $parts, array $budget, int $costLogId): ?array
    {
        $distance = fn (array $paragraphs): int => ContentExecutionContract::lengthDistance(ContentSchema::count(ContentExecutionContract::slotText($paragraphs)), $budget);
        foreach ($parts as $slot => $paragraphs) {
            if (! in_array($slot, $budget['slots'], true) || ! is_array($paragraphs) || ! array_is_list($paragraphs) || ($draftResponse['paragraphs'][$slot] ?? null) === $paragraphs) {
                continue;
            }
            $previous = $repair['paragraphs'][$slot] ?? $draftResponse['paragraphs'][$slot] ?? null;
            if (! is_array($previous) || $distance($paragraphs) <= $distance($previous)) {
                $repair['paragraphs'][$slot] = $paragraphs;
                $repair['cost_log_id'] = $costLogId;
            }
        }

        return $repair;
    }

    /** 达到输出上限而截断的整章正文响应：取出已完整写出的场景，未写完的场景记为空列表；不是截断或没有完整场景时返回 null。
     *
     * @param  array<string, mixed>  $budget
     * @return array{cost_log_id: int, response: array{title: string, paragraphs: array<string, list<array<string, string>>>}, missing: list<string>}|null
     */
    public static function truncatedDraft(?CostLog $log, array $budget): ?array
    {
        $raw = $log?->raw_response;
        if ($log === null || ! is_array($raw) || data_get($raw, 'incomplete_details.reason') !== 'max_output_tokens' || ! is_string($log->response_text)) {
            return null;
        }
        $salvaged = ContentExecutionContract::salvageTruncated($log->response_text, $budget['slots']);

        return $salvaged === null ? null : ['cost_log_id' => $log->id, 'response' => ['title' => $salvaged['title'], 'paragraphs' => $salvaged['paragraphs']], 'missing' => $salvaged['missing']];
    }

    /** 本运行冻结细纲下的整章正文预算。
     * @return array<string, mixed>
     */
    private function draftBudget(ChapterGenerationRun $run): array
    {
        return ContentExecutionContract::budget($run->snapshot['novel']['chapter_length_policy'], $run->plan_data, $run->config['enable_fine_outline']);
    }

    /** 正文校验：篇幅与分段之外，启用单场景修复的当前协议运行还要求各场景没有照搬细纲、转述对白或写作说明，
     * 不合格时按同一错误前缀报告，由运行内逐场景修复处理，不再进入整章修订。
     *
     * @param  array<string, mixed>  $response
     * @param  array<string, mixed>  $budget
     * @return array{title: string, body: string}
     */
    private function draftBody(ChapterGenerationRun $run, array $response, array $budget, bool $openingRules = false): array
    {
        $data = ContentExecutionContract::body($response, $budget);
        if (self::draftQualityGate($run)) {
            $quality = ContentExecutionContract::slotQuality($response['paragraphs'], $budget['slots'], $run->plan_data, ContentQualityContract::characterNames($run->snapshot), $openingRules);
            if ($quality !== []) {
                throw new InvalidArgumentException('正文场景预算或格式无效：'.implode('；', array_merge(...array_values($quality))));
            }
        }

        return $data;
    }

    /** 文字问题修复不再发送细纲的叙述字段，避免模型改写时又从中抄句；改为列出全书细纲中会被判为照搬的分句。
     * 时间、地点、台词要点与推进点保留，修复仍有上下文。
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function withoutPlanProse(array $payload, ?array $plan): array
    {
        foreach ($payload['slot_plan'] as $slot => $scene) {
            $payload['slot_plan'][$slot] = array_diff_key($scene, array_flip(ContentQualityContract::PLAN_PROSE_FIELDS));
        }
        $avoid = ContentQualityContract::planFragments($plan);
        if ($avoid !== []) {
            $payload['plan_sentences_to_avoid'] = $avoid;
        }

        return $payload;
    }

    /** 正文阶段文字问题门禁只用于当前协议且能逐场景修复的运行；不能按场景修复的运行沿用整章修订。 */
    private static function draftQualityGate(ChapterGenerationRun $run): bool
    {
        return self::slotRepair($run) && ($run->config['version'] ?? null) === ContentExecutionContract::VERSION;
    }

    /** 独立检查结果；兑现点检查与开篇交代检查先取出单独校验，再交原检查契约，结论不受其影响。
     * @param  array<string, mixed>  $response
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function checkResult(array $response, string $body, ChapterGenerationRun $run, array $context): array
    {
        $review = null;
        if (isset($context['payoff_review'])) {
            // 只记录的字段不能让检查失败：缺失或格式不对时记为未检查。
            try {
                $review = OutlineRhythm::parseReview($response['payoff_review'] ?? null, ContentSchema::anchors($body));
            } catch (InvalidArgumentException $exception) {
                $review = ['delivery' => 'unchecked', 'reason' => $exception->getMessage(), 'evidence' => []];
            }
            unset($response['payoff_review']);
        }
        $milestone = null;
        if (isset($context['milestone_review'])) {
            try {
                $milestone = VolumeMilestones::parseReview($response['milestone_review'] ?? null, ContentSchema::anchors($body));
            } catch (InvalidArgumentException $exception) {
                $milestone = ['achievement' => 'unchecked', 'reason' => $exception->getMessage(), 'evidence' => []];
            }
            unset($response['milestone_review']);
        }
        $handoff = null;
        if (isset($context['handoff_review'])) {
            try {
                $handoff = ChapterHandoff::parse($response['handoff'] ?? null, in_array($context['handoff_review'], ['gestures', 'whereabouts'], true), $context['handoff_review'] === 'whereabouts');
            } catch (InvalidArgumentException $exception) {
                $handoff = ['unchecked' => true, 'reason' => $exception->getMessage()];
            }
            unset($response['handoff']);
        }
        $quality = null;
        if (isset($context['reading_quality'])) {
            $quality = ReadingQuality::parse($response['reading_quality'] ?? null) ?? ['scores' => [], 'top_fix' => '', 'unchecked' => true];
            unset($response['reading_quality']);
        }
        $emotions = null;
        if (isset($context['emotion_review'])) {
            $emotions = EmotionPalette::parse($response['emotions'] ?? null);
            unset($response['emotions']);
        }
        $opening = null;
        if (isset($context['opening_review'])) {
            try {
                $opening = OpeningBrief::parseReview($response['opening_review'] ?? null, $context['opening_review'], ContentSchema::anchors($body));
            } catch (InvalidArgumentException $exception) {
                $opening = OpeningBrief::unchecked($context['opening_review'], $exception->getMessage());
            }
            unset($response['opening_review']);
        }
        $advantage = null;
        if (isset($context['advantage_review'])) {
            try {
                $advantage = ProtagonistAdvantage::parseReviews($response['advantage_review'] ?? null, $context['advantage_review'], ContentSchema::anchors($body));
            } catch (InvalidArgumentException $exception) {
                $advantage = ProtagonistAdvantage::uncheckedAll($context['advantage_review'], $exception->getMessage());
            }
            unset($response['advantage_review']);
        }
        $relocated = [];
        if (is_array($response['continuity_issues'] ?? null) && array_is_list($response['continuity_issues'])) {
            [$response['continuity_issues'], $relocated] = ContentQualityContract::separateContinuityIssues($response['continuity_issues']);
        }
        $coherence = [];
        // 放进连贯性栏的章内自洽类型挪回来，和本来就写在 coherence_issues 里的一起解析。
        if (isset($context['coherence']) || $relocated !== []) {
            $rawCoherence = $response['coherence_issues'] ?? null;
            if ($relocated !== []) {
                $rawCoherence = [...(is_array($rawCoherence) ? array_values($rawCoherence) : []), ...$relocated];
            }
            $coherence = ChapterCoherence::parse($rawCoherence, ContentSchema::anchors($body), $body);
            unset($response['coherence_issues']);
        }
        if (isset($context['coherence'])) {
            // 兑现力度是主观判断：只送一次修订，修过之后仍不足只记录，不让生产卡住。
            $revised = ChapterCoherence::payoffRevised($run->chapter_id);
            $weak = $revised ? null : ChapterCoherence::weakPayoff($review, $context['coherence']['strict'], ContentSchema::anchors($body), $body);
            if ($weak !== null) {
                $coherence[] = $weak;
            }
        }
        // 开头没演完上一章场面：缺字段或证据不在前八段都记为推进不足，不让检查因结构失败。
        if (isset($context['unfinished_opening'])) {
            $bridge = ChapterHandoff::bridgeIssue($response['opening_bridge'] ?? null, ContentSchema::anchors($body), $body, $context['unfinished_opening']);
            unset($response['opening_bridge']);
            if ($bridge !== null) {
                $coherence[] = $bridge;
            }
        }
        // 上一章约定明早，本章天亮后仍说明早：程序直接记时序倒退，不靠模型自觉。
        if (isset($context['handoff_review'])) {
            $previous = is_array($context['previous_handoff'] ?? null) && $context['previous_handoff'] !== [] ? $context['previous_handoff'] : null;
            $stale = ChapterHandoff::staleMorningIssue($body, ContentSchema::anchors($body), $previous, is_string($context['previous_ending'] ?? null) ? $context['previous_ending'] : null, is_array($handoff) && ! isset($handoff['unchecked']) ? $handoff : null);
            if ($stale !== null) {
                $coherence[] = $stale;
            }
        }
        $data = ContentContinuationContract::check($response, $body, array_column($run->snapshot['source_chapter']['progression_points'], 'id'), $context['rules'], $context['findings']);
        // 章内矛盾和兑现不足并入连贯性问题，本章送修订。
        if ($coherence !== []) {
            $data['continuity_issues'] = [...($data['continuity_issues'] ?? []), ...$coherence];
            if (($data['verdict'] ?? null) === 'pass') {
                $data['verdict'] = 'insufficient';
            }
        }

        return [...$data, ...($review === null ? [] : ['payoff_review' => $review]), ...($milestone === null ? [] : ['milestone_review' => [...$milestone, 'scope' => $context['milestone_review']['scope'], 'title' => $context['milestone_review']['title'], 'ending_state' => $context['milestone_review']['ending_state']]]), ...($opening === null ? [] : ['opening_review' => $opening]), ...($advantage === null ? [] : ['advantage_review' => $advantage]), ...($handoff === null ? [] : ['handoff' => $handoff]), ...($emotions === null ? [] : ['emotions' => $emotions]), ...($quality === null ? [] : ['reading_quality' => $quality])];
    }

    /** 细纲解析。冻结了场景承接的新运行另有两处兜底，都不让生产停下：
     * 模型漏掉 hook_transition 时按章纲钩子补上；为钩子位置重排的那一次不合格时，退回采用上一份（只是钩子位置不理想的）细纲。
     *
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>
     */
    private function finePlan(ChapterGenerationRun $run, array $response): array
    {
        $parse = fn (array $data): array => ContentExecutionContract::fine($data, array_column($run->snapshot['source_chapter']['progression_points'], 'id'), $run->snapshot['novel']['chapter_length_policy'],
            ($run->config['scene_state'] ?? false) === true, self::styleRules($run), self::sceneTransition($run));
        if (! self::sceneTransition($run)) {
            $plan = $parse($response);
        } else {
            try {
                $plan = $parse($this->withHookTransition($run, $response));
            } catch (InvalidArgumentException $exception) {
                $previous = $this->hookRetrySource($run);
                if ($previous === null) {
                    throw $exception;
                }
                $plan = $parse($this->withHookTransition($run, $previous));
            }
        }
        $opening = $run->snapshot['unfinished_opening'] ?? null;
        if (is_array($opening) && is_array($plan['scenes'][0] ?? null)) {
            ChapterHandoff::assertOpeningScene($plan['scenes'][0], $opening);
        }

        return $plan;
    }

    /** 模型漏掉钩子转折时按章纲补上：触发取章纲钩子，完成状态取最后一场的变化，承接本章全部推进点。
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>
     */
    private function withHookTransition(ChapterGenerationRun $run, array $response): array
    {
        if (array_key_exists('hook_transition', $response) || ! is_array($response['scenes'] ?? null) || $response['scenes'] === []) {
            return $response;
        }
        $hook = (string) ($run->snapshot['source_chapter']['hook'] ?? '');
        $last = end($response['scenes']);

        return [...$response, 'hook_transition' => ['completed_state' => is_array($last) && is_string($last['change'] ?? null) ? $last['change'] : $hook,
            'trigger' => $hook, 'next_question' => $hook, 'point_ids' => array_column($run->snapshot['source_chapter']['progression_points'], 'id')]];
    }

    /** 本运行里因钩子位置送去重排的那份细纲响应；没有时为 null。
     * @return array<string, mixed>|null
     */
    private function hookRetrySource(ChapterGenerationRun $run): ?array
    {
        $stage = NovelStage::where('novel_id', $run->chapter->novel_id)->where('input->run_id', $run->id)->where('input->step', 'fine')->orderByDesc('id')->get()
            ->first(fn (NovelStage $stage): bool => data_get($stage->output, 'data.outcome') === self::IN_RUN_REPAIR
                && str_starts_with((string) data_get($stage->output, 'data.validation_error'), ContentExecutionContract::PLAN_HOOK_ERROR));
        $log = $stage === null ? null : CostLog::where('novel_stage_id', $stage->id)->whereKey(data_get($stage->output, 'data.cost_log_id') ?? 0)->where('status', 'succeeded')->first();

        return $log === null ? null : ContentSchema::decode($log->response_text);
    }

    /** 运行是否冻结了场景承接。 */
    public static function sceneTransition(ChapterGenerationRun $run): bool
    {
        return ($run->config['scene_transition'] ?? null) === ContentExecutionContract::SCENE_TRANSITION;
    }

    /** 运行是否冻结了当前文风规则；旧运行没有该值，保持原协议。 */
    public static function styleRules(ChapterGenerationRun $run): bool
    {
        return ($run->config['style_rules'] ?? null) === ContentStyleRules::VERSION;
    }

    /** 按冻结的模型能力或验收分支启用单场景修复，与恢复运行的判定一致。 */
    private static function slotRepair(ChapterGenerationRun $run): bool
    {
        return (bool) ($run->config['slot_repair'] ?? false) || isset($run->snapshot['acceptance_branch']);
    }

    /** 未通过时在已授权额度内继续修复：正文篇幅或分段须启用单场景修复；修订段落格式与细纲action过长每次运行只补发一次。修复后仍须留一次推进检查的请求与执行额度。 */
    private function canRepairInRun(ChapterGenerationRun $run, Novel $novel, ?string $error, string $step): bool
    {
        if ($error === null || ! $this->hasRepairQuota($run, $novel)) {
            return false;
        }

        return match ($step) {
            'draft' => self::slotRepair($run) && preg_match('/^正文(场景|单段)预算或格式无效/u', $error) === 1,
            // 修订的范围、问题编号、改动与格式规则未通过时都可补发一次；模型不一致不是修订内容问题。
            'revise' => ! str_starts_with($error, '响应模型') && $this->inRunRetry($run, 'revise', true) === null,
            // 细纲把正文写进action、钩子没排进最后一场，或第一场没接上一章未完场面时，补发一次。
            'fine' => (str_starts_with($error, ContentExecutionContract::PLAN_ACTION_ERROR) || str_starts_with($error, ContentExecutionContract::PLAN_HOOK_ERROR) || str_starts_with($error, ChapterHandoff::BRIDGE_ERROR)) && $this->inRunRetry($run, 'fine', true) === null,
            default => false,
        };
    }

    /** 再发一次请求后仍够做一次推进检查。 */
    private function hasRepairQuota(ChapterGenerationRun $run, Novel $novel): bool
    {
        return $run->requests_used + 2 <= $run->request_limit && $novel->execution_count + 2 <= $novel->max_execution_count;
    }

    /** 本运行内该步骤最近一次需要补发的请求：返回其错误；$any 为真时返回任何一次已补发记录，用于限制每次运行只补发一次。 */
    private function inRunRetry(ChapterGenerationRun $run, string $step, bool $any = false): ?string
    {
        $stages = NovelStage::where('novel_id', $run->chapter->novel_id)->where('input->run_id', $run->id)->where('input->step', $step)->orderByDesc('id')->get();
        foreach ($stages as $stage) {
            if (data_get($stage->output, 'data.outcome') === self::IN_RUN_REPAIR) {
                return (string) data_get($stage->output, 'data.validation_error');
            }
            if (! $any) {
                return null;
            }
        }

        return null;
    }

    /** 失败草稿的字段与当前预算槽位完全一致、且每个槽位都是段落列表时才能逐场景修复。
     * @param  list<string>  $slots
     */
    private static function sameSlots(mixed $paragraphs, array $slots): bool
    {
        if (! is_array($paragraphs) || array_filter($paragraphs, fn (mixed $slot): bool => ! is_array($slot) || ! array_is_list($slot)) !== []) {
            return false;
        }
        $keys = array_keys($paragraphs);
        sort($keys);
        sort($slots);

        return $keys === $slots;
    }

    /** 单次领用先提交费用所需来源；HTTP绝不处于业务事务内。 */
    public function runStep(int $id, string $token, AiTextGenerationService $ai): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new InvalidArgumentException('正文请求不能处于外层事务');
        }
        $reference = ChapterGenerationRun::find($id);
        if ($reference === null) {
            return;
        }
        if (($reference->config['version'] ?? null) !== ContentExecutionContract::VERSION) {
            Log::notice('旧正文协议消息只读拒绝，须显式恢复为新协议', ['run_id' => $id]);

            return;
        }
        $claim = DB::transaction(function () use ($id, $token): ?array {
            $reference = ChapterGenerationRun::findOrFail($id);
            $novel = Novel::lockForUpdate()->findOrFail($reference->chapter->novel_id);
            $run = ChapterGenerationRun::lockForUpdate()->findOrFail($id);
            if ($run->status !== 'pending' || $run->invocation_id !== $token || $novel->status !== NovelStatus::Pending) {
                return null;
            }
            try {
                $this->validate($run);
                $version = $this->candidate($run);
                $request = $this->request($run, $version);
            } catch (Throwable) {
                $this->stop($run, $novel, 'invalid_contract');

                return null;
            }
            $reuse = isset($request['context']['reused_draft']) || isset($request['context']['reused_revision']) || isset($request['context']['reused_check']);
            // 修订格式补发须在新建阶段之前判定，否则会被当成第二次修订，也不另计修订次数。
            $formatRetry = $run->next_step === 'revise' && $this->inRunRetry($run, 'revise') !== null;
            // 阅读重写和文风润色不占用那一次检查失败修订，也不增加修订计数，避免把后面真正的检查失败挡掉。
            $extraPass = $run->next_step === 'revise' && ! $reuse && ! $formatRetry && $this->pendingExtraPass($run);
            if (! $reuse && ($run->requests_used >= $run->request_limit || $novel->execution_count >= $novel->max_execution_count)) {
                $this->stop($run, $novel, 'execution_limit');

                return null;
            }
            if ($novel->stages()->where('status', 'running')->exists() || CostLog::where('novel_id', $novel->id)->storyRequests()->where('status', 'pending')->exists()
                || ($run->next_step === 'revise' && ! $reuse && ! ($formatRetry ? $this->hasRepairQuota($run, $novel) : ($this->canRevise($run) || $extraPass)))) {
                $this->stop($run, $novel, 'retry_limit');

                return null;
            }
            $step = $run->next_step;
            $stageType = $step === 'fine' ? Stage::FineOutline : Stage::Content;
            $stage = NovelStage::create(['novel_id' => $novel->id, 'stage' => $stageType, 'status' => StageStatus::Running,
                'execution_count' => (int) $novel->stages()->where('stage', $stageType->value)->max('execution_count') + 1,
                'input' => ['pipeline' => ['version' => ContentExecutionContract::VERSION], 'run_id' => $run->id, 'step' => $step, 'invocation_id' => $token,
                    'input_hash' => $run->input_hash, 'version_id' => $version?->id, 'body_hash' => $version?->body_hash, 'request_ordinal' => $run->requests_used + 1,
                    // C04组装前来源摘要与供应商实际用户提示摘要分别保存。
                    (isset($request['context']['context_policy']) ? 'source_payload_hash' : 'payload_hash') => PlanningJson::hash($request['payload']),
                    ...(isset($request['context']['reused_draft']) ? ['reused_draft' => $request['context']['reused_draft']] : []),
                    ...(isset($request['context']['reused_revision']) ? ['reused_revision' => $request['context']['reused_revision']] : []),
                    ...(isset($request['context']['reused_check']) ? ['reused_check' => $request['context']['reused_check']] : [])], 'started_at' => now()]);
            // 采用已合格的保存草稿不发送请求，不占用运行请求额度和小说执行次数。
            $run->update(['status' => 'running', 'requests_used' => $run->requests_used + ($reuse ? 0 : 1), 'retry_count' => $run->retry_count + ($step === 'revise' && ! $formatRetry && ! $reuse && ! $extraPass ? 1 : 0)]);
            $novel->update(['status' => NovelStatus::Running, 'current_stage' => $stageType, 'execution_count' => $novel->execution_count + ($reuse ? 0 : 1)]);
            $run->chapter->update(['status' => $step === 'check' ? ChapterStatus::Checking : ChapterStatus::Generating]);

            return [$run, $novel, $version, $stage, $request];
        });
        if ($claim === null) {
            return;
        }
        [$run, $novel, $source, $stage, $request] = $claim;
        $step = $run->next_step;
        $log = null;
        $data = null;
        $failure = null;
        $error = null;
        $started = hrtime(true);
        $repairedDraft = null;
        $droppedRanges = [];
        $reusedDraft = $request['context']['reused_draft'] ?? null;
        $reusedRevision = $request['context']['reused_revision'] ?? null;
        $reusedCheck = $request['context']['reused_check'] ?? null;
        $truncatedDraft = null;
        try {
            $tokens = isset($request['context']['draft_repair_slot']) ? ($run->config['repair_max_output_tokens'] ?? $run->config['max_output_tokens']) : $run->config['max_output_tokens'];
            if ($step === 'fine') {
                $tokens = $run->config['fine_max_output_tokens'] ?? $tokens;
            }
            // 首次正文的推理容量只来自新运行冻结配置，单段修复仍使用独立预算。
            if ($step === 'draft' && ! isset($request['context']['draft_repair_slot'])) {
                $tokens = $run->config['draft_max_output_tokens'] ?? $tokens;
            }
            // 多场景合并修复要输出多个完整场景，按整章正文容量放行，避免单段预算截断。
            if ($step === 'draft' && count($request['context']['draft_repair_slots'] ?? []) > 1) {
                $tokens = max($tokens, $run->config['draft_max_output_tokens'] ?? $tokens);
            }
            if ($step === 'revise') {
                $tokens = $run->config['revision_max_output_tokens'] ?? $tokens;
            }
            if ($step === 'check') {
                $tokens = $run->config['check_max_output_tokens'] ?? $tokens;
            }
            if (isset($request['context']['reused_draft']) || isset($request['context']['reused_revision']) || isset($request['context']['reused_check'])) {
                // 冻结在运行配置中的合格草稿原样采用，费用记录仍在原请求，不另行调用模型。
                $response = $request['base'];
            } else {
                $options = TextRequestOptions::executionChapter($step, $run->config['temperature'], $request['context'], $tokens);
                $model = self::stepModel($run, $step);
                $log = $ai->generate('本次步骤 '.$step.'；冻结输入：'.PlanningJson::encode($request['payload']), 'real', $model, $novel->id, $stage->id, 'b04-'.$step.'-prompt-v17', $options);
                if (preg_match('/^'.preg_quote($model, '/').'(-\d{4}-\d{2}-\d{2})?$/D', $log->model ?? '') !== 1) {
                    throw new InvalidArgumentException('响应模型与冻结模型不一致');
                }
                $response = ContentSchema::decode($log->response_text);
            }
            if ($step === 'draft' && isset($request['context']['draft_repair_slot'])) {
                // 多场景修复逐场景合入合格的替换，未达标的场景保留原文留待下次修复，不因一个场景而丢掉其余进展。
                $repairedDraft = isset($request['context']['draft_repair_slots'])
                    ? ContentExecutionContract::mergePassingRepairs($request['base'], $response, $request['context']['full_draft_budget'], $request['context']['draft_repair_slots'])
                    : ContentExecutionContract::mergeParagraphRepair($request['base'], $response, $request['context']['full_draft_budget'], $request['context']['draft_repair_slot']);
                $response = $repairedDraft;
            }
            $data = match ($step) {
                'fine' => $this->finePlan($run, $response),
                // 章首以时间起句只拦首稿一次：修复响应不再据此判定，没有修复额度时直接接受。
                'draft' => $this->draftBody($run, $response, $request['context']['full_draft_budget'] ?? $request['context']['budget'],
                    self::styleRules($run) && ! isset($request['context']['draft_repair_slot']) && $this->hasRepairQuota($run, $novel)),
                'revise' => $this->revisionBody($response, $source, $request, $droppedRanges),
                'check' => $this->checkResult($response, $source->body, $run, $request['context']),
            };
            if ($step === 'fine') {
                ContentExecutionContract::budget($run->snapshot['novel']['chapter_length_policy'], $data, true);
                // 章末钩子没排进最后一场时，在运行内重排一次细纲；已重排过或额度不够就照常接受，不让生产停下。
                $hookProblem = ContentExecutionContract::hookPlacementProblem($data);
                if ($hookProblem !== null && $this->inRunRetry($run, 'fine', true) === null && $this->hasRepairQuota($run, $novel)) {
                    throw new InvalidArgumentException($hookProblem);
                }
            }
        } catch (AiGenerationException $exception) {
            $log = $exception->costLogId === null ? null : CostLog::find($exception->costLogId);
            // 上下文容量与预算拦截都发生在请求前，保留原因，不当作供应商失败。
            $budget = in_array($exception->category, ['budget_exhausted', 'budget_price_unknown'], true);
            // 供应商明确返回402（余额不足）单独标出，提示充值后恢复，不归入可自动重试的供应商失败。
            $failure = match (true) {
                $exception->category === 'context_capacity' => 'context_capacity',
                $budget => 'budget_exhausted',
                $exception->status === 'unknown' => 'unknown',
                $exception->category === 'http_402' => 'insufficient_balance',
                $exception->category === 'output_truncated' => 'output_truncated',
                default => 'provider_failed',
            };
            $error = in_array($exception->category, ['context_capacity', 'output_truncated'], true) || $budget ? $exception->getMessage() : null;
            // 整章正文被截断时保留已完整写出的场景，未写完的场景在额度内逐场景补写，不重写整章。
            if ($failure === 'output_truncated' && $step === 'draft' && ! isset($request['context']['draft_repair_slot'])) {
                $truncatedDraft = self::truncatedDraft($log, $request['context']['budget']);
                if ($truncatedDraft !== null) {
                    $error = '正文输出达到Token上限被截断：已保留完整场景'.(implode('、', array_diff($request['context']['budget']['slots'], $truncatedDraft['missing'])) ?: '无')
                        .'，未写完的场景'.implode('、', $truncatedDraft['missing']).'需按细纲补写。';
                }
            }
        } catch (Throwable $exception) {
            // 采用已保存响应时没有新请求：复验失败同样归为响应结构无效。
            $failure = $log?->status === 'succeeded' || $reusedDraft !== null || $reusedRevision !== null || $reusedCheck !== null ? 'invalid_schema' : (CostLog::where('novel_stage_id', $stage->id)->exists() ? 'unknown' : 'audit_failed');
            $error = $exception instanceof InvalidArgumentException ? $exception->getMessage() : '本地处理异常，保留证据后显式恢复';
            // 本地异常原样记日志，便于定位；不写进运行结果，避免泄露内部细节。
            if (! $exception instanceof InvalidArgumentException) {
                Log::warning('正文步骤本地处理异常', ['run_id' => $id, 'step' => $step, 'exception' => $exception::class, 'message' => mb_substr($exception->getMessage(), 0, 500), 'at' => $exception->getFile().':'.$exception->getLine(),
                    'trace' => array_map(fn (array $frame): string => basename($frame['file'] ?? '').':'.($frame['line'] ?? '').' '.($frame['class'] ?? '').'::'.$frame['function'], array_slice($exception->getTrace(), 0, 8))]);
            }
        }
        try {
            $repairSlot = $request['context']['draft_repair_slot'] ?? null;
            $repairSlots = $request['context']['draft_repair_slots'] ?? null;
            $next = DB::transaction(function () use ($id, $token, $stage, $source, $step, $data, $failure, $error, $log, $started, $repairedDraft, $droppedRanges, $reusedDraft, $reusedRevision, $reusedCheck, $repairSlot, $repairSlots, $truncatedDraft): bool {
                $reference = ChapterGenerationRun::findOrFail($id);
                $novel = Novel::lockForUpdate()->findOrFail($reference->chapter->novel_id);
                $run = ChapterGenerationRun::lockForUpdate()->findOrFail($id);
                $stage = NovelStage::lockForUpdate()->findOrFail($stage->id);
                if ($run->status !== 'running' || $run->invocation_id !== $token || $stage->status !== StageStatus::Running) {
                    return false;
                }
                $this->validate($run);
                if ($this->candidate($run)?->id !== $source?->id) {
                    throw new InvalidArgumentException('请求期间候选发生变化');
                }
                $stop = $failure;
                // 篇幅或分段未通过时，在已授权额度内继续修复，不再一次失败就停下等待手动恢复。
                $repairInRun = ($failure === 'invalid_schema' && $this->canRepairInRun($run, $novel, $error, $step))
                    || ($truncatedDraft !== null && self::slotRepair($run) && $this->hasRepairQuota($run, $novel));
                if ($repairInRun) {
                    $stop = null;
                }
                $output = ['step' => $step, 'cost_log_id' => $log?->id, 'result' => $data, 'validation_error' => $error];
                if ($droppedRanges !== []) {
                    $output['dropped_ranges'] = $droppedRanges;
                }
                if ($reusedDraft !== null) {
                    $output['reused_draft'] = $reusedDraft;
                }
                if ($reusedRevision !== null) {
                    $output['reused_revision'] = $reusedRevision;
                }
                if ($reusedCheck !== null) {
                    $output['reused_check'] = $reusedCheck;
                }
                if ($repairedDraft !== null) {
                    $output['repaired_draft'] = ['response' => $repairedDraft, 'hash' => PlanningJson::hash($repairedDraft), 'source_input_hash' => $run->input_hash];
                }
                if ($repairSlot !== null) {
                    $output['repair_slot'] = $repairSlot;
                }
                if ($repairSlots !== null) {
                    $output['repair_slots'] = $repairSlots;
                }
                if ($truncatedDraft !== null) {
                    $output['truncated_draft'] = $truncatedDraft;
                }
                if ($repairInRun) {
                    $run->next_step = $step;
                } elseif ($stop === null && $step === 'fine') {
                    $run->plan_data = $data;
                    $run->fine_stage_id = $stage->id;
                    $run->next_step = 'draft';
                } elseif ($stop === null && in_array($step, ['draft', 'revise'], true)) {
                    // 冻结了章纲章名的运行：首稿用章纲（含作者修订）的章名，不用模型自拟的，避免近章章名雷同。
                    if ($step === 'draft' && ($run->config['chapter_title'] ?? null) === self::OUTLINE_TITLE && filled($run->snapshot['source_chapter']['title'] ?? null)) {
                        $data['title'] = $run->snapshot['source_chapter']['title'];
                    }
                    $version = ChapterVersion::create(['chapter_id' => $run->chapter_id, 'run_id' => $run->id, 'source_stage_id' => $stage->id, 'parent_version_id' => $source?->id,
                        'version' => (int) ChapterVersion::where('chapter_id', $run->chapter_id)->max('version') + 1, 'title' => $data['title'], 'body' => $data['body'],
                        'body_hash' => hash('sha256', $data['body']), 'character_count' => ContentSchema::count($data['body']), 'count_version' => ContentSchema::COUNT_VERSION, 'created_at' => now()]);
                    $run->chapter->update(['title' => $version->title, 'current_candidate_version_id' => $version->id, 'progression_result' => null, 'status' => ChapterStatus::Checking]);
                    // 不能逐场景修复的运行，首稿章首以时间起句时在修订额度内送一次修订；修订后的正文不再据此送修。
                    // 禁用词与对白称谓不分是否逐场景修复：首稿（含修复后合成的首稿）完成时只要还能修订就查一次。
                    $issues = $this->qualityIssues($run, $version->body, $step === 'draft' && ! self::draftQualityGate($run) && $this->canRevise($run), $step === 'draft' && $this->canRevise($run));
                    $output += ['version_id' => $version->id, 'quality_issues' => $issues, 'reading_audit' => ContentReadingAudit::inspect($version->body),
                        'readability' => ContentReadabilityMetrics::measure($version->body)];
                    if ($issues !== [] || $source?->body_hash === $version->body_hash) {
                        $run->next_step = 'revise';
                        $stop = $this->canRevise($run) ? null : 'body_quality_insufficient';
                    } else {
                        $run->next_step = 'check';
                    }
                } elseif ($stop === null) {
                    $check = ChapterProgressionCheck::create(['chapter_id' => $run->chapter_id, 'version_id' => $source->id, 'source_stage_id' => $stage->id,
                        'body_hash' => $source->body_hash, 'verdict' => $data['verdict'], 'result' => $data, 'created_at' => now()]);
                    $run->chapter->update(['progression_result' => ['check_id' => $check->id, 'version_id' => $source->id, 'body_hash' => $source->body_hash, ...$data],
                        'status' => $data['verdict'] === 'pass' ? ChapterStatus::Draft : ChapterStatus::RevisionRequired]);
                    $run->next_step = 'revise';
                    $stop = match ($data['verdict']) {
                        'pass' => 'awaiting_review', 'blocked' => 'blocked', default => $this->canRevise($run) ? null : 'retry_limit',
                    };
                    // 作者只重新检查或采用已保存检查时，通过只记下结论，不再改当前正文。
                    $recoveryPass = $data['verdict'] === 'pass' && self::recoveryCheckOf($run, $source->body_hash);
                    // 检查通过但开篇交代不足：每个运行在修订额度内补写一次，补写后的复查只记录。
                    if ($stop === 'awaiting_review' && ! $recoveryPass && ($run->config['opening_revision'] ?? null) === OpeningBrief::REVISION_VERSION
                        && OpeningBrief::revisionFindings($data['opening_review'] ?? [], []) !== [] && ! self::openingRevised($run) && $this->canRevise($run)) {
                        $run->control_history = [...$run->control_history, ['action' => 'opening_revision', 'body_hash' => $source->body_hash, 'at' => now()->toIso8601String()]];
                        $stop = null;
                    }
                    // 检查通过但本章安排的优势没用上：每个运行补写一次。只提来历不算用上；消息失手则保留，不改回去。用上过的后面碰到还要再用。
                    if ($stop === 'awaiting_review' && ! $recoveryPass && ($run->config['protagonist_advantage'] ?? null) === ProtagonistAdvantage::VERSION
                        && ProtagonistAdvantage::revisionFindings(is_array($data['advantage_review'] ?? null) ? $data['advantage_review'] : []) !== []
                        && ! self::advantageRevised($run) && $this->canRevise($run)) {
                        $run->control_history = [...$run->control_history, ['action' => 'advantage_revision', 'body_hash' => $source->body_hash, 'at' => now()->toIso8601String()]];
                        $stop = null;
                    }
                    // 检查已经通过：先补开篇，再按阅读分重写一次，最后按文风润色一次。同一轮只做一件，下一轮检查再做下一件。
                    if ($stop === 'awaiting_review' && ! $recoveryPass) {
                        $continuation = $this->continuationAfterPass($run, $data, $source->body_hash);
                        if ($continuation !== null) {
                            $run->control_history = [...$run->control_history, $continuation];
                            $stop = null;
                        }
                    }
                    if ($stop === 'awaiting_review') {
                        $novel->progress = $run->config['enable_fine_outline'] ? '66.67' : '60.00';
                        $run->next_step = 'check';
                    }
                }
                $stage->update(['status' => ! $repairInRun && ($stop === null || $stop === 'awaiting_review') ? StageStatus::Completed : StageStatus::Failed,
                    'output' => ['simulation' => false, 'stage' => $stage->stage->value, 'data' => [...$output, 'outcome' => $repairInRun ? self::IN_RUN_REPAIR : $stop]],
                    'error_message' => $repairInRun ? $failure : ($stop === 'awaiting_review' ? null : $stop), 'cost' => $log?->only(['billing_status', 'currency', 'estimated_cost', 'actual_cost']),
                    'duration_ms' => (int) ((hrtime(true) - $started) / 1000000), 'finished_at' => now()]);
                // 已成功返回的产物先保存，再阻止下一步继续消费额度。
                if ($stop === null && $novel->pause_requested) {
                    $stop = 'user_paused';
                }
                $run->status = $stop === null ? 'pending' : ($stop === 'awaiting_review' ? 'completed' : 'paused');
                $run->stop_reason = $stop;
                $run->invocation_id = (string) Str::uuid7();
                $run->saveOrFail();
                $novel->status = $stop === null ? NovelStatus::Pending : NovelStatus::Paused;
                $novel->current_stage = Stage::Content;
                $novel->saveOrFail();

                return $stop === null;
            });
        } catch (Throwable) {
            $this->interrupted($id, $token);

            return;
        }
        if ($next) {
            $this->dispatch(ChapterGenerationRun::findOrFail($id));
        } else {
            // “保存并重新提交”的人工候选：检查通过后接着一键提交。
            app(ContentGenerationService::class)->continueAutoSubmit($id);
        }
    }

    /** 本步骤使用的模型：冻结了正文模型的运行，首稿（含场景修复）与修订用正文模型；冻结了细纲模型的运行，细纲用细纲模型；检查用主模型。 */
    public static function stepModel(ChapterGenerationRun $run, string $step): string
    {
        return match (true) {
            in_array($step, ['draft', 'revise'], true) && filled($run->config['draft_model'] ?? null) => $run->config['draft_model'],
            $step === 'fine' && filled($run->config['fine_model'] ?? null) => $run->config['fine_model'],
            default => $run->config['model'],
        };
    }

    /** 这次通过来自作者对当前候选的恢复检查。恢复之后若已写出新正文，随后的通过仍按原规则继续。 */
    private static function recoveryCheckOf(ChapterGenerationRun $run, string $bodyHash): bool
    {
        foreach (array_reverse($run->control_history ?? []) as $control) {
            if (! in_array($control['action'] ?? null, ['recheck', 'revalidate_check'], true)) {
                continue;
            }
            if (is_string($control['body_hash'] ?? null)) {
                return $control['body_hash'] === $bodyHash;
            }
            $version = ChapterVersion::where('chapter_id', $run->chapter_id)->where('body_hash', $bodyHash)->first();

            return $version !== null && $version->created_at !== null && isset($control['at'])
                && $version->created_at->getTimestamp() <= strtotime((string) $control['at']);
        }

        return false;
    }

    /** 本运行是否已经为开篇交代送过修订。 */
    private static function openingRevised(ChapterGenerationRun $run): bool
    {
        return collect($run->control_history)->contains(fn (array $control): bool => ($control['action'] ?? null) === 'opening_revision');
    }

    /** 当前正文正是为开篇交代送修订的那一版：修订请求据此列出补写项。 */
    private static function openingRevisionRequested(ChapterGenerationRun $run, ?ChapterVersion $version): bool
    {
        return self::passRequested($run, $version, 'opening_revision');
    }

    /** 本运行是否已经为主角优势送过修订。 */
    private static function advantageRevised(ChapterGenerationRun $run): bool
    {
        return collect($run->control_history)->contains(fn (array $control): bool => ($control['action'] ?? null) === 'advantage_revision');
    }

    /** 当前正文正是为主角优势送修订的那一版。 */
    private static function advantageRevisionRequested(ChapterGenerationRun $run, ?ChapterVersion $version): bool
    {
        return self::passRequested($run, $version, 'advantage_revision');
    }

    /** 当前正文正是为此额外修订送出的那一版。 */
    private static function passRequested(ChapterGenerationRun $run, ?ChapterVersion $version, string $action): bool
    {
        return $version !== null && collect($run->control_history)->contains(fn (array $control): bool => ($control['action'] ?? null) === $action && ($control['body_hash'] ?? null) === $version->body_hash);
    }

    /** 检查已通过、开篇补写也不再占用这一轮时，决定是否再送一次阅读重写或文风润色。
     * @param  array<string, mixed>  $check
     * @return array{action: string, body_hash: string, requests_used: int, at: string}|null
     */
    public function continuationAfterPass(ChapterGenerationRun $run, array $check, string $bodyHash): ?array
    {
        if (! $this->canExtraPass($run)) {
            return null;
        }
        $parsed = ReadingQuality::parse($check['reading_quality'] ?? null);
        if (($run->config['reading_rewrite'] ?? null) === ReadingQuality::REWRITE_VERSION && ReadingQuality::needsRewrite($parsed) && ! self::controlDone($run, 'reading_rewrite')) {
            return ['action' => 'reading_rewrite', 'body_hash' => $bodyHash, 'requests_used' => $run->requests_used, 'at' => now()->toIso8601String()];
        }
        if (($run->config['style_polish'] ?? null) === ContentStyleRules::POLISH_VERSION && ! self::controlDone($run, 'style_polish')) {
            return ['action' => 'style_polish', 'body_hash' => $bodyHash, 'requests_used' => $run->requests_used, 'at' => now()->toIso8601String()];
        }

        return null;
    }

    /** 本运行是否已经做过这一次额外修订。 */
    private static function controlDone(ChapterGenerationRun $run, string $action): bool
    {
        return collect($run->control_history)->contains(fn (array $control): bool => ($control['action'] ?? null) === $action);
    }

    /** 刚记下的阅读重写或文风润色还没领用：请求次数仍停在记下时的数字。 */
    private function pendingExtraPass(ChapterGenerationRun $run): bool
    {
        if (! $this->canExtraPass($run)) {
            return false;
        }
        $version = ChapterVersion::find($run->chapter->fresh()->current_candidate_version_id);
        foreach (array_reverse($run->control_history) as $control) {
            if (in_array($control['action'] ?? null, ['reading_rewrite', 'style_polish'], true)
                && ($control['body_hash'] ?? null) === $version?->body_hash
                && ($control['requests_used'] ?? null) === $run->requests_used) {
                return true;
            }
        }

        return false;
    }

    /** 额外修订不看修订次数，只看正文还能改、请求额度和本书额度还够一轮修订加复查。 */
    private function canExtraPass(ChapterGenerationRun $run): bool
    {
        $id = $run->chapter->fresh()->current_candidate_version_id;
        $version = $id === null ? null : ChapterVersion::find($id);

        return $version !== null && count(ContentSchema::anchors($version->body)) >= 2
            && $run->request_limit - $run->requests_used >= 2
            && $run->chapter->novel->max_execution_count - $run->chapter->novel->execution_count >= 2;
    }

    /** 所有修订共享同一运行计数，并为独立复查预留一次请求。 */
    public function canRevise(ChapterGenerationRun $run, bool $includeNovelLimit = true): bool
    {
        $id = $run->chapter->fresh()->current_candidate_version_id;
        $version = $id === null ? null : ChapterVersion::find($id);

        return $version !== null && count(ContentSchema::anchors($version->body)) >= 2
            && $run->retry_count < $run->config['max_retries'] && $run->request_limit - $run->requests_used >= 2
            && (! $includeNovelLimit || $run->chapter->novel->max_execution_count - $run->chapter->novel->execution_count >= 2);
    }

    /** 推进修订停下时写出真正卡住的原因，并带上当前候选最近一次检查未通过的问题。 */
    public function retryLimitDetail(ChapterGenerationRun $run): string
    {
        $run->loadMissing('chapter.novel');
        $novel = $run->chapter->novel;
        $maxRetries = (int) ($run->config['max_retries'] ?? 0);
        $remainingRequests = $run->request_limit - $run->requests_used;
        $remainingBook = $novel->max_execution_count - $novel->execution_count;
        $candidateId = $run->chapter->current_candidate_version_id;
        $version = $candidateId === null ? null : ChapterVersion::find($candidateId);
        $formatRetry = $run->next_step === 'revise' && $this->inRunRetry($run, 'revise') !== null;

        if ($novel->stages()->where('status', StageStatus::Running)->exists()
            || CostLog::where('novel_id', $novel->id)->storyRequests()->where('status', 'pending')->exists()) {
            $reason = '仍有进行中的模型请求，本次没有继续修订';
        } elseif ($formatRetry && ! $this->hasRepairQuota($run, $novel)) {
            $reason = '修订格式补发需要再留 2 次请求，本章剩余 '.$remainingRequests.' 次，本书剩余 '.$remainingBook.' 次';
        } elseif ($version === null || count(ContentSchema::anchors($version->body)) < 2) {
            $reason = '当前正文不足两段，不能定点修订';
        } elseif ($run->retry_count >= $maxRetries) {
            $reason = '推进修订次数已用完（已修订 '.$run->retry_count.'/'.$maxRetries.' 次）';
        } elseif ($remainingRequests < 2) {
            $reason = '本章剩余请求 '.$remainingRequests.' 次，再修订并复查需要 2 次';
        } elseif ($remainingBook < 2) {
            $reason = '本书剩余执行次数 '.$remainingBook.' 次，再修订并复查需要 2 次';
        } else {
            $reason = '当前不能继续自动修订';
        }

        $detail = $reason.'，已停止并保留全部版本';
        $finding = $this->latestCheckFinding($run, $version);
        if ($finding !== null) {
            $detail .= '。检查未通过：'.$finding;
        }

        return $detail;
    }

    /** 当前候选最近一次检查里仍未通过的问题。 */
    private function latestCheckFinding(ChapterGenerationRun $run, ?ChapterVersion $version): ?string
    {
        $result = $run->chapter->progression_result;
        if (! is_array($result) || $version === null || ($result['version_id'] ?? null) !== $version->id) {
            return null;
        }
        $lines = [];
        foreach ($result['conflicts'] ?? [] as $conflict) {
            if (filled($conflict['reason'] ?? null)) {
                $lines[] = '核心冲突：'.$conflict['reason'];
            }
        }
        foreach ($result['points'] ?? [] as $point) {
            if (($point['met'] ?? true) === false && filled($point['reason'] ?? null)) {
                $lines[] = '推进点未完成：'.$point['reason'];
            }
        }
        if (($result['hook']['met'] ?? true) === false && filled($result['hook']['reason'] ?? null)) {
            $lines[] = '章末钩子不足：'.$result['hook']['reason'];
        }
        foreach ($result['continuity_issues'] ?? [] as $issue) {
            if (filled($issue['reason'] ?? null)) {
                $lines[] = '连贯性：'.$issue['reason'];
            }
        }

        return $lines === [] ? null : implode('；', $lines);
    }

    /** 已授权自动验收可追加有原文依据的诊断，不能伪造人工阅读或直接改变通过状态。 */
    public function recordAutomatedFinding(int $id, int $automationId, User $author, int $versionId, string $quote, string $reason): void
    {
        ContentSchema::text($quote);
        ContentSchema::text($reason);
        DB::transaction(function () use ($id, $automationId, $author, $versionId, $quote, $reason): void {
            $run = ChapterGenerationRun::lockForUpdate()->findOrFail($id);
            $automation = ProductionRun::findOrFail($automationId);
            $automation->assertDelegation($run->chapter->novel_id, $author->id);
            $version = ChapterVersion::where('chapter_id', $run->chapter_id)->findOrFail($versionId);
            if (! in_array($run->status, ['paused', 'error', 'completed'], true) || $automation->status !== 'failed'
                || $run->chapter->formal_version_id !== null || $run->chapter->current_candidate_version_id !== $versionId
                || hash('sha256', $version->body) !== $version->body_hash || ! str_contains($version->body, $quote)) {
                throw new InvalidArgumentException('自动验收诊断来源或运行边界无效');
            }
            $run->update(['control_history' => [...$run->control_history, ['action' => 'automated_finding', 'automation_id' => $automationId,
                'operator_id' => $author->id, 'version_id' => $versionId, 'body_hash' => $version->body_hash, 'quote' => $quote,
                'reason' => $reason, 'mode' => 'delegated_diagnostic_not_human_rating', 'at' => now()->toIso8601String()]]]);
        });
    }

    /** 只记录全文结果；不通过不会投递模型请求或提高任何额度。 */
    public function recordReading(int $id, User $author, bool $accepted, array $notes, ?int $automationId = null): ChapterGenerationRun
    {
        if ($notes === []) {
            throw new InvalidArgumentException('全文核对必须填写结论');
        }
        foreach ($notes as $note) {
            ContentSchema::text($note);
        }

        return DB::transaction(function () use ($id, $author, $accepted, $notes, $automationId): ChapterGenerationRun {
            $reference = ChapterGenerationRun::findOrFail($id);
            $novel = Novel::lockForUpdate()->findOrFail($reference->chapter->novel_id);
            $run = ChapterGenerationRun::lockForUpdate()->findOrFail($id);
            app(ContentGenerationService::class)->assertSourcesAllowingManualPriorEdits($run);
            $operator = $run->config['author_id'] ?? data_get($run->config, 'continuation_grant.operator_id') ?? data_get($run->control_history, '0.author_id');
            $result = $run->chapter->progression_result;
            // 操作人不符时写明需要的账号，避免作者误以为是正文状态问题。
            if (! app(BookAuthorship::class)->allows($novel->id, $author, $operator)) {
                throw new InvalidArgumentException('本章由账号「'.app(BookAuthorship::class)->requiredAccountName($novel->id, $operator).'」负责，只能由该账号记录全文核对，请换用该账号登录，或在小说页接管本书');
            }
            if ($run->status !== 'completed' || $run->stop_reason !== 'awaiting_review' || $novel->status !== NovelStatus::Paused
                || $result === null || $result['verdict'] !== 'pass') {
                throw new InvalidArgumentException('没有可核对的当前候选或操作人不符');
            }
            // 委托验收必须绑定同一小说和操作者，审计明确区分人工阅读。
            if ($automationId !== null) {
                ProductionRun::findOrFail($automationId)->assertDelegation($novel->id, $author->id);
            }
            $run->update(['status' => $accepted ? 'completed' : 'paused', 'stop_reason' => $accepted ? 'b04_accepted' : 'reading_failed',
                'control_history' => [...$run->control_history, ['action' => $accepted ? 'acceptance_complete' : 'full_read_failed', 'operator_id' => $author->id,
                    'version_id' => $result['version_id'], 'body_hash' => $result['body_hash'], 'check_id' => $result['check_id'], 'notes' => $notes,
                    'author_story_approval' => false, 'acceptance_mode' => $automationId === null ? 'manual_reading' : 'delegated_policy', 'automation_id' => $automationId, 'at' => now()->toIso8601String()]]]);

            return $run;
        });
    }

    /** 派发失败尚未发送HTTP，不能把零调用误标为未知付费。 */
    public function dispatch(ChapterGenerationRun $run): void
    {
        // 编排器正在推进本章时由它执行，禁止同时派发步骤任务；已失败的编排不会推进，恢复运行必须自行投递，否则停在待执行。
        if (ProductionRun::drivingChapter($run->chapter->novel_id, $run->chapter->number) !== null) {
            return;
        }

        try {
            Bus::dispatch(new RunChapterStepJob($run->id, $run->invocation_id, true));
        } catch (Throwable) {
            $this->interrupted($run->id, $run->invocation_id);
        }
    }

    /** 同一令牌只结算一次；未知费用保留，迟到回调不覆盖新结果。 */
    public function interrupted(int $id, string $token): void
    {
        $reference = ChapterGenerationRun::find($id);
        if ($reference === null || ! ContentExecutionContract::readable($reference->config['version'] ?? null)) {
            return;
        }
        DB::transaction(function () use ($id, $token): void {
            $run = ChapterGenerationRun::lockForUpdate()->findOrFail($id);
            $novel = Novel::lockForUpdate()->findOrFail($run->chapter->novel_id);
            if ($run->invocation_id !== $token || ! in_array($run->status, ['pending', 'running'], true)) {
                return;
            }
            $stage = NovelStage::where('novel_id', $novel->id)->where('status', 'running')->where('input->invocation_id', $token)->first();
            if ($stage !== null) {
                $log = CostLog::where('novel_stage_id', $stage->id)->latest('id')->first();
                if ($log?->status === 'pending') {
                    $log->update(['status' => 'unknown', 'error_category' => 'queue_interrupted', 'error_message' => '正文请求结果未知，未自动重发', 'finished_at' => now()]);
                }
                $stage->update(['status' => StageStatus::Failed, 'error_message' => 'unknown', 'output' => ['data' => ['outcome' => 'unknown', 'cost_log_id' => $log?->id]], 'finished_at' => now()]);
            }
            $this->stop($run, $novel, $stage === null ? 'dispatch_failed' : 'unknown');
        });
    }

    /** 暂停只影响候选生产状态，正式计数和故事状态始终保持。 */
    private function stop(ChapterGenerationRun $run, Novel $novel, string $reason): void
    {
        $run->update(['status' => 'paused', 'stop_reason' => $reason]);
        $novel->update(['status' => NovelStatus::Paused]);
    }
}
