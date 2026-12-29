<?php

namespace App\Filament\Resources\Novels\Schemas;

use App\Enums\ReviewStrictness;
use App\Models\Novel;
use App\Models\NovelOutlinePlan;
use App\Services\Ai\NovelCostSummary;
use App\Services\Pipeline\CreateNovelService;
use App\Services\Pipeline\NovelBudget;
use App\Services\Pipeline\NovelPreparationService;
use App\Services\Pipeline\OutlineThreads;
use App\Services\Pipeline\SettingRevisionService;
use App\Services\Pipeline\StageModels;
use App\Services\Pipeline\StoryProfile;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;

/** 筹备页各步骤的表单与只读摘要。设定字段与原有确认表单共用。 */
final class NovelPreparationForm
{
    /** @param  list<array{question: string, impact: string, blocking: bool}>  $questions
     * @return list<Component>
     */
    public static function questions(array $questions): array
    {
        if ($questions === []) {
            return [Text::make('这份设定没有待确认问题，可以直接去审定设定。')];
        }
        $fields = [];
        foreach ($questions as $index => $question) {
            $fields[] = Section::make(($index + 1).'. '.$question['question'])->compact()
                ->description('影响：'.$question['impact'])
                ->schema([
                    Textarea::make('answers.'.$index)->label($question['blocking'] ? '你的决定（必答）' : '你的决定（选填）')->rows(3)
                        ->required($question['blocking'])->regex('/(*UCP)\S/u')->live(onBlur: true)
                        ->placeholder($question['blocking'] ? '这是阻塞问题，回答后才能继续。' : '可以留空，留到以后再定。')
                        ->validationMessages(['required' => '这是阻塞问题，必须回答。', 'regex' => '回答不能只包含空白。']),
                ]);
        }

        return [Text::make('回答会和设定一起交给大纲和正文，但不会自动改写设定。下一步审定设定时，请把相关内容改好，也可以点「让 AI 修改」请 AI 代改。创意里已经写明的选择，按创意回答。')->color('gray'), ...$fields];
    }

    /** @return list<Component> */
    public static function part(string $part): array
    {
        return match ($part) {
            'world' => [
                Section::make('世界')->compact()->schema(SettingConfirmationForm::worldFields()),
                SettingConfirmationForm::socialOrderSection()->compact(),
            ],
            'characters' => [
                Section::make('人物')->compact()->schema([
                    SettingConfirmationForm::charactersField()->hiddenLabel()->collapsible()->collapsed()
                        ->itemLabel(fn (array $state): string => implode(' · ', array_filter([$state['name'] ?? null, $state['role'] ?? null])) ?: '新人物'),
                ]),
                SettingConfirmationForm::advantagesSection()->compact(),
            ],
            'goals' => [
                Section::make('核心矛盾与保留细节')->compact()->schema(SettingConfirmationForm::goalFields()),
                SettingConfirmationForm::foundationSection()->compact()
                    ->description('主角开篇时的身份、营生和日常安排，以及主线按先后要做成的几件事。大纲会让每一级目标有明确的达成或放弃章节。'),
                SettingConfirmationForm::openingBriefSection()->compact(),
            ],
            default => [Section::make('叙事视角与节奏')->compact()->schema(SettingConfirmationForm::toneFields())],
        };
    }

    /** @param  list<array<string, mixed>>  $volumes
     * @return list<Component>
     */
    public static function volumes(array $volumes, int $total): array
    {
        $last = count($volumes) - 1;
        $sections = [];
        foreach (array_keys($volumes) as $index) {
            $path = 'volumes.'.$index.'.';
            $start = fn (Get $get): string => $index === 0 ? '1' : (is_numeric($get('volumes.'.($index - 1).'.end')) ? (string) ((int) $get('volumes.'.($index - 1).'.end') + 1) : '?');
            $fields = [
                TextInput::make($path.'title')->label('卷名')->required()->maxLength(2000)->live(onBlur: true),
                TextInput::make($path.'end')->label('结束章')->prefix('第')->suffix('章')->integer()->required()->minValue(1)->maxValue($total)->live(onBlur: true)
                    ->disabled($index === $last)->dehydrated()
                    ->helperText(fn (Get $get): string => '从第'.$start($get).'章起。'.($index === $last ? '最后一卷固定到全书末章。' : '改这里，下一卷会自动接上。')),
            ];
            foreach (array_slice(NovelPreparationService::VOLUME_FIELDS, 1, null, true) as $field => $label) {
                $fields[] = Textarea::make($path.$field)->label($label)->required()->rows(3)->maxLength(2000);
            }
            $sections[] = Section::make(fn (Get $get): string => '第'.($index + 1).'卷 · '.($get($path.'title') ?: '未命名').'（第'.$start($get).'～'.($get($path.'end') ?: '?').'章）')
                ->compact()->collapsible()->collapsed($index > 0 && $last >= 3)->columns(2)->schema($fields);
        }

        return $sections;
    }

    /** 推进点变化类型的中文名。 */
    public const CHANGE_TYPES = ['information' => '信息', 'decision' => '决定', 'relationship' => '关系', 'resource' => '资源', 'position' => '位置', 'risk' => '风险', 'payoff' => '兑现', 'emotion' => '情绪立场'];

    /** @return list<Component> */
    public static function chapterRevision(): array
    {
        return [
            Hidden::make('expected_id'),
            Textarea::make('objective')->label('目标')->required()->rows(2)->maxLength(5000),
            Textarea::make('conflict')->label('冲突')->required()->rows(2)->maxLength(5000),
            Textarea::make('hook')->label('章末钩子')->required()->rows(2)->maxLength(5000),
            Textarea::make('summary')->label('摘要')->required()->rows(2)->maxLength(5000),
            Repeater::make('progression_points')->label('推进点（数量不变）')->addable(false)->deletable(false)->reorderable(false)->columns(2)
                ->itemLabel(fn (array $state): ?string => $state['subject'] ?? null)
                ->schema([
                    Hidden::make('id'),
                    Select::make('change_type')->label('变化类型')->required()->native(false)
                        ->options(self::CHANGE_TYPES),
                    TextInput::make('subject')->label('主体')->required()->maxLength(2000),
                    Textarea::make('before')->label('变化前状态')->required()->rows(2)->maxLength(2000),
                    Textarea::make('action')->label('具体行动')->required()->rows(2)->maxLength(2000),
                    Textarea::make('after')->label('变化后状态')->required()->rows(2)->maxLength(2000),
                    Textarea::make('verification')->label('正文完成条件')->required()->rows(2)->maxLength(2000),
                ]),
        ];
    }

    /** @return list<Component> */
    public static function settingRevision(): array
    {
        return [
            Textarea::make('feedback')->label('修改意见')->required()->rows(4)->maxLength(SettingRevisionService::MAX_FEEDBACK)->regex('/(*UCP)\S/u')
                ->placeholder('例如：反派太单薄，给他一个说得过去的动机；节奏再快一些。')
                ->validationMessages(['required' => '请写下修改意见。', 'regex' => '请写下修改意见。']),
            CheckboxList::make('parts')->label('允许 AI 修改的部分')->columns(2)->required()
                ->options(array_map(fn (array $part): string => $part[0], NovelPreparationService::PARTS))
                ->helperText('没勾选的部分保持原样。改人名这类牵涉多处的意见，建议全部勾选。')
                ->validationMessages(['required' => '至少选一部分让 AI 修改。']),
        ];
    }

    /** @return list<Component> */
    public static function launch(Novel $novel, int $limit, int $unknown, bool $moreOutlines = true): array
    {
        $automatic = fn (Get $get): bool => $get('mode') === NovelPreparationService::AUTOMATIC;

        return [
            Radio::make('mode')->label('生产方式')->required()->live()
                ->options([NovelPreparationService::MANUAL => '逐章确认（推荐）', NovelPreparationService::AUTOMATIC => '自动生成'])
                ->descriptions([
                    NovelPreparationService::MANUAL => '先生成第1章候选，你批准后才成为正式稿。',
                    NovelPreparationService::AUTOMATIC => '在授权的章数内自动生成、评审并正式提交，自动采纳通过校验的新实体。任何检查没通过都会停下等你处理。',
                ]),
            TextInput::make('count')->label('授权章数')->prefix('前')->suffix('章')->integer()->minValue(1)->maxValue($limit)->required()->live(onBlur: true)
                ->visible($automatic)->helperText('从第1章开始，最多'.$limit.'章。'.($moreOutlines ? '写到已有章纲的最后一个单元时，会先自动生成后面的章纲。' : ''))
                ->validationMessages(['min' => '至少授权1章。', 'max' => '最多授权'.$limit.'章。']),
            Radio::make('review_strictness')->label('评审严格度')->required()->live()->options(ReviewStrictness::options())
                ->descriptions(collect(ReviewStrictness::cases())->mapWithKeys(fn (ReviewStrictness $case): array => [$case->value => $case->description()])->all())
                ->helperText('决定提交评审拦下哪些问题。没拦下的问题仍会列在章节页，可以事后手改。开书后可在工作台概览页修改。'),
            Text::make(fn (Get $get): string => '预估费用：'.app(NovelPreparationService::class)->forecast($novel, 'content', (string) $get('mode'), (int) $get('count'))),
            ...($unknown > 0 ? [self::unknownConfirmation()->helperText('本书有'.$unknown.'次调用没有确认结果，可能已经计费。可先点右上角「费用明细」核对。')] : []),
            Checkbox::make('accept')->accepted()
                ->label(fn (Get $get): string => $automatic($get)
                    ? '我授权自动生成并正式提交前'.max(1, (int) $get('count')).'章，接受相应的模型费用。'
                    : '我确认调用模型生成第1章候选并产生费用。')
                ->validationMessages(['accepted' => '请先勾选确认，再开书。']),
        ];
    }

    public static function acceptance(string $label): Checkbox
    {
        return Checkbox::make('accept')->label($label)->default(false)->accepted()->validationMessages(['accepted' => '请先勾选确认。']);
    }

    public static function unknownConfirmation(): Checkbox
    {
        return Checkbox::make('confirm_unknown')->default(false)->label('已核查未知调用，接受可能重复计费。')->accepted()
            ->helperText('之前有请求没有返回结果，可能已经计费。可先点右上角「费用明细」核对。')
            ->validationMessages(['accepted' => '请先勾选「已核查未知调用」。']);
    }

    public static function profile(Novel $novel): string
    {
        $profile = (array) ($novel->story_profile ?? []);
        $parts = ['题材：'.($profile['genre']['name'] ?? ($novel->genre ?: '未选'))];
        if (($elements = array_column($profile['elements'] ?? [], 'name')) !== []) {
            $parts[] = '叠加设定：'.implode('、', $elements);
        }
        if (filled($profile['era']['name'] ?? null)) {
            $parts[] = '时代资料：'.$profile['era']['name'];
        }
        if (filled($profile['style']['name'] ?? null)) {
            $parts[] = '文风：'.implode('、', [$profile['style']['name'], ...array_column($profile['style_layers'] ?? [], 'name')]).'（强度'.StoryProfile::INTENSITIES[StoryProfile::intensityKey($profile['style_intensity'] ?? 'mid')].'）';
        }
        if (($boosts = StoryProfile::boostNames($profile)) !== []) {
            $parts[] = '人味：'.implode('、', $boosts);
        }

        return implode('　·　', $parts);
    }

    /** @return list<array<string, mixed>> */
    public static function roadmap(?array $roadmap): array
    {
        $roadmap = (array) $roadmap;
        $rows = [['label' => '全书走向', 'value' => $roadmap['whole_story_summary'] ?? null], ['label' => '结局方向', 'value' => $roadmap['ending_direction'] ?? null]];
        if (filled($roadmap['protagonist_arc'] ?? null)) {
            $rows[] = ['label' => '主角成长线', 'value' => $roadmap['protagonist_arc']];
        }
        if (filled($roadmap['major_turning_points'] ?? null)) {
            $rows[] = ['label' => '主要转折', 'items' => array_map(fn (array $turn): string => '第'.$turn['chapter_number'].'章：'.$turn['change'], $roadmap['major_turning_points'])];
        }
        $rows[] = ['label' => '主线索', 'items' => array_map(fn (array $thread): string => $thread['key'].' · '.(OutlineThreads::TYPES[$thread['type']] ?? $thread['type']).'「'.$thread['name'].'」 '.$thread['owner'].'：'.$thread['goal'], $roadmap['threads'] ?? [])];
        $rows[] = ['label' => '长线伏笔', 'items' => array_map(fn (array $item): string => $item['title'].'：第'.$item['plant_chapter'].'章埋下，第'.$item['payoff_from'].'～'.$item['payoff_to'].'章回收', $roadmap['foreshadows'] ?? [])];

        return [['title' => null, 'rows' => $rows]];
    }

    /** @param  list<array<string, mixed>>  $volumes
     * @return list<array<string, mixed>>
     */
    public static function volumeList(array $volumes): array
    {
        return array_map(fn (array $volume): array => [
            'title' => $volume['title'].'（第'.$volume['start'].'～'.$volume['end'].'章）',
            'rows' => array_map(fn (string $field, string $label): array => ['label' => $label, 'value' => $volume[$field] ?? null],
                array_keys(array_slice(NovelPreparationService::VOLUME_FIELDS, 1, null, true)), array_slice(NovelPreparationService::VOLUME_FIELDS, 1)),
        ], $volumes);
    }

    /** 开书前汇总全部决定。
     * @param  list<array<string, mixed>>  $volumes
     * @return array{groups: list<array{title: string, rows: list<array{label: string, value: string, note?: string}>}>, notice: string}
     */
    public static function summary(Novel $novel, NovelOutlinePlan $plan, array $volumes, int $revised): array
    {
        $setting = $plan->confirmation->setting;
        $policy = (array) $novel->chapter_length_policy;
        $book = [
            ['label' => '书名', 'value' => $novel->title],
            ['label' => '篇幅', 'value' => $novel->target_chapters.'章，每章'.($policy['min_characters'] ?? '?').'～'.($policy['max_characters'] ?? '?').'字'],
            ['label' => '题材与文风', 'value' => self::profile($novel)],
        ];
        foreach ((array) ($novel->creative_brief ?? []) as $key => $value) {
            $book[] = ['label' => CreateNovelService::BRIEF_FIELDS[$key] ?? $key, 'value' => $key === 'style_sample' ? mb_strimwidth((string) $value, 0, 160, '…') : (string) $value];
        }
        $story = [
            ['label' => '世界', 'value' => $setting['world']['era'].'：'.$setting['world']['background']],
            ['label' => '人物', 'value' => implode('、', array_map(fn (array $character): string => $character['name'].'（'.$character['role'].'）', $setting['characters']))],
            ['label' => '核心矛盾', 'value' => $setting['core_conflict']],
        ];
        if (filled($setting['protagonist_advantages'] ?? null)) {
            $story[] = ['label' => '主角优势', 'value' => implode("\n", array_column($setting['protagonist_advantages'], 'edge'))];
        }
        if (filled($setting['goal_ladder'] ?? null)) {
            $story[] = ['label' => '目标阶梯', 'value' => implode("\n", array_map(fn (array $goal, int $i): string => ($i + 1).'. '.$goal['goal'], $setting['goal_ladder'], array_keys($setting['goal_ladder'])))];
        }
        $story[] = ['label' => '视角与节奏', 'value' => $setting['tone']['pov']."\n".$setting['tone']['pacing']];
        foreach ((array) $plan->confirmation->decisions as $decision) {
            $story[] = ['label' => '待确认问题', 'value' => $decision['question'], 'note' => filled($decision['answer'] ?? null) ? '决定：'.$decision['answer'] : '暂未决定'];
        }
        $outline = [
            ['label' => '全书走向', 'value' => (string) ($plan->roadmap['whole_story_summary'] ?? '')],
            ['label' => '结局方向', 'value' => (string) ($plan->roadmap['ending_direction'] ?? '')],
        ];
        if ($volumes !== []) {
            $outline[] = ['label' => '分卷', 'value' => implode("\n", array_map(fn (array $volume): string => $volume['title'].'（第'.$volume['start'].'～'.$volume['end'].'章）：'.$volume['goal'], $volumes))];
        }
        $outline[] = ['label' => '开头章纲', 'value' => '已生成第1～'.($plan->next_chapter - 1).'章'.($revised > 0 ? '，其中修订了'.$revised.'章' : '')];
        $costs = app(NovelCostSummary::class);

        return ['groups' => [
            ['title' => '这本书', 'rows' => $book],
            ['title' => '已锁定的设定', 'rows' => $story],
            ['title' => '大纲', 'rows' => $outline],
            ['title' => '模型与费用', 'rows' => [
                ['label' => '模型', 'value' => StageModels::summary($novel->generation_config)],
                ['label' => '已花费', 'value' => $costs->brief($costs->forNovel($novel->id)), 'note' => '明细见右上角「费用明细」。'],
                ['label' => '预算', 'value' => app(NovelBudget::class)->describe($novel)],
            ]],
        ], 'notice' => '想再看完整内容，可以点上方步骤条回看。'];
    }
}
