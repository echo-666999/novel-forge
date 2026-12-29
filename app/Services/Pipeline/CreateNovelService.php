<?php

namespace App\Services\Pipeline;

use App\Enums\GenerationMode;
use App\Enums\NovelStatus;
use App\Enums\ReviewStrictness;
use App\Jobs\RunNovelPipelineJob;
use App\Jobs\RunSettingJob;
use App\Models\Novel;
use App\Services\Ai\PromptTemplateManager;
use App\Services\Ai\TextRequestOptions;
use App\Settings\GeneralSettings;
use Closure;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use Throwable;

/** 创建小说并按显式模式异步投递流程，运行状态不接受客户端赋值。 */
final class CreateNovelService
{
    /** 补充创作要求的字段与中文名称。 */
    public const BRIEF_FIELDS = ['target_readers' => '目标读者', 'selling_points' => '核心卖点', 'forbidden_content' => '禁用内容', 'style' => '文风', 'style_sample' => '文风参考片段', 'ending_preference' => '结局偏好'];

    /** 校验业务字段，先提交小说，再投递 Redis；投递失败仍保留原始创意。
     * $onCreated 在保存小说的同一事务里执行，用于一并写入筹备记录。
     *
     * @param  array<string, mixed>  $input
     * @param  (Closure(Novel): void)|null  $onCreated
     */
    public function createAndStart(array $input, bool $dispatch = true, ?string $modelOverride = null, ?Closure $onCreated = null): NovelCreationResult
    {
        if (DB::connection()->transactionLevel() !== 0) {
            throw new LogicException('请在数据库事务之外创建并启动小说');
        }
        if (($input['expected_words'] ?? null) === '') {
            $input['expected_words'] = null;
        }
        $data = Validator::make($input, [
            'generation_mode' => ['sometimes', 'required', 'in:simulation,setting_real'],
            'title' => ['required', 'string', 'max:255', 'regex:/(*UCP)\S/u'],
            'genre' => ['nullable', 'string', 'max:255'],
            'premise_raw' => ['required', 'string', 'regex:/(*UCP)\S/u'],
            'target_chapters' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'expected_words' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
            'chapter_length_policy' => ['required', 'array:min_characters,max_characters'],
            'chapter_length_policy.min_characters' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'chapter_length_policy.max_characters' => ['required', 'integer', 'min:1', 'max:2147483647', 'gte:chapter_length_policy.min_characters'],
            // 补充创作要求可选，原文保存，进入设定、大纲和正文的冻结输入。
            'creative_brief' => ['nullable', 'array:'.implode(',', array_keys(self::BRIEF_FIELDS))],
            ...collect(self::BRIEF_FIELDS)->mapWithKeys(fn (string $label, string $key): array => ['creative_brief.'.$key => ['nullable', 'string', 'max:2000']])->all(),
            'budget_amount' => ['nullable', 'regex:/\A\d{1,12}(?:\.\d{1,8})?\z/'],
            'budget_currency' => ['nullable', 'required_with:budget_amount', 'in:CNY,USD'],
            'review_strictness' => ['nullable', 'in:loose,standard,strict'],
            'genre_pack' => ['nullable', 'string', 'max:64'],
            'style_preset' => ['nullable', 'string', 'max:64'],
            'style_intensity' => ['nullable'],
            'style_layers' => ['nullable', 'array', 'max:2'],
            'style_layers.*' => ['string', 'max:64'],
            'style_boosts' => ['nullable', 'array'],
            'style_boosts.*' => ['string', Rule::in(array_keys(StoryProfile::STYLE_BOOSTS))],
            'era_preset' => ['nullable', 'string', 'max:64'],
            'story_elements' => ['nullable', 'array', 'max:3'],
            'draft_model' => ['nullable', 'string', 'max:128'],
            'stage_models' => ['nullable', 'array:'.implode(',', array_keys(StageModels::STAGES))],
            'stage_models.*' => ['nullable', 'string', 'max:128'],
            'story_elements.*' => ['string', 'max:64'],
        ], [
            'required' => '请填写:attribute。', 'string' => ':attribute必须为文本。',
            'max' => ':attribute超出允许范围。', 'min' => ':attribute必须大于0。',
            'integer' => ':attribute必须为整数。', 'regex' => ':attribute不能只包含空白。',
            'in' => '生成模式不合法。', 'review_strictness.in' => '评审严格度不合法。', 'array' => '篇幅策略格式不正确。', 'gte' => '每章字数上限不得小于下限。',
            'style_boosts.*.in' => StoryProfile::boostChoiceMessage().'。',
            'style_layers.max' => '叠加文风最多两种。',
        ], [
            'generation_mode' => '生成模式', 'title' => '书名', 'genre' => '题材', 'premise_raw' => '原始创意', 'target_chapters' => '目标章数', 'expected_words' => '总字数',
            'chapter_length_policy.min_characters' => '每章字数下限', 'chapter_length_policy.max_characters' => '每章字数上限',
            'budget_amount' => '预算金额', 'budget_currency' => '预算币种', 'review_strictness' => '评审严格度',
            'style_layers' => '叠加文风', 'style_layers.*' => '叠加文风', 'style_boosts' => '人味', 'style_boosts.*' => '人味',
            ...collect(self::BRIEF_FIELDS)->mapWithKeys(fn (string $label, string $key): array => ['creative_brief.'.$key => $label])->all(),
        ])->validate();
        try {
            $profile = StoryProfile::freeze($data['genre_pack'] ?? null, $data['style_preset'] ?? null, array_values($data['story_elements'] ?? []), $data['era_preset'] ?? null, $data['style_intensity'] ?? 'mid', array_values($data['style_layers'] ?? []), array_values($data['style_boosts'] ?? []));
        } catch (InvalidArgumentException $exception) {
            $field = match (true) {
                str_contains($exception->getMessage(), '文风强度') => 'style_intensity',
                str_contains($exception->getMessage(), '人味') => 'style_boosts',
                str_contains($exception->getMessage(), '叠加文风') => 'style_layers',
                default => 'genre_pack',
            };
            throw ValidationException::withMessages([$field => $exception->getMessage()]);
        }
        $brief = array_filter(array_map(fn ($value): string => trim((string) $value), $data['creative_brief'] ?? []), fn (string $value): bool => $value !== '');
        $budget = filled($data['budget_amount'] ?? null) ? (string) $data['budget_amount'] : null;
        $mode = GenerationMode::from($data['generation_mode'] ?? 'simulation');
        $settings = app(GeneralSettings::class);
        $limit = $settings->max_execution_count;
        $fineOutline = $settings->enable_fine_outline;
        if ($limit < 1 || $limit > 2147483647) {
            throw new LogicException('通用设置中的执行次数上限不合法');
        }
        // 真实调用参数只能由服务端冻结，不接受表单伪造的配置快照。
        $config = $mode === GenerationMode::SettingReal ? [
            'invocation_id' => (string) Str::uuid7(),
            'model' => trim($modelOverride ?? $settings->default_model),
            'enable_fine_outline' => $fineOutline,
            // 新书冻结扩展人物卡：设定与设定决策输出完整人物卡。
            'character_cards' => SettingSchema::CARD_VERSION,
            // 新书冻结开篇交代：设定列出前三章必须交代的背景，大纲、正文和检查据此安排与记录。
            'story_foundation' => StoryFoundation::VERSION,
            // 新书冻结主角优势：重生或穿越另列一直带着的手艺和对人、事的了解，后文碰到就再用。旧书没有这个标记。
            'protagonist_advantage' => ProtagonistAdvantage::VERSION,
            // 新书冻结社会秩序：设定写清时代常理、职权边界与口语用词，各步骤据此安排，检查据此送修订。
            'social_order' => SocialOrder::VERSION,
            // 新书先生成全书大纲（总纲与分卷），章节大纲按卷滚动生成。
            'master_outline' => MasterOutline::VERSION,
            // 新书按单元滚动生成章节大纲：卷内分单元（10–30章），章纲只领先已写正文一两个单元。
            'unit_rolling' => MasterOutline::UNIT_VERSION,
            // 新书粗卷纲与细卷纲两段生成：全书大纲只写粗卷纲（按目标章数定卷数），进入每卷前再细化出单元。
            'volume_detail' => MasterOutline::DETAIL_VERSION,
            // 新书写完单元和卷后生成摘要，之后章节的前文按摘要分层。
            'story_summary' => StorySummaries::VERSION,
            // 新书单元写完后，下一单元章纲从实际结局接上；卷写完后给出后续卷纲建议，作者确认才改。
            'plan_review' => PlanReview::VERSION,
            // 新书：阅读分过低重写一次，检查通过后按文风润色一次。旧书和已经开始的运行不补。
            'reading_rewrite' => ReadingQuality::REWRITE_VERSION,
            'style_polish' => ContentStyleRules::POLISH_VERSION,
            // 新书才做的本地提醒和起草：开场地点与收尾人物、宏观目标间隔、铺垫间隔、示范段落、人物简卡草稿、账本出现次数。
            'scene_streak' => ScenePlanning::STREAK_VERSION,
            'macro_goal_block' => OutlineRhythm::MACRO_BLOCK,
            'payoff_gap' => OutlineRhythm::PAYOFF_GAP,
            'sample_instruction' => StoryProfile::SAMPLE_VERSION,
            'character_card_draft' => RecurringCharacters::DRAFT_VERSION,
            'prop_cap' => ContentStyleRules::PROP_CAP,
            ...TextRequestOptions::setting($settings->temperature, cards: true, timeoutSeconds: TextRequestOptions::SETTING_LONG_TIMEOUT, maxOutputTokens: TextRequestOptions::SETTING_LONG_OUTPUT)->toArray(),
            'prompt_version' => 'b02-setting-prompt-v1',
            // 模板正文、版本与变量在小说根运行创建时冻结，恢复和后续章节沿用此快照。
            'prompt_templates' => app(PromptTemplateManager::class)->snapshot(),
            // 各步骤模型（可选）：没填的步骤用本书模型；旧表单的正文模型并入。
            ...StageModels::store([], [...(filled($data['draft_model'] ?? null) ? ['draft' => $data['draft_model']] : []), ...array_filter((array) ($data['stage_models'] ?? []), 'filled')]),
            'prompt_variables' => ['title' => trim($data['title']), 'genre' => filled($data['genre'] ?? null) ? $data['genre'] : ($profile['genre']['name'] ?? '')],
        ] : null;
        if ($config !== null && ($config['model'] === '' || strlen($config['model']) > 128)) {
            throw new LogicException('默认模型标识不合法');
        }
        // 只写入白名单字段；创意原文不摘要、不改写，篇幅数值统一保存为整数。
        $novel = DB::transaction(function () use ($mode, $config, $data, $profile, $limit, $brief, $budget, $onCreated): Novel {
            $novel = Novel::query()->create([
                'generation_mode' => $mode,
                'generation_config' => $config,
                'title' => trim($data['title']),
                // 没填题材文字时用题材包名称，旧的题材字段继续可读。
                'genre' => filled($data['genre'] ?? null) ? trim($data['genre']) : ($profile['genre']['name'] ?? null),
                'story_profile' => $profile,
                'premise_raw' => $data['premise_raw'],
                'target_chapters' => (int) $data['target_chapters'],
                'expected_words' => filled($data['expected_words'] ?? null) ? (int) $data['expected_words'] : null,
                'chapter_length_policy' => [
                    'min_characters' => (int) $data['chapter_length_policy']['min_characters'],
                    'max_characters' => (int) $data['chapter_length_policy']['max_characters'],
                ],
                'max_execution_count' => $limit,
                'creative_brief' => $brief === [] ? null : $brief,
                'budget_amount' => $budget,
                'budget_currency' => $budget === null ? null : $data['budget_currency'],
                'review_strictness' => $data['review_strictness'] ?? ReviewStrictness::Loose->value,
                'budget_history' => $budget === null ? [] : [['from' => null, 'to' => $budget, 'to_currency' => $data['budget_currency'], 'reason' => '建书时设定', 'at' => now()->toIso8601String()]],
            ]);
            if ($onCreated !== null) {
                $onCreated($novel);
            }

            return $novel;
        });

        // 自动首章由独立编排器接管，避免旧队列重复领取。
        if (! $dispatch) {
            return new NovelCreationResult($novel, true);
        }

        try {
            // 显式分发而非依赖 PendingDispatch 析构，确保投递异常在本处捕获。
            Bus::dispatch($mode === GenerationMode::SettingReal ? new RunSettingJob($novel->id, $config['invocation_id'], RunSettingJob::extended($config)) : new RunNovelPipelineJob($novel->id, $fineOutline));

            return new NovelCreationResult($novel->refresh(), true);
        } catch (Throwable $exception) {
            // Redis 回执失败时任务可能已被领取，不能覆盖正在运行或已完成的状态。
            Novel::query()->whereKey($novel->id)->where('status', NovelStatus::Pending->value)
                ->where('execution_count', 0)->whereDoesntHave('stages')->update(['status' => NovelStatus::Error]);
            Log::warning('小说已保存，启动投递未确认', ['novel_id' => $novel->id, 'error_category' => class_basename($exception)]);

            return new NovelCreationResult($novel->refresh(), false);
        }
    }
}
