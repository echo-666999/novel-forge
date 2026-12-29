<?php

namespace App\Filament\Resources\Novels\Schemas;

use App\Enums\ReviewStrictness;
use App\Models\StoryPreset;
use App\Services\Ai\CostForecast;
use App\Services\Ai\ModelProfiles;
use App\Services\Pipeline\CreateNovelService;
use App\Services\Pipeline\NovelBudget;
use App\Services\Pipeline\OutlineGenerationService;
use App\Services\Pipeline\StageModels;
use App\Services\Pipeline\StoryProfile;
use App\Settings\GeneralSettings;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Slider;
use Filament\Forms\Components\Slider\Enums\PipsMode;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\RawJs;
use InvalidArgumentException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/** 建书向导：创意输入 → 篇幅 → 生产方式 → 确认启动。运行字段不进入作者输入，模拟流程只保留给命令行自检。 */
class NovelForm
{
    /** 补充创作要求的填写提示。 */
    private const BRIEF_HINTS = [
        'target_readers' => '例如：喜欢现实题材、节奏偏慢的成年读者', 'selling_points' => '例如：小镇修复手艺与人情冲突',
        'forbidden_content' => '例如：不写穿越、不写重生、不出现血腥描写', 'style' => '例如：克制、生活化，对白多于旁白',
        'ending_preference' => '例如：开放式结局，但主线冲突必须解决',
        'style_sample' => '贴一段你自己的文字，或用上面的 txt / md 导入。只学语气和节奏，不要照搬情节',
    ];

    /** 预算币种选项，通用设置的默认币种共用。 */
    public const CURRENCIES = ['CNY' => '人民币（CNY）', 'USD' => '美元（USD）'];

    /** 三种生产方式；“逐章确认”是默认推荐。 */
    public const MODES = [
        'manual' => '逐章确认（推荐）：先生成设定，等你确认后再生成大纲，之后每一章都由你批准提交',
        'auto_first' => '自动生成并正式提交第1章：自动决定设定问题、采纳通过校验的新实体',
        'auto_ten' => '自动生成并正式提交前10章：同上，目标章数至少10章',
    ];

    /** 没有题材包推荐时的默认文风。 */
    public const DEFAULT_STYLE = 'colloquial';

    /** 文风强度滑杆。轨道按住可拖，方向键每次挪一截，保存时归到最近的低、中、高。刻度只写表达式，$value 由滑杆传入。 */
    public static function styleIntensity(): Slider
    {
        $labels = <<<'JS'
            ({0: '低', 1: '中', 2: '高'})[Math.round($value)] ?? ''
        JS;
        $drag = <<<'JS'
            if ($event.button !== 0 || !slider || $el._styleDrag || $event.target.closest('.noUi-handle')) return;
            const base = $el.querySelector('.noUi-base');
            const bounds = $el.querySelector('.noUi-handle');
            if (!base || !bounds) return;
            $el._styleDrag = true;
            const sliderApi = slider;
            const data = $data;
            const place = (event) => {
                const rect = base.getBoundingClientRect();
                const span = rect.width || 1;
                const ratio = Math.min(1, Math.max(0, (event.clientX - rect.left) / span));
                const min = Number(bounds.getAttribute('aria-valuemin'));
                const max = Number(bounds.getAttribute('aria-valuemax'));
                sliderApi.set(min + (ratio * (max - min)), false);
            };
            const stop = () => {
                $el._styleDrag = false;
                window.removeEventListener('pointermove', place);
                window.removeEventListener('pointerup', stop);
                window.removeEventListener('pointercancel', stop);
                data.state = Number(sliderApi.get());
            };
            window.addEventListener('pointermove', place);
            window.addEventListener('pointerup', stop);
            window.addEventListener('pointercancel', stop);
            place($event);
        JS;

        return Slider::make('style_intensity')->label('文风强度')->range(0, 2)->default(StoryProfile::intensityPosition('mid'))
            ->behavior(null)->extraAlpineAttributes(['x-on:pointerdown' => $drag])
            ->tooltips(RawJs::make($labels))->pips(PipsMode::Values)->pipsValues([0, 1, 2])->pipsFormatter(RawJs::make($labels))
            ->helperText('可以拖动，方向键每次挪一截。保存时归到最近的一档：低少用文风的句式和修辞，中按文风写，高则口吻、节奏和禁用词都顶格。锁定核心设定前还能改。')
            ->dehydrateStateUsing(fn (mixed $state): string => StoryProfile::intensityKey($state));
    }

    /** 主文风之外最多两种。选项随时去掉当前主文风，避免叠成同一套。 */
    public static function styleLayers(): Select
    {
        return Select::make('style_layers')->label('叠加文风（可选）')->multiple()->maxItems(2)->native(false)
            ->options(fn (Get $get): array => array_diff_key(StoryPreset::options('style'), array_filter([(string) $get('style_preset') => true])))
            ->helperText('最多两种，加在主文风上。爽点和节奏仍按题材包。锁定核心设定前还能改。')
            ->columnSpanFull();
    }

    /** 人味指令。强度仍由滑杆决定。 */
    public static function styleBoosts(): CheckboxList
    {
        return CheckboxList::make('style_boosts')->label('人味（可选）')->options(StoryProfile::STYLE_BOOSTS)
            ->helperText('勾选后写进正文和「再去AI味」。强度仍用上面的滑杆。')
            ->columnSpanFull();
    }

    /** 把 txt 或 md 的前 2000 字写进文风参考片段，不另存文件。 */
    public static function styleSampleUpload(): FileUpload
    {
        return FileUpload::make('style_sample_file')->label('导入文风参考（txt / md）')
            ->extraInputAttributes(['accept' => '.txt,.md,text/plain,text/markdown'])
            ->storeFiles(false)->dehydrated(false)->maxSize(256)
            ->helperText('只取前 2000 字，学语气和节奏，不照搬情节。导入后写进下面的「文风参考片段」，不另存文件。')
            ->afterStateUpdated(function (mixed $state, Set $set): void {
                $file = $state instanceof TemporaryUploadedFile ? $state : null;
                if ($file === null && is_array($state)) {
                    foreach (array_reverse($state) as $item) {
                        if ($item instanceof TemporaryUploadedFile) {
                            $file = $item;
                            break;
                        }
                    }
                }
                if (! $file instanceof TemporaryUploadedFile) {
                    return;
                }
                try {
                    $contents = $file->get();
                    $excerpt = StoryProfile::referenceFromUpload($file->getClientOriginalName(), $contents);
                } catch (InvalidArgumentException $exception) {
                    Notification::make()->danger()->title('文风参考未导入')->body($exception->getMessage())->send();

                    return;
                }
                if ($excerpt === '') {
                    Notification::make()->danger()->title('文风参考未导入')->body('文件里没有文字。')->send();

                    return;
                }
                $set('creative_brief.style_sample', $excerpt);
                if (mb_strlen(trim($contents)) > StoryProfile::SAMPLE_LIMIT) {
                    Notification::make()->success()->title('文风参考已导入')->body('只保留前 2000 字。只学语气和节奏，不照搬情节。')->send();
                }
            })->columnSpanFull();
    }

    /** 向导的四个步骤。
     * @return list<Step>
     */
    public static function steps(): array
    {
        return [
            Step::make('创意输入')->description('原文完整保存')->schema([
                self::titleField(),
                Grid::make(3)->schema([
                    self::genrePackField(),
                    self::styleField(),
                    self::genreField(),
                    self::styleIntensity()->columnSpanFull(),
                    self::styleLayers(),
                    self::styleBoosts(),
                ]),
                self::storyElementsField(),
                self::eraField(),
                self::premiseField(),
                Section::make('补充创作要求（可选）')->description('填写后会和原始创意一起冻结进设定、大纲和正文的输入，作为约束交给模型。文风参考可以粘贴，也可以导入 txt 或 md，只取前 2000 字。')->collapsible()->collapsed()->columns(2)
                    ->schema([
                        self::styleSampleUpload(),
                        ...array_map(self::briefField(...), array_keys(CreateNovelService::BRIEF_FIELDS)),
                    ]),
            ]),
            Step::make('篇幅')->columns(3)->schema(self::lengthFields()),
            Step::make('生产方式')->schema(self::productionFields()),
            self::launchStep(),
        ];
    }

    /** 书名。 */
    public static function titleField(): TextInput
    {
        return TextInput::make('title')->label('书名')->required()->maxLength(255)->regex('/(*UCP)\S/u')
            ->validationMessages(['required' => '请输入书名。', 'max' => '书名不得超过255个字符。', 'regex' => '书名不能只包含空白。']);
    }

    /** 题材包来自后台列表，建书时整份复制进本书；之后修改列表不影响本书。 */
    public static function genrePackField(): Select
    {
        return Select::make('genre_pack')->label('题材包')->options(fn (): array => StoryPreset::options('genre'))->native(false)->placeholder('不使用（自定义）')->live()
            ->afterStateUpdated(function (?string $state, Set $set): void {
                $style = $state === null ? null : (StoryPreset::query()->enabled()->where('kind', 'genre')->where('key', $state)->first()?->content['default_style'] ?? null);
                if (filled($style) && array_key_exists($style, StoryPreset::options('style'))) {
                    $set('style_preset', $style);
                }
            })
            ->helperText('决定爽点类型、节奏和题材禁忌。');
    }

    /** 不选文风时正文会落回通用腔（第23、24本），因此必选：默认口语化，选题材包后换成它推荐的文风。 */
    public static function styleField(): Select
    {
        return Select::make('style_preset')->label('文风')->options(fn (): array => StoryPreset::options('style'))->native(false)->required()->live()
            ->default(fn (): ?string => array_key_exists(self::DEFAULT_STYLE, StoryPreset::options('style')) ? self::DEFAULT_STYLE : array_key_first(StoryPreset::options('style')))
            ->afterStateUpdated(function (?string $state, Get $get, Set $set): void {
                $set('style_layers', array_values(array_filter((array) $get('style_layers'), fn (mixed $key): bool => $key !== $state)));
            })
            ->validationMessages(['required' => '请选择文风。'])
            ->helperText('默认口语化；选题材包后自动带出推荐文风，可以改。');
    }

    /** 题材补充文字。 */
    public static function genreField(): TextInput
    {
        return TextInput::make('genre')->label('题材补充（可选）')->maxLength(255)->placeholder('例如：年代·重生·美食')
            ->helperText('不填时用题材包名称。');
    }

    /** 一本书只有一个主题材包；创意里另有重生、穿越等设定时，勾选为叠加元素，其世界规则、禁忌和开篇必备交代一并冻结。 */
    public static function storyElementsField(): Select
    {
        return Select::make('story_elements')->label('叠加设定元素（可选）')->multiple()->maxItems(3)->native(false)
            ->options(fn (Get $get): array => array_diff_key(StoryPreset::options('genre'), [(string) $get('genre_pack') => true]))
            ->placeholder('例如历史题材里的主角是穿越来的，就勾选“穿越”')
            ->helperText('选中的题材包只取世界规则、禁忌和开篇必备交代，爽点类型和节奏仍按主题材包。');
    }

    /** 时代资料：作者确认过的时代常理、机构职权和口语，设定里的社会秩序以它为准，避免模型写错年代体制。 */
    public static function eraField(): Select
    {
        return Select::make('era_preset')->label('时代资料（可选）')->options(fn (): array => StoryPreset::options('era'))->native(false)->placeholder('不使用')
            ->helperText('故事放在真实年代（例如八十年代小镇）时建议选上：设定里各机构管什么、管不了什么、当时怎么说话，以这份资料为准。资料在“题材与文风”后台维护。');
    }

    /** 原始创意，原样保存。 */
    public static function premiseField(): Textarea
    {
        return Textarea::make('premise_raw')->label('原始创意')->required()->rows(10)
            ->placeholder('写下故事背景、人物目标和主要矛盾，保留你希望实现的具体细节。')
            ->helperText('保存后原样进入设定、大纲和正文。只有一两句时，用右上角「AI助手」的「整理创意」定方向，满意后写入这里。')->regex('/(*UCP)\S/u')
            ->validationMessages(['required' => '请输入原始创意。', 'regex' => '原始创意不能只包含空白。']);
    }

    /** 一项补充创作要求。 */
    public static function briefField(string $key): Textarea
    {
        return Textarea::make('creative_brief.'.$key)->label(CreateNovelService::BRIEF_FIELDS[$key])->rows(2)->maxLength(2000)
            ->placeholder(self::BRIEF_HINTS[$key]);
    }

    /** 篇幅与预算字段。 */
    public static function lengthFields(): array
    {
        return [
            // 预填值来自通用设置的“新书默认值”。
            self::integerField('target_chapters', '目标章数', app(GeneralSettings::class)->default_target_chapters)->suffix('章'),
            self::integerField('chapter_length_policy.min_characters', '每章字数下限', app(GeneralSettings::class)->default_min_characters)->suffix('字'),
            self::integerField('chapter_length_policy.max_characters', '每章字数上限', app(GeneralSettings::class)->default_max_characters)->suffix('字')
                ->gte('chapter_length_policy.min_characters'),
            TextInput::make('expected_words')->label('总字数（可选）')->numeric()->integer()->minValue(1)->maxValue(2147483647)
                ->suffix('字')->live(onBlur: true)->columnSpanFull()
                ->helperText('例如 1000000。按每章上限估算目标章数，仍可改章数。只存下来，不写进生成要求。')
                ->afterStateUpdated(function (mixed $state, Get $get, Set $set): void {
                    $chapters = self::chaptersForWords($state, $get('chapter_length_policy.max_characters'));
                    if ($chapters !== null) {
                        $set('target_chapters', $chapters);
                    }
                })
                ->validationMessages(['integer' => '总字数必须为整数。', 'min' => '总字数必须大于0。', 'max' => '总字数超出允许范围。']),
            TextInput::make('budget_amount')->label('本书金额预算（可选）')->regex('/\A\d{1,12}(?:\.\d{1,8})?\z/')->live(onBlur: true)
                ->helperText('可选。只用来对照花费，余额用完或没登记单价都不会拦住请求。')->columnSpan(2),
            Select::make('budget_currency')->label('币种')->options(self::CURRENCIES)->default(fn (): string => app(GeneralSettings::class)->default_budget_currency)->native(false)->requiredWith('budget_amount'),
        ];
    }

    /** 生产方式、模型与评审严格度字段。 */
    public static function productionFields(): array
    {
        return [
            Radio::make('production_mode')->label('生产方式')->options(self::MODES)->default(fn (): string => app(GeneralSettings::class)->default_production_mode)->required()->live(),
            Select::make('automatic_model')->label('模型（可选）')->options(ModelProfiles::options())->native(false)
                ->placeholder(fn (): string => '使用通用设置的默认模型：'.app(GeneralSettings::class)->default_model)
                ->helperText('只对这本书生效，不修改全局设置。'),
            // 按步骤选模型：例如正文用写作能力强的模型，检查与评审用便宜的模型；没选的步骤用上面的模型。
            Section::make('各步骤模型（可选）')->compact()->collapsible()->collapsed()->columns(2)
                ->description('没选的步骤用上面的模型。写作能力强的模型更贵，费用在小说页按步骤分项显示；之后可在小说页“各步骤模型”里修改。')
                ->schema(self::stageModelFields()),
            Radio::make('review_strictness')->label('评审严格度')->options(ReviewStrictness::options())->descriptions(collect(ReviewStrictness::cases())->mapWithKeys(fn (ReviewStrictness $case): array => [$case->value => $case->description()])->all())
                ->default(ReviewStrictness::Loose->value)->required()->helperText('决定提交评审拦下哪些问题。没拦下的问题仍会列在章节页，可以事后手改。之后可在小说页修改。'),
        ];
    }

    /** 确认启动步骤。 */
    public static function launchStep(): Step
    {
        return Step::make('确认启动')->schema([
            Section::make('即将启动')->schema([
                View::make('filament.resources.novels.partials.launch-summary')
                    ->viewData(fn (Get $get): array => self::summary($get)),
            ]),
        ]);
    }

    /** 启动前的确认摘要：按组给出标签、值和补充说明。
     * @return array{groups: list<array{title: string, rows: list<array{label: string, value: string, note?: string}>}>, notice: string}
     */
    public static function summary(Get $get, bool $preparing = false): array
    {
        $chapters = (int) $get('target_chapters');
        $mode = $preparing ? 'manual' : (string) ($get('production_mode') ?? 'manual');
        $model = $get('automatic_model') ?: app(GeneralSettings::class)->default_model;
        $batches = OutlineGenerationService::batchCount(max(1, $chapters));
        $modeText = self::MODES[$mode] ?? $mode;
        [$modeTitle, $modeDetail] = array_pad(explode('：', $modeText, 2), 2, '');
        $book = [
            ['label' => '书名', 'value' => $get('title') ?: '（未填写）'],
            ['label' => '篇幅', 'value' => $chapters.'章，每章'.$get('chapter_length_policy.min_characters').'～'.$get('chapter_length_policy.max_characters').'字'.(filled($get('expected_words')) ? '，约'.$get('expected_words').'字' : '')],
            ['label' => '题材', 'value' => StoryPreset::options('genre')[(string) $get('genre_pack')] ?? '未选题材包'],
            ['label' => '文风', 'value' => StoryPreset::options('style')[$get('style_preset')] ?? '未选文风'],
            ['label' => '文风强度', 'value' => StoryProfile::INTENSITIES[StoryProfile::intensityKey($get('style_intensity'))]],
        ];
        $layers = array_values(array_intersect_key(StoryPreset::options('style'), array_flip((array) $get('style_layers'))));
        if ($layers !== []) {
            $book[] = ['label' => '叠加文风', 'value' => implode('、', $layers)];
        }
        $boosts = array_values(array_intersect_key(StoryProfile::STYLE_BOOSTS, array_flip((array) $get('style_boosts'))));
        if ($boosts !== []) {
            $book[] = ['label' => '人味', 'value' => implode('', $boosts)];
        }
        if (filled($get('genre'))) {
            $book[] = ['label' => '题材补充', 'value' => (string) $get('genre')];
        }
        $elements = array_values(array_intersect_key(StoryPreset::options('genre'), array_flip((array) $get('story_elements'))));
        if ($elements !== []) {
            $book[] = ['label' => '叠加设定', 'value' => implode('、', $elements)];
        }
        if (filled($get('era_preset'))) {
            $book[] = ['label' => '时代资料', 'value' => StoryPreset::options('era')[$get('era_preset')] ?? (string) $get('era_preset')];
        }
        $production = [
            ['label' => '生产方式', 'value' => $modeTitle, 'note' => $modeDetail],
            ['label' => '模型', 'value' => (string) $model],
        ];
        if (($stages = self::stageModelLines($get, (string) $model)) !== '') {
            $production[] = ['label' => '各步骤', 'value' => $stages];
        }
        $production[] = ['label' => '评审严格度', 'value' => (ReviewStrictness::tryFrom((string) $get('review_strictness')) ?? ReviewStrictness::Loose)->label()];
        $production[] = ['label' => '预算', 'value' => filled($get('budget_amount')) ? $get('budget_amount').' '.(self::CURRENCIES[$get('budget_currency')] ?? $get('budget_currency')) : '未设（金额只记录，不阻断请求）'];
        $requests = match ($mode) {
            'auto_first' => [2 + $batches + 5, 2 + $batches + 7],
            'auto_ten' => [2 + $batches + 50, 2 + $batches + 70],
            default => [1, 1],
        };
        if ($preparing) {
            $production = array_values(array_filter($production, fn (array $row): bool => ! in_array($row['label'], ['生产方式', '评审严格度'], true)));
            $model = $get('stage_models.setting') ?: $model;
        }
        $forecast = app(CostForecast::class)->range((string) $model, $requests[0], $requests[1], $mode === 'manual' ? 4096 : 8192);
        $requestNote = $requests[0] === $requests[1] ? $requests[0].'次请求' : '约'.$requests[0].'～'.$requests[1].'次请求';
        $cost = $forecast['known']
            ? ['label' => '预计费用', 'value' => '约'.NovelBudget::money($forecast['low'], $forecast['currency']).'～'.NovelBudget::money($forecast['high'], $forecast['currency']), 'note' => $requestNote.'。按已登记单价和该模型历史平均用量估算，上限按输出上限计；实际以账单为准。']
            : ['label' => '预计费用', 'value' => '金额无法估算', 'note' => $requestNote.'。模型'.$model.'尚未登记单价，不代表免费，可在“模型单价”登记。'];

        return [
            'groups' => [
                ['title' => '这本书', 'rows' => $book],
                ['title' => '生产安排', 'rows' => $production],
                ['title' => '本次启动', 'rows' => [
                    ['label' => '这一步', 'value' => match ($mode) {
                        'auto_first' => '设定、设定决策约2次，大纲'.$batches.'批，第1章约5～7次。失败会自动恢复一次，再失败则停下等你处理。',
                        'auto_ten' => '设定、设定决策约2次，大纲'.$batches.'批，前10章每章约5～7次（合计约50～70次）。失败会自动恢复一次，再失败则停下等你处理。',
                        default => '只发送1次设定请求。之后每一步都由你在工作台确认再启动。',
                    }],
                    $cost,
                ]],
            ],
            'notice' => '启动后会立即调用模型并产生费用。所有请求和失败都会记录在“费用明细”。',
        ];
    }

    /** 各步骤模型的选择框，字段为 stage_models.<步骤>；建书向导与小说页共用。
     * @return list<Select>
     */
    public static function stageModelFields(?array $current = null): array
    {
        return array_map(fn (string $stage, array $meta): Select => Select::make('stage_models.'.$stage)->label($meta[0].'模型')
            ->options(ModelProfiles::options($current[$stage] ?? null))->native(false)->placeholder('与本书模型相同')->helperText($meta[1]),
            array_keys(StageModels::STAGES), StageModels::STAGES);
    }

    /** 确认页摘要：与本书模型不同的步骤模型。 */
    private static function stageModelLines(Get $get, string $model): string
    {
        $parts = [];
        foreach (StageModels::STAGES as $stage => $meta) {
            $chosen = $get('stage_models.'.$stage);
            if (filled($chosen) && $chosen !== $model) {
                $parts[] = $meta[0].'：'.$chosen;
            }
        }

        return implode("\n", $parts);
    }

    /** 总字数按每章上限估算章数。空值或上限无效时不改已填的章数。 */
    public static function chaptersForWords(mixed $words, mixed $maxCharacters): ?int
    {
        if (! is_numeric($words) || ! is_numeric($maxCharacters)) {
            return null;
        }
        $words = (int) $words;
        $maxCharacters = (int) $maxCharacters;
        if ($words < 1 || $maxCharacters < 1) {
            return null;
        }

        return max(1, (int) ceil($words / $maxCharacters));
    }

    /** 统一正整数边界与中文反馈，JSON 内的数值在应用服务中转换为整数。 */
    private static function integerField(string $name, string $label, int $default): TextInput
    {
        return TextInput::make($name)->label($label)->numeric()->integer()->required()
            ->minValue(1)->maxValue(2147483647)->default($default)
            ->validationMessages([
                'required' => '请填写:attribute。', 'integer' => ':attribute必须为整数。',
                'min' => ':attribute必须大于0。', 'max' => ':attribute超出允许范围。',
                'gte' => '每章字数上限不得小于下限。',
            ]);
    }
}
