<?php

namespace App\Filament\Resources\Novels\Pages;

use App\Filament\Resources\Novels\NovelResource;
use App\Filament\Support\HelpHint;
use App\Models\Chapter;
use App\Models\Foreshadow;
use App\Models\ForeshadowEvidence;
use App\Models\NovelOutlineChapter;
use App\Models\NovelStage;
use App\Models\StoryStructureVersion;
use App\Services\Pipeline\ForeshadowLedger;
use App\Services\Pipeline\OutlineForeshadows;
use App\Services\Pipeline\OutlineThreads;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Str;
use InvalidArgumentException;
use UnitEnum;

/** 线索走到哪些卷和单元，以及伏笔计划与正式证据。伏笔状态只能经追加证据推进。 */
class ViewForeshadows extends Page implements HasTable
{
    use InteractsWithRecord;
    use InteractsWithTable;

    /** 复用小说私有后台权限。 */
    protected static string $resource = NovelResource::class;

    /** 单本小说子导航中的名称。 */
    protected static ?string $navigationLabel = '线索与伏笔';

    /** 子导航排序。 */
    protected static ?int $navigationSort = 7;

    /** 子导航分组。 */
    protected static string|UnitEnum|null $navigationGroup = '本书设定';

    /** 中文页面标题。 */
    protected static ?string $title = '线索与伏笔';

    /** @var array{lines: list<string>, issues: list<string>}|null */
    private ?array $threadBoardCache = null;

    /** 解析当前小说并验证查看权限。 */
    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        abort_unless(NovelResource::canView($this->getRecord()), 403);
    }

    /** 线索时间轴和最近一批线索健康度在上，伏笔账本在下。到期提示基于下一章，计划不会被当作已经发生的事实。 */
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('线索')->compact()
                ->visible(fn (): bool => $this->threadBoard()['lines'] !== [] || $this->threadBoard()['issues'] !== [])
                ->description('每条线索在哪些卷和单元里出现。只列最近一批章纲的线索健康度。')
                ->schema([
                    TextEntry::make('thread_lines')->label('时间轴')->listWithLineBreaks()->bulleted()->extraAttributes(['style' => 'line-height: 1.8'])
                        ->visible(fn (): bool => $this->threadBoard()['lines'] !== [])
                        ->state(fn (): array => $this->threadBoard()['lines']),
                    TextEntry::make('thread_health')->label('线索健康度')->listWithLineBreaks()->bulleted()->extraAttributes(['style' => 'line-height: 1.8'])
                        ->visible(fn (): bool => $this->threadBoard()['issues'] !== [])
                        ->state(fn (): array => $this->threadBoard()['issues']),
                ]),
            Section::make('计划与正式事实')->compact()->description('新书的大纲首批会自动登记长程伏笔（来源标“大纲自动登记”，埋设前可撤回），也可以手工登记；带回收窗口的伏笔随正式提交自动流转。')->headerActions([HelpHint::action('先登记计划。带回收窗口的伏笔由正式提交时的正文自动流转（埋设、强化、回收），必回收伏笔在窗口末章未回收时会阻塞提交；旧伏笔仍可依据正式正文手工登记。已有未提交章节时暂停维护，避免改变冻结输入。')])->schema([
                TextEntry::make('due')->label('下一章提醒')->state(function (): string {
                    $number = $this->getRecord()->chapters_done + 1;
                    $count = Foreshadow::where('novel_id', $this->getRecord()->id)->active()->where('status', '!=', 'resolved')->where('target_chapter', '<=', $number)->count();

                    return '第'.$number.'章：'.$count.'条伏笔到期或逾期，未回收项将持续注入后续上下文。';
                }),
                RepeatableEntry::make('readiness')->label('回收准备检查')->state(fn (): array => array_map(fn (array $row): array => [...$row, 'must' => $row['must'] ? '是' : '否',
                    'last' => $row['last'] === null ? '尚无' : '第'.$row['last'].'章', 'warnings' => $row['warnings'] === [] ? '无' : implode('；', $row['warnings'])], app(ForeshadowLedger::class)->readiness($this->getRecord())))
                    ->placeholder('尚无伏笔')
                    ->table([TableColumn::make('伏笔'), TableColumn::make('状态'), TableColumn::make('回收窗口'), TableColumn::make('必回收'), TableColumn::make('强化次数'), TableColumn::make('最近证据'), TableColumn::make('距窗口'), TableColumn::make('提醒')])
                    ->schema([TextEntry::make('title'), TextEntry::make('status'), TextEntry::make('window'), TextEntry::make('must'), TextEntry::make('reinforced'), TextEntry::make('last'),
                        TextEntry::make('remaining')->suffix('章'), TextEntry::make('warnings')]),
            ]), EmbeddedTable::make()]);
    }

    /** 账本严格按小说隔离，证据弹窗提供正式章节及原文。 */
    public function table(Table $table): Table
    {
        return $table->query(Foreshadow::where('novel_id', $this->getRecord()->id))->defaultSort('id')->columns([
            TextColumn::make('title')->label('伏笔')->searchable(),
            TextColumn::make('source')->label('来源')->state(fn (Foreshadow $record): string => str_starts_with($record->description, OutlineForeshadows::MARK) ? '大纲自动登记' : '作者登记')->badge()
                ->color(fn (string $state): string => $state === '大纲自动登记' ? 'info' : 'gray'),
            TextColumn::make('status')->label('状态')->formatStateUsing(fn (string $state, Foreshadow $record): string => Foreshadow::statusLabel($record->displayStatus($this->getRecord()->chapters_done))),
            TextColumn::make('plant_chapter')->label('计划埋设章'),
            TextColumn::make('target_chapter')->label('回收窗口')->formatStateUsing(fn (Foreshadow $record): string => $record->hasWindow() ? '第'.$record->payoff_from.'～'.$record->payoff_to.'章' : '最迟第'.$record->target_chapter.'章'),
            TextColumn::make('must_payoff')->label('必回收')->formatStateUsing(fn (bool $state): string => $state ? '是' : '否'),
            TextColumn::make('revision')->label('证据条数'),
        ])->recordActions([
            Action::make('inspectEvidence')->label('查看证据')->modalSubmitAction(false)->modalCancelActionLabel('关闭')->schema(fn (Foreshadow $record): array => [
                TextEntry::make('description')->label('计划说明')->state($record->description),
                TextEntry::make('contract')->label('长程契约')->visible($record->hasWindow())->listWithLineBreaks()->state(array_values(array_filter([
                    $record->surface_clue ? '表面线索：'.$record->surface_clue : null, $record->hidden_meaning ? '隐藏含义：'.$record->hidden_meaning : null,
                    $record->payoff_effect ? '回收作用：'.$record->payoff_effect : null, $record->knowledge_constraint ? '知情约束：'.$record->knowledge_constraint : null,
                    $record->planned_before_generation ? '在第1章生成前登记' : '在生成开始后登记',
                ]))),
                ...$record->evidence->map(fn (ForeshadowEvidence $entry): Section => Section::make('第'.$entry->chapter_number.'章 · '.Foreshadow::statusLabel($entry->to_status))->schema([
                    TextEntry::make('quote'.$entry->id)->label('正式原文（第'.$entry->evidence['paragraph'].'段）')->state($entry->evidence['quote']),
                    TextEntry::make('reason'.$entry->id)->label($entry->source === 'commit_extraction' ? '自动流转说明（正式提交时）' : '登记理由')->state($entry->reason),
                    TextEntry::make('source'.$entry->id)->label('正式来源')->state('正文记录 #'.$entry->version_id.' / 提交 '.$entry->commit_id)->url(NovelResource::getUrl('state', ['record' => $record->novel_id, 'chapter' => $entry->chapter_number])),
                ]))->all(),
            ]),
            Action::make('withdraw')->label('撤回')->color('danger')->requiresConfirmation()->modalDescription('撤回后这条伏笔不再进入以后的生成；只能撤回尚未埋设、埋设章还没生成的计划。')
                ->visible(fn (Foreshadow $record): bool => $record->status === 'planned' && $record->revision === 0)
                ->action(function (Foreshadow $record): void {
                    $this->perform(function () use ($record): void {
                        abort_unless($record->novel_id === $this->getRecord()->id, 403);
                        app(ForeshadowLedger::class)->withdraw($record, auth()->user());
                    });
                }),
            Action::make('recordEvidence')->label('登记进展')->visible(fn (Foreshadow $record): bool => ! in_array($record->status, ['resolved', 'withdrawn'], true))->schema(fn (Foreshadow $record): array => [
                Hidden::make('revision')->default($record->revision), Hidden::make('key')->default(fn (): string => (string) Str::uuid7()),
                Select::make('status')->label('新状态')->options($record->status === 'planned' ? ['planted' => '已埋设'] : ($record->must_payoff ? ['reinforced' => '已强化'] : ['reinforced' => '已强化', 'resolved' => '已回收']))->required()
                    ->helperText($record->must_payoff ? '必回收伏笔只能由正式提交的正文自动回收。' : null),
                Select::make('version')->label('正式正文')->options(fn (): array => Chapter::where('novel_id', $this->getRecord()->id)->whereNotNull('formal_version_id')->orderBy('number')->get()->mapWithKeys(fn (Chapter $chapter): array => [$chapter->formal_version_id => '第'.$chapter->number.'章 · '.$chapter->title])->all())->required(),
                TextInput::make('paragraph')->label('段落编号')->integer()->minValue(1)->required(),
                Textarea::make('quote')->label('逐字原文证据')->required(), Textarea::make('reason')->label('登记理由')->required(),
            ])->action(function (Foreshadow $record, array $data): void {
                $this->perform(function () use ($record, $data): void {
                    abort_unless($record->novel_id === $this->getRecord()->id, 403);
                    app(ForeshadowLedger::class)->record($record, auth()->user(), (int) $data['revision'], $data['status'], (int) $data['version'], (int) $data['paragraph'], $data['quote'], $data['reason'], $data['key']);
                });
            }),
        ]);
    }

    /** 新计划和证据操作都使用可重放请求编号，不提供覆盖入口；尚未埋设的计划可以撤回。
     * @return list<Action>
     */
    protected function getHeaderActions(): array
    {
        return [Action::make('createPlan')->label('登记计划')->schema([
            Hidden::make('key')->default(fn (): string => (string) Str::uuid7()),
            TextInput::make('title')->label('伏笔名称')->maxLength(255)->required(), Textarea::make('description')->label('埋设内容与回收目标')->required(),
            TextInput::make('plant')->label('计划埋设章（最晚）')->integer()->minValue(1)->required(), TextInput::make('target')->label('最迟回收章')->integer()->minValue(1)->required(),
            Section::make('长程契约（推荐）')->description('填写回收窗口后，埋设、强化和回收都由正式提交时的正文自动流转；窗口末章必须等于最迟回收章。')->columns(2)->schema([
                Textarea::make('surface_clue')->label('表面线索')->rows(2), Textarea::make('hidden_meaning')->label('隐藏含义（回收前不得揭示）')->rows(2),
                Textarea::make('payoff_effect')->label('回收作用')->rows(2), Textarea::make('knowledge_constraint')->label('知情约束')->rows(2),
                TextInput::make('payoff_from')->label('回收窗口起始章')->integer()->minValue(1), TextInput::make('payoff_to')->label('回收窗口末章')->integer()->minValue(1),
                Checkbox::make('must_payoff')->label('必须在窗口内回收（窗口末章未回收时阻塞提交）'),
            ]),
        ])->action(function (array $data): void {
            $contract = filled($data['payoff_to'] ?? null) ? ['surface_clue' => $data['surface_clue'] ?? null, 'hidden_meaning' => $data['hidden_meaning'] ?? null, 'payoff_effect' => $data['payoff_effect'] ?? null,
                'knowledge_constraint' => $data['knowledge_constraint'] ?? null, 'payoff_from' => (int) $data['payoff_from'], 'payoff_to' => (int) $data['payoff_to'], 'must_payoff' => (bool) ($data['must_payoff'] ?? false)] : [];
            $this->perform(fn () => app(ForeshadowLedger::class)->plan($this->getRecord(), auth()->user(), $data['title'], $data['description'], (int) $data['plant'], (int) $data['target'], $data['key'], $contract));
        }), Action::make('back')->label('返回小说')->url(fn (): string => NovelResource::getUrl('view', ['record' => $this->getRecord()]))];
    }

    /** 最近一份大纲的线索走到哪些单元，以及最近一批带线索健康度的章纲提醒。更早批次不列出。
     * @return array{lines: list<string>, issues: list<string>}
     */
    private function threadBoard(): array
    {
        if ($this->threadBoardCache !== null) {
            return $this->threadBoardCache;
        }
        $plan = $this->getRecord()->outlinePlans()->latest('id')->first();
        if ($plan === null) {
            return $this->threadBoardCache = ['lines' => [], 'issues' => []];
        }
        $stage = $this->getRecord()->stages()->where('stage', 'outline')->where('status', 'completed')->where('input->outline_plan_id', $plan->id)->orderByDesc('id')->get()
            ->first(fn (NovelStage $stage): bool => is_array(data_get($stage->output, 'data.thread_issues')));
        $issues = array_values(array_filter($stage === null ? [] : $stage->output['data']['thread_issues'], 'is_string'));
        $defined = is_array($plan->roadmap['threads'] ?? null) ? $plan->roadmap['threads'] : [];
        $chapters = NovelOutlineChapter::where('outline_plan_id', $plan->id)->orderBy('chapter_number')->get();
        $structure = StoryStructureVersion::where('novel_id', $this->getRecord()->id)->where('status', 'frozen')->latest('id')->first()?->structure ?? [];
        $lines = [];
        foreach ($defined as $thread) {
            if (! is_array($thread) || ! is_string($thread['key'] ?? null) || ! is_string($thread['name'] ?? null)) {
                continue;
            }
            $numbers = [];
            foreach ($chapters as $chapter) {
                $focus = is_array($chapter->threads['focus'] ?? null) ? $chapter->threads['focus'] : [];
                $cutaways = is_array($chapter->threads['cutaways'] ?? null) ? array_column($chapter->threads['cutaways'], 'thread') : [];
                if (in_array($thread['key'], [...$focus, ...$cutaways], true)) {
                    $numbers[] = (int) $chapter->chapter_number;
                }
            }
            $places = [];
            foreach ($structure as $volume) {
                foreach ($volume['arcs'] ?? [] as $arc) {
                    $hit = array_filter($numbers, fn (int $number): bool => $number >= (int) $arc['start'] && $number <= (int) $arc['end']);
                    if ($hit !== []) {
                        $places[] = $volume['title'].' · '.$arc['title'].'（第'.$arc['start'].'–'.$arc['end'].'章）';
                    }
                }
            }
            if ($places === [] && $numbers !== []) {
                $places[] = '第'.min($numbers).'–'.max($numbers).'章';
            }
            $type = OutlineThreads::TYPES[$thread['type'] ?? ''] ?? (is_string($thread['type'] ?? null) ? $thread['type'] : '');
            $lines[] = $thread['key'].' · '.$type.'「'.$thread['name'].'」：'.($places === [] ? '尚未出现在章纲里' : implode('、', $places));
        }

        return $this->threadBoardCache = ['lines' => $lines, 'issues' => $issues];
    }

    /** 可预期业务错误展示中文通知；成功后完整刷新避免嵌套组件保留旧状态。 */
    private function perform(callable $operation): void
    {
        try {
            $operation();
            $this->redirect(NovelResource::getUrl('foreshadows', ['record' => $this->getRecord()]), navigate: false);
        } catch (InvalidArgumentException $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();
        }
    }
}
