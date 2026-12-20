<?php

namespace App\Filament\Resources\Novels\Pages;

use App\Enums\GenerationMode;
use App\Enums\NovelStatus;
use App\Enums\ReviewStrictness;
use App\Enums\Stage;
use App\Enums\StageStatus;
use App\Filament\Resources\Novels\NovelResource;
use App\Filament\Resources\Novels\Schemas\NovelForm;
use App\Filament\Resources\Novels\Schemas\SettingConfirmationForm;
use App\Models\CostLog;
use App\Models\Novel;
use App\Models\ProductionRun;
use App\Models\StoryPreset;
use App\Models\User;
use App\Services\Ai\CostForecast;
use App\Services\Ai\ModelProfiles;
use App\Services\Pipeline\BookAuthorship;
use App\Services\Pipeline\CanonicalBaselines;
use App\Services\Pipeline\ConfirmSettingService;
use App\Services\Pipeline\ContentGenerationService;
use App\Services\Pipeline\FormalChapterExport;
use App\Services\Pipeline\MasterOutline;
use App\Services\Pipeline\NovelBudget;
use App\Services\Pipeline\NovelProgressQuery;
use App\Services\Pipeline\OutlineGenerationService;
use App\Services\Pipeline\ProductionRunService;
use App\Services\Pipeline\StageModels;
use App\Services\Pipeline\StoryProfile;
use App\Services\Pipeline\StoryStructure;
use App\Settings\GeneralSettings;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** 小说只读详情与明确规划动作；确认设定和发送付费请求相互独立。 */
class ViewNovel extends ViewRecord
{
    protected static string $resource = NovelResource::class;

    /** 单本小说子导航中的名称。 */
    protected static ?string $navigationLabel = '概览';

    /** 子导航排序。 */
    protected static ?int $navigationSort = 0;

    /** 子导航不用默认的眼睛图标，改用与分组内页面（如“设定版本”）相同的圆点标记，保持左侧对齐一致。 */
    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return new HtmlString('<span class="fi-sidebar-item-grouped-border"><span class="fi-sidebar-item-grouped-border-part"></span></span>');
    }

    /** 当前页时圆点改用主色；圆点包在图标容器内，Filament 只匹配直接子元素的激活样式不会生效，这里直接着色。 */
    public static function getActiveNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return new HtmlString('<span class="fi-sidebar-item-grouped-border"><span class="fi-sidebar-item-grouped-border-part" style="background-color: var(--primary-700)"></span></span>');
    }

    /** 请求预算由已冻结的细纲开关和当前修订设置共同决定。 */
    /** 单章生成只确认本章请求上限；本书执行总上限不足时按本章上限补足，不会调低。 */
    private function executionLimitFor(int $requestLimit): int
    {
        return max($this->getRecord()->max_execution_count, $this->getRecord()->execution_count + $requestLimit);
    }

    private function contentRequestCap(): int
    {
        $plan = $this->getRecord()->outlinePlans()->usable()->latest('id')->first();

        $retries = app(GeneralSettings::class)->auto_revise_on_check_failure ? 1 : 0;

        return (data_get($plan?->config, 'enable_fine_outline', true) ? 3 : 2) + 2 * ($retries + ContentGenerationService::extraCycles($this->getRecord()->generation_config));
    }

    /** 动作只调用应用服务，禁止直接编辑运行字段或已有产物。
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        $actions = [
            // 正式导出对手动和自动生成小说均开放，只导出从第一章开始的连续正式版本。
            Action::make('exportFormal')->label('导出正式章节')->visible(fn (): bool => $this->getRecord()->chapters_done > 0)
                ->modalHeading('导出 TXT / Markdown')->modalDescription('从第1章导出至指定章，包含目录。仅使用正式提交版本，缺章或来源损坏时拒绝导出。不调用AI。')
                ->schema([
                    Select::make('format')->label('文件格式')->options(['txt' => 'TXT（UTF-8）', 'md' => 'Markdown（UTF-8）'])->default('txt')->required()->native(),
                    TextInput::make('end_chapter')->label('截至正式章号')->integer()->minValue(1)->maxValue(fn (): int => $this->getRecord()->chapters_done)->default(fn (): int => min(10, $this->getRecord()->chapters_done))->required(),
                ])->action(function (array $data): ?StreamedResponse {
                    try {
                        $export = app(FormalChapterExport::class)->build($this->getRecord()->id, (int) $data['end_chapter'], $data['format']);
                    } catch (InvalidArgumentException $exception) {
                        Notification::make()->danger()->title('导出未执行')->body($exception->getMessage())->send();

                        return null;
                    }

                    // 闭包仅输出已冻结字节，不在响应流中重新读取数据库。
                    return response()->streamDownload(function () use ($export): void {
                        echo $export['content'];
                    }, $export['filename'], ['Content-Type' => $export['mime'], 'Cache-Control' => 'private, no-store']);
                }),
            // 其他页面入口在左侧子导航；有在途运行时额外给出进度入口。
            Action::make('viewRun')->label('查看运行进度')->url(fn (): string => NovelResource::getUrl('run', ['record' => $this->getRecord()]))
                ->visible(fn (): bool => ProductionRun::activeFor($this->getRecord()->id) !== null),
            Action::make('generateFirstChapter')->label('生成第1章')->modalHeading('生成首章候选并独立检查推进')
                ->visible(fn (): bool => $this->getRecord()->outlinePlans()->usable()->exists() && ! $this->getRecord()->chapters()->exists())
                ->modalDescription(fn (): HtmlString => $this->briefing('生成首章候选并做独立推进检查；经你批准后才成为正式稿。', '仅生成首章候选，不代表正式稿。'.$this->chapterModels().'，启动时冻结；本小说剩余执行额度'.max(0, $this->getRecord()->max_execution_count - $this->getRecord()->execution_count).'次。启用细纲时依次调用细纲、正文、独立推进检查；细纲和检查各4096输出Token，正文按模型冻结为'.$this->chapterOutputTokens().'（推理与正文共用这一上限）。请求总上限以下方数值为准，默认开启细纲最多5次、关闭最多4次，最多修订一次；全局设置为0时不修订。篇幅或分段未通过时，在请求总上限内逐场景修复，并为推进检查保留一次请求；技术失败或额度不足立即停止。通用设置保持不变，金额未知不代表免费。'.$this->forecast($this->chapterRequestFloor(), $this->contentRequestCap())))
                ->schema([
                    TextInput::make('request_limit')->label('本章请求总上限（含细纲、检查及修订）')->helperText('本书执行总上限不足时，按本章请求总上限自动补足。')->integer()->minValue(1)->maxValue(2147483647)->maxValue(fn (): int => $this->contentRequestCap())->default(fn (): int => $this->contentRequestCap())->required(),
                    Textarea::make('reason')->label('本次覆盖通用额度的原因')->default('首章2500至3500字，不修改通用设置')->required(),
                    $this->unknownConfirmation(),
                    Checkbox::make('accept_request')->label('我确认按上述请求上限使用真实模型并产生费用；当前首章候选尚未获得正式稿批准。')->accepted(),
                ])->action(function (array $data): void {
                    try {
                        app(ContentGenerationService::class)->start($this->getRecord(), Filament::auth()->user(), $this->bodyTokens(), (int) $data['request_limit'], $data['reason'], $this->executionLimitFor((int) $data['request_limit']), confirmUnknown: (bool) ($data['confirm_unknown'] ?? false));
                    } catch (InvalidArgumentException $exception) {
                        Notification::make()->danger()->title('首章操作未执行')->body($exception->getMessage())->send();

                        return;
                    }
                    $this->redirect(NovelResource::getUrl('content', ['record' => $this->getRecord()]));
                }),
            // 手动逐章：已正式提交的下一章，连续性与额度校验由正文服务再次执行。
            Action::make('generateNextChapter')->label(fn (): string => '生成第'.($this->getRecord()->chapters_done + 1).'章')->modalHeading(fn (): string => '生成第'.($this->getRecord()->chapters_done + 1).'章候选并独立检查推进')
                ->visible(fn (): bool => $this->canContinueWriting())
                ->modalDescription(fn (): HtmlString => $this->briefing('生成第'.($this->getRecord()->chapters_done + 1).'章候选并做独立推进检查；通过评审并经你批准后才正式提交。', '仅生成候选，通过评审并由你批准后才正式提交。'.$this->chapterModels().'，启动时冻结；正文输出上限'.$this->chapterOutputTokens().'（推理与正文共用）。本小说剩余执行额度'.max(0, $this->getRecord()->max_execution_count - $this->getRecord()->execution_count).'次。金额未知不代表免费。'.$this->forecast($this->chapterRequestFloor(), $this->contentRequestCap())))
                ->schema([
                    TextInput::make('request_limit')->label('本章请求总上限（含细纲、检查及修订）')->helperText('本书执行总上限不足时，按本章请求总上限自动补足。')->integer()->minValue(1)->maxValue(fn (): int => $this->contentRequestCap())->default(fn (): int => $this->contentRequestCap())->required(),
                    Textarea::make('reason')->label('本次生成原因')->default(fn (): string => '手动生成第'.($this->getRecord()->chapters_done + 1).'章')->required(),
                    $this->unknownConfirmation(),
                    Checkbox::make('accept_request')->label('我确认按上述请求上限使用真实模型并产生费用；候选尚未获得正式稿批准。')->accepted(),
                ])->action(function (array $data): void {
                    $number = $this->getRecord()->chapters_done + 1;
                    try {
                        app(ContentGenerationService::class)->start($this->getRecord(), Filament::auth()->user(), $this->bodyTokens(), (int) $data['request_limit'], $data['reason'], $this->executionLimitFor((int) $data['request_limit']), chapterNumber: $number, confirmUnknown: (bool) ($data['confirm_unknown'] ?? false));
                    } catch (InvalidArgumentException $exception) {
                        Notification::make()->danger()->title('第'.$number.'章生成未执行')->body($exception->getMessage())->send();

                        return;
                    }
                    $this->redirect(NovelResource::getUrl('content', ['record' => $this->getRecord(), 'chapter' => $number]));
                }),
            // 续写授权：从下一章起自动生成并正式提交，单次最多十章，范围与模型冻结在运行上。
            Action::make('extendProduction')->label('继续自动生成')->modalHeading('授权自动生成后续章节')
                ->visible(fn (): bool => $this->canContinueWriting())
                ->modalDescription(fn (): HtmlString => $this->briefing('从第'.($this->getRecord()->chapters_done + 1).'章起自动生成并正式提交，最多'.$this->extendLimit().'章；任何门禁未通过都会停下等你处理。', '从第'.($this->getRecord()->chapters_done + 1).'章起自动生成、评审、提取并正式提交，自动采纳通过校验的新实体；任何门禁未通过都会停下等你处理。单次最多'.ProductionRunService::continuationLimit().'章，会产生模型费用，金额未知不代表免费；不代表人工全文阅读。'.$this->forecast(5 * $this->extendLimit(), 7 * $this->extendLimit(), '按最多'.$this->extendLimit().'章估算：')))
                ->schema([
                    TextInput::make('count')->label('授权章数')->integer()->minValue(1)->maxValue(fn (): int => $this->extendLimit())->default(fn (): int => $this->extendLimit())->required()
                        ->helperText(fn (): string => '本次范围：第'.($this->getRecord()->chapters_done + 1).'章起，最多'.$this->extendLimit().'章。'),
                    Select::make('model')->label('模型（可选）')->options(ModelProfiles::options())->native(false)->placeholder('沿用本书生成模型：'.($this->getRecord()->generation_config['model'] ?? app(GeneralSettings::class)->default_model))
                        ->helperText('替代本书模型；在“各步骤模型”里单独指定过的步骤仍用指定的模型。'),
                    Textarea::make('reason')->label('授权原因')->required()->maxLength(2000),
                    Checkbox::make('accept_request')->label('我授权在上述范围内自动生成并正式提交，接受相应模型费用。')->accepted(),
                ])->action(function (array $data): void {
                    try {
                        app(ProductionRunService::class)->extend($this->getRecord()->id, Filament::auth()->user(), (int) $data['count'], filled($data['model'] ?? null) ? $data['model'] : null, $data['reason']);
                    } catch (InvalidArgumentException $exception) {
                        Notification::make()->danger()->title('续写授权未执行')->body($exception->getMessage())->send();

                        return;
                    }
                    Notification::make()->success()->title('续写已启动')->body('可在运行详情查看进度、请求次数和失败恢复。')->send();
                    $this->redirect(NovelResource::getUrl('run', ['record' => $this->getRecord()]));
                }),
            // 调整未来预算：只影响之后的请求，历史费用与预留不改写，原因写入预算记录。
            Action::make('adjustBudget')->label('调整预算')->modalHeading('调整本书金额预算')
                ->modalDescription(fn (): string => app(NovelBudget::class)->describe($this->getRecord()).' 清空金额即取消预算。预算只记录花费，用完也不会拦住请求。')
                ->fillForm(fn (): array => ['amount' => $this->getRecord()->budget_amount === null ? null : (string) $this->getRecord()->budget_amount, 'currency' => $this->getRecord()->budget_currency ?? 'CNY'])
                ->schema([
                    TextInput::make('amount')->label('预算金额')->regex('/\A\d{1,12}(?:\.\d{1,8})?\z/'),
                    Select::make('currency')->label('币种')->options(['CNY' => '人民币（CNY）', 'USD' => '美元（USD）'])->native(false)->required(),
                    Textarea::make('reason')->label('调整原因')->required()->maxLength(2000),
                ])->action(function (array $data): void {
                    app(NovelBudget::class)->set($this->getRecord()->id, Filament::auth()->user(), $data['amount'] ?? null, $data['currency'], $data['reason']);
                    Notification::make()->success()->title('预算已更新')->body(app(NovelBudget::class)->describe($this->getRecord()->refresh()))->send();
                }),
            Action::make('retargetProfile')->label('调整题材与文风')->visible(fn (): bool => $this->getRecord()->settingConfirmations()->doesntExist())
                ->modalHeading('锁定前调整题材与文风')
                ->modalDescription('核心设定确认后不能再改。已经生成的设定稿不会自动重写；之后新的大纲和正文按这次选择。')
                ->fillForm(fn (): array => [
                    'genre_pack' => $this->getRecord()->story_profile['genre']['key'] ?? null,
                    'style_preset' => $this->getRecord()->story_profile['style']['key'] ?? null,
                    'style_layers' => array_column($this->getRecord()->story_profile['style_layers'] ?? [], 'key'),
                    'style_boosts' => $this->getRecord()->story_profile['style_boosts'] ?? [],
                    'story_elements' => array_column($this->getRecord()->story_profile['elements'] ?? [], 'key'),
                    'era_preset' => $this->getRecord()->story_profile['era']['key'] ?? null,
                    'style_intensity' => StoryProfile::intensityPosition($this->getRecord()->story_profile['style_intensity'] ?? 'mid'),
                ])
                ->schema([
                    Select::make('genre_pack')->label('题材包')->options(fn (): array => StoryPreset::options('genre'))->native(false)->placeholder('不使用'),
                    Select::make('style_preset')->label('文风')->options(fn (): array => StoryPreset::options('style'))->native(false)->required()->live()
                        ->afterStateUpdated(function (?string $state, Get $get, Set $set): void {
                            $set('style_layers', array_values(array_filter((array) $get('style_layers'), fn (mixed $key): bool => $key !== $state)));
                        }),
                    NovelForm::styleLayers(),
                    NovelForm::styleBoosts(),
                    Select::make('story_elements')->label('叠加设定元素')->multiple()->maxItems(3)->options(fn (): array => StoryPreset::options('genre'))->native(false),
                    Select::make('era_preset')->label('时代资料')->options(fn (): array => StoryPreset::options('era'))->native(false)->placeholder('不使用'),
                    NovelForm::styleIntensity(),
                ])->action(function (array $data): void {
                    try {
                        StoryProfile::retarget($this->getRecord(), $data['genre_pack'] ?? null, $data['style_preset'] ?? null, array_values($data['story_elements'] ?? []), $data['era_preset'] ?? null, $data['style_intensity'] ?? 'mid', array_values($data['style_layers'] ?? []), array_values($data['style_boosts'] ?? []));
                    } catch (InvalidArgumentException $exception) {
                        Notification::make()->danger()->title('题材与文风未改')->body($exception->getMessage())->send();

                        return;
                    }
                    Notification::make()->success()->title('题材与文风已更新')->send();
                }),
            // 评审严格度只影响之后新建的提交准备，进行中和已完成的准备沿用各自冻结的口径。
            Action::make('adjustReviewStrictness')->label('评审严格度')->modalHeading('调整提交评审严格度')
                ->modalDescription('只影响之后新开始的提交评审；已在评审中的章节沿用原来的严格度。')
                ->fillForm(fn (): array => ['review_strictness' => $this->getRecord()->review_strictness->value])
                ->schema([
                    Radio::make('review_strictness')->label('评审严格度')->options(ReviewStrictness::options())
                        ->descriptions(collect(ReviewStrictness::cases())->mapWithKeys(fn (ReviewStrictness $case): array => [$case->value => $case->description()])->all())->required(),
                ])->action(function (array $data): void {
                    $this->getRecord()->update(['review_strictness' => ReviewStrictness::from($data['review_strictness'])]);
                    Notification::make()->success()->title('评审严格度已改为「'.$this->getRecord()->review_strictness->label().'」')->send();
                }),
            // 按步骤选模型：设定、全书大纲、章节大纲、细纲、正文、检查与评审可各用一个模型；只影响之后新开始的请求。
            Action::make('adjustStageModels')->label('各步骤模型')->modalHeading('设置各步骤模型')
                ->visible(fn (): bool => $this->getRecord()->generation_config !== null)
                ->modalDescription(fn (): string => '没选的步骤用本书模型（'.($this->getRecord()->generation_config['model'] ?? app(GeneralSettings::class)->default_model).'）。'
                    .'只影响之后新开始的请求：设定在重试时生效；章节大纲在“继续大纲”或生成下一卷时生效；细纲、正文、检查与评审在之后新开始的章节生效。已在进行的请求沿用原来的模型。')
                ->fillForm(fn (): array => ['stage_models' => StageModels::configured($this->getRecord()->generation_config)])
                ->schema(fn (): array => NovelForm::stageModelFields(StageModels::configured($this->getRecord()->generation_config)))
                ->action(function (array $data): void {
                    $this->getRecord()->update(['generation_config' => StageModels::store($this->getRecord()->generation_config, (array) ($data['stage_models'] ?? []))]);
                    Notification::make()->success()->title('各步骤模型已保存')->body(StageModels::summary($this->getRecord()->generation_config))->send();
                }),
            // 作者接管：当前登录账号不是本书作者时出现；接管后原账号不能再核对、提交本书章节。
            Action::make('takeOverBook')->label('接管本书')->color('warning')->modalHeading('接管本书作者身份')
                ->visible(fn (): bool => ($author = app(BookAuthorship::class)->currentAuthorId($this->getRecord())) !== null && $author !== Filament::auth()->id())
                ->modalDescription(fn (): string => '本书当前作者是「'.(User::find(app(BookAuthorship::class)->currentAuthorId($this->getRecord()))?->name ?? '未知').'」。接管后由你记录全文核对、准备提交、正式提交和修订本书章节，原账号不能再操作；接管人和原因会留档。本书有进行中的生成、提交或未完成的自动生成授权时不能接管。')
                ->schema([Textarea::make('reason')->label('接管原因')->required()->maxLength(2000), Checkbox::make('confirm')->label('我确认接管本书，由我对之后的核对与提交负责')->accepted()])
                ->action(function (array $data): void {
                    try {
                        app(BookAuthorship::class)->takeOver($this->getRecord(), Filament::auth()->user(), $data['reason']);
                        Notification::make()->success()->title('已接管本书')->body('之后本书的核对与提交由你完成。')->send();
                    } catch (InvalidArgumentException $exception) {
                        Notification::make()->danger()->title('未能接管')->body($exception->getMessage())->send();
                    }
                }),
            Action::make('viewContent')->label('查看首章候选')->url(fn (): string => NovelResource::getUrl('content', ['record' => $this->getRecord()]))
                ->visible(fn (): bool => $this->getRecord()->chapters()->exists()),
            Action::make('refreshStatus')->label('刷新状态')->action(fn () => $this->getRecord()->refresh()),
            Action::make('confirmSetting')->label('确认设定')->modalHeading('修订并确认设定版本')->modalSubmitActionLabel('保存确认版本')
                ->visible(fn (): bool => $this->canConfirmSetting())
                ->fillForm(fn (): array => app(ConfirmSettingService::class)->draft($this->getRecord()))
                ->schema(SettingConfirmationForm::components())
                ->action(function (array $data): void {
                    try {
                        $confirmation = app(ConfirmSettingService::class)->confirm($this->getRecord(), Filament::auth()->user(), $data);
                    } catch (InvalidArgumentException) {
                        throw ValidationException::withMessages(['setting' => '设定结构或必填内容不完整，请检查后再确认。']);
                    }
                    Notification::make()->success()->title('设定版本已确认')->body('确认编号：'.$confirmation->id.'。尚未调用模型，请另行点击“生成大纲”。')->send();
                    $this->getRecord()->refresh();
                }),
            Action::make('generateOutline')->label('生成大纲')->modalHeading('启动真实大纲生成')
                ->visible(fn (): bool => $this->canStartOutline())
                ->modalDescription(fn (): HtmlString => $this->briefing(MasterOutline::frozen($this->getRecord()->generation_config)
                    ? '先生成全书大纲与分卷（1次请求），你审阅分卷后点“继续大纲”，再按卷生成章节大纲（每批10章，先生成前两卷）；额度不足会暂停，不自动增加。'
                    : '按每批10章生成章节大纲（新书首批5章），约'.OutlineGenerationService::batchCount($this->getRecord()->target_chapters).'批；额度不足会暂停，不自动增加。', $this->startDescription()))
                ->schema([
                    Select::make('confirmation_id')->label('确认设定版本')->required()->native()
                        ->options(fn (): array => $this->getRecord()->settingConfirmations()->orderByDesc('id')->get()->mapWithKeys(fn ($confirmation): array => [$confirmation->id => '确认记录 #'.$confirmation->id.' · '.mb_substr($confirmation->content_hash, 0, 12)])->all())
                        ->default(fn (): ?int => $this->getRecord()->settingConfirmations()->max('id')),
                    Checkbox::make('accept_request')->label('我确认按上述批次数和剩余额度调用真实模型，产生费用；失败即停。')->accepted(),
                ])
                ->action(function (array $data): void {
                    app(OutlineGenerationService::class)->start($this->getRecord(), (int) $data['confirmation_id'], Filament::auth()->user());
                    $this->outlineNotice();
                    $this->redirect(NovelResource::getUrl(MasterOutline::frozen($this->getRecord()->generation_config) ? 'master' : 'outline', ['record' => $this->getRecord()]));
                }),
            // 按卷滚动：当前卷和下一卷的章节大纲已生成，写到最后一卷时再生成后面一卷。
            Action::make('extendVolume')->label(fn (): string => '生成下一'.$this->segmentName().'章节大纲')->modalHeading(fn (): string => '生成下一'.$this->segmentName().'的章节大纲')
                ->visible(fn (): bool => $this->getRecord()->outlinePlans()->where('status', 'volume_ready')->exists())
                ->modalDescription(function (): string {
                    $plan = $this->getRecord()->outlinePlans()->where('status', 'volume_ready')->latest('id')->first();
                    $units = MasterOutline::units($plan?->config);
                    $volume = $plan === null ? null : ($units ? app(StoryStructure::class)->unitAt($this->getRecord(), $plan->next_chapter) : app(StoryStructure::class)->volumeAt($this->getRecord(), $plan->next_chapter));

                    return '章节大纲已生成到第'.(($plan?->next_chapter ?? 1) - 1).'章。将生成'.($volume === null ? '后面' : ($units ? '单元' : '').'「'.$volume['title'].'」第'.$volume['start'].'至'.$volume['end'].'章').'的章节大纲，约每10章一次请求；按“卷与单元”页当前冻结的分卷和单元安排。';
                })
                ->action(function (): void {
                    $plan = $this->getRecord()->outlinePlans()->where('status', 'volume_ready')->latest('id')->firstOrFail();
                    try {
                        app(OutlineGenerationService::class)->extendVolume($plan->id, Filament::auth()->id());
                    } catch (ValidationException $exception) {
                        Notification::make()->danger()->title(collect($exception->errors())->flatten()->first() ?? '不能生成')->send();

                        return;
                    }
                    $this->outlineNotice();
                    $this->redirect(NovelResource::getUrl('master', ['record' => $this->getRecord()]));
                }),
            Action::make('continueOutline')->label('继续大纲')->modalHeading('显式继续现有大纲')
                ->visible(fn (): bool => $this->getRecord()->outlinePlans()->whereIn('status', ['paused', 'error'])->exists())
                ->modalDescription(fn (): string => $this->outlineResultUnknown()
                    ? '上一次请求没有返回结果，可能已经计费。勾选下面的确认后，只会重发这一次，已完成的全书大纲和章纲不会重跑。'
                    : '已完成的全书大纲和章纲不会重跑。提高上限仅作用于本小说并记录原因。')
                ->schema([
                    Checkbox::make('confirm_unknown')->label('已核查未知调用，接受可能重复计费。')
                        ->default(false)
                        ->rules(fn (): array => $this->outlineResultUnknown() ? ['accepted'] : [])
                        ->helperText(fn (): ?string => $this->outlineResultUnknown() ? '不勾选就不能继续。这一次可能已经计费。' : null),
                    TextInput::make('max_execution_count')->label('本小说执行上限（不自动增加）')->numeric()->integer()->minValue(1)->maxValue(2147483647)->required()->default(fn (): int => $this->getRecord()->max_execution_count),
                    Textarea::make('reason')->label('提高上限的原因')->rows(2),
                ])
                ->action(function (array $data): void {
                    $plan = $this->getRecord()->outlinePlans()->latest('id')->firstOrFail();
                    try {
                        app(OutlineGenerationService::class)->continue($plan->id, (bool) ($data['confirm_unknown'] ?? false), (int) $data['max_execution_count'], $data['reason'] ?? null, Filament::auth()->id());
                    } catch (ValidationException $exception) {
                        Notification::make()->danger()->title('还不能继续')->body(collect($exception->errors())->flatten()->first() ?? '请先核查后再继续。')->send();

                        return;
                    }
                    $this->outlineNotice();
                    $this->redirect(NovelResource::getUrl(MasterOutline::frozen($this->getRecord()->generation_config) ? 'master' : 'outline', ['record' => $this->getRecord()]));
                }),
        ];
        // 自动小说同样保留检索实验室及只读产物入口，推进与恢复仍经独占编排器。
        if (ProductionRun::activeFor($this->getRecord()->id) !== null) {
            return $this->grouped($this->highlight(array_values(array_filter($actions, fn (Action $action): bool => in_array($action->getName(), ['exportFormal', 'viewRun', 'viewContent', 'refreshStatus', 'adjustBudget'], true)))));
        }

        return $this->grouped($this->highlight($actions));
    }

    /** 低频操作收进“更多”菜单，页头只露出与下一步相关的按钮。
     * @param  list<Action>  $actions
     * @return list<Action|ActionGroup>
     */
    private function grouped(array $actions): array
    {
        $secondary = ['exportFormal', 'adjustBudget', 'takeOverBook', 'refreshStatus'];
        $more = array_values(array_filter($actions, fn (Action $action): bool => in_array($action->getName(), $secondary, true)));

        return [
            ...array_values(array_filter($actions, fn (Action $action): bool => ! in_array($action->getName(), $secondary, true))),
            ActionGroup::make($more)->label('更多')->icon('heroicon-m-ellipsis-horizontal')->button()->color('gray'),
        ];
    }

    /** 大纲请求发出后，用当前步骤的标题和说明提示作者，并让目标页自己刷新。 */
    private function outlineNotice(): void
    {
        $this->getRecord()->refresh();
        $progress = app(NovelProgressQuery::class)->for($this->getRecord());
        Notification::make()->title($progress['headline'])->body($progress['detail'])->send();
    }

    /** 上一次大纲请求没有返回可确认的结果时，继续前必须勾选核查。与继续服务的拦截条件一致。 */
    private function outlineResultUnknown(): bool
    {
        $novel = $this->getRecord();
        $uncertain = CostLog::query()->where('novel_id', $novel->id)->whereIn('status', ['unknown', 'pending'])->exists();
        $latest = $novel->stages()->where('stage', 'outline')->latest('id')->first();

        return $uncertain || data_get($latest?->output, 'data.outcome') === 'unknown';
    }

    /** 确认弹窗先给一句结论，计费与额度细则放进可展开段落，原文完整保留。 */
    private function briefing(string $summary, string $details): HtmlString
    {
        return new HtmlString('<p style="margin:0 0 .5rem">'.e($summary).'</p><details><summary style="cursor:pointer;color:var(--primary-600);font-size:.875rem">查看计费与额度说明</summary>'
            .'<div style="white-space:pre-line;margin-top:.5rem;font-size:.875rem;color:var(--gray-500)">'.e(trim($details)).'</div></details>');
    }

    /** 正文启动弹窗里的模型说明：细纲、正文、检查与评审各自的模型。 */
    private function chapterModels(): string
    {
        $config = $this->getRecord()->generation_config;

        return '细纲模型'.StageModels::model($config, 'fine').'、正文模型'.StageModels::model($config, 'draft').'、检查与评审模型'.StageModels::model($config, 'review');
    }

    /** 启动弹窗中的费用区间与预算余额提示。 */
    private function forecast(int $minRequests, int $maxRequests, string $prefix = ''): string
    {
        $model = StageModels::model($this->getRecord()->generation_config, 'draft');

        return "\n".$prefix.app(CostForecast::class)->range($model, $minRequests, $maxRequests, $this->chapterOutputTokens())['text']."\n".app(NovelBudget::class)->describe($this->getRecord());
    }

    /** 有未确认的未知调用时才要求勾选；确认只放开本章，不把金额改成已知。 */
    private function unknownConfirmation(): Checkbox
    {
        return Checkbox::make('confirm_unknown')->label('已核查未知调用，接受可能重复计费。')
            ->default(false)
            ->visible(fn (): bool => $this->unknownCallCount() > 0)
            ->rules(fn (): array => $this->unknownCallCount() > 0 ? ['accepted'] : [])
            ->helperText(fn (): ?string => $this->unknownCallCount() > 0 ? '本书有'.$this->unknownCallCount().'次调用没有确认结果，可能已经计费。不勾选就不能生成本章。这些记录的金额仍保持未知。' : null);
    }

    private function unknownCallCount(): int
    {
        return count(app(ContentGenerationService::class)->unacknowledgedUnknownIds($this->getRecord()));
    }

    /** 没有扩展输出配置的模型使用的正文基数，取通用设置并限制在 1～8192。 */
    private function bodyTokens(): int
    {
        return min(8192, max(1, app(GeneralSettings::class)->max_tokens_per_chapter));
    }

    /** 本次正文实际冻结的输出上限：模型有扩展容量时用该容量，否则用通用设置。 */
    private function chapterOutputTokens(): int
    {
        $model = StageModels::model($this->getRecord()->generation_config, 'draft');

        return ModelProfiles::extendedOutputTokens($model) ?? $this->bodyTokens();
    }

    /** 单章正文最少请求数：细纲（如启用）、正文、推进检查。 */
    private function chapterRequestFloor(): int
    {
        $plan = $this->getRecord()->outlinePlans()->usable()->latest('id')->first();

        return data_get($plan?->config, 'enable_fine_outline', true) ? 3 : 2;
    }

    /** 只把“下一步”对应的动作标为主色，其余为灰色，避免作者在多个按钮间猜测。
     * @param  list<Action>  $actions
     * @return list<Action>
     */
    private function highlight(array $actions): array
    {
        $primary = app(NovelProgressQuery::class)->for($this->getRecord())['action'];
        foreach ($actions as $action) {
            $action->color(in_array($action->getName(), [$primary, $primary === 'extendProduction' ? 'generateNextChapter' : null, 'viewRun'], true) ? 'primary' : 'gray');
        }

        return $actions;
    }

    /** 已正式提交至少一章、没有在途运行或候选、未达目标章数时，可以手动写下一章或授权续写。 */
    private function canContinueWriting(): bool
    {
        $novel = $this->getRecord();

        return $novel->generation_mode === GenerationMode::SettingReal && $novel->archived_at === null && $novel->status === NovelStatus::Paused
            && $novel->chapters_done >= 1 && $novel->chapters_done < $novel->target_chapters && app(CanonicalBaselines::class)->writable($novel, $novel->chapters_done + 1)
            && ! $novel->chapters()->where('number', '>', $novel->chapters_done)->exists()
            && $novel->outlinePlans()->usable()->exists() && ProductionRun::activeFor($novel->id) === null;
    }

    /** 续写授权章数上限：单次上限与剩余目标章数取小。 */
    private function extendLimit(): int
    {
        return max(1, min(ProductionRunService::continuationLimit(), $this->getRecord()->target_chapters - $this->getRecord()->chapters_done));
    }

    /** 仅成功的真实设定且尚未建立大纲时显示确认入口。 */
    private function canConfirmSetting(): bool
    {
        $novel = $this->getRecord();

        return $novel->generation_mode === GenerationMode::SettingReal && ! $novel->outlinePlans()->exists()
            && $novel->stages()->where('stage', Stage::Setting->value)->where('status', StageStatus::Completed->value)->exists();
    }

    /** 确认版本存在不等于已经同意发送模型请求。 */
    private function canStartOutline(): bool
    {
        return $this->canConfirmSetting() && $this->getRecord()->settingConfirmations()->exists();
    }

    /** 启动预览明确展示范围、调用次数和额度，不猜测未知模型价格。 */
    private function startDescription(): string
    {
        /** @var Novel $novel */
        $novel = $this->getRecord();

        return '目标'.$novel->target_chapters.'章，共'.OutlineGenerationService::batchCount($novel->target_chapters).'批；'.(MasterOutline::frozen($novel->generation_config) ? '全书大纲模型'.StageModels::model($novel->generation_config, 'master_outline').'，' : '').'章节大纲模型'.StageModels::model($novel->generation_config, 'outline').'，在启动时冻结。每批最多8192输出Token，剩余执行额度'.max(0, $novel->max_execution_count - $novel->execution_count).'次；不足则暂停，不自动增加。'.$this->forecast((int) ceil($novel->target_chapters / 10), (int) ceil($novel->target_chapters / 10));
    }

    /** 当前按段滚动的大纲计划的段落名称（单元或卷）。 */
    private function segmentName(): string
    {
        return MasterOutline::segmentName($this->getRecord()->outlinePlans()->where('status', 'volume_ready')->latest('id')->first()?->config);
    }
}
