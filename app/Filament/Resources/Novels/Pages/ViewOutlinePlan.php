<?php

namespace App\Filament\Resources\Novels\Pages;

use App\Filament\Resources\Novels\NovelResource;
use App\Models\NovelOutlineChapter;
use App\Models\NovelOutlinePlan;
use App\Models\OutlineChapterRevision;
use App\Models\StoryStructureVersion;
use App\Services\Pipeline\FieldDiff;
use App\Services\Pipeline\NovelProgressQuery;
use App\Services\Pipeline\OutlineRevisions;
use App\Services\Pipeline\OutlineRhythm;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View as ViewComponent;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Url;
use UnitEnum;

/** 章纲：默认只展开当前单元和下一单元。已完成的单元收成一行，其余单元不列出章名；可按卷、单元筛选。 */
class ViewOutlinePlan extends Page implements HasTable
{
    use InteractsWithRecord;
    use InteractsWithTable;

    protected static string $resource = NovelResource::class;

    /** 单本小说子导航中的名称。 */
    protected static ?string $navigationLabel = '章纲';

    /** 子导航排序。 */
    protected static ?int $navigationSort = 4;

    /** 子导航分组。 */
    protected static string|UnitEnum|null $navigationGroup = '规划';

    protected static ?string $title = '章纲';

    /** 每次组件请求仅查询一次计划，轮询下一请求会重新读取。 */
    private bool $planResolved = false;

    private ?NovelOutlinePlan $resolvedPlan = null;

    /** 从资源作用域解析小说，所有后续查询均限制在该小说下。 */
    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        abort_unless(NovelResource::canView($this->getRecord()), 403);
    }

    /** 重读计划，避免轮询或操作后复用过期游标。 */
    public function plan(): ?NovelOutlinePlan
    {
        if (! $this->planResolved) {
            $this->resolvedPlan = $this->getRecord()->outlinePlans()->latest('id')->first();
            $this->planResolved = true;
        }

        return $this->resolvedPlan;
    }

    /** 显示方式：tree 按卷 → 单元 → 章分层（默认），list 为原来的表格。 */
    #[Url(as: 'view')]
    public string $display = 'tree';

    /** 空字符串表示不筛选：只展开当前单元和下一单元。 */
    #[Url(as: 'volume')]
    public string $volumeFilter = '';

    /** 指定单元后展开这一单元的章名，含已经写完的单元。 */
    #[Url(as: 'unit')]
    public string $unitFilter = '';

    /** 换卷时清掉单元，避免筛到另一卷的单元。 */
    public function updatedVolumeFilter(): void
    {
        $this->unitFilter = '';
    }

    /** 默认只展开当前单元和下一单元；全书走向在“全书”页，分卷在“卷与单元”页。 */
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('章纲')->compact()->visible(fn (): bool => $this->display === 'tree')
                ->extraAttributes(fn (): array => app(NovelProgressQuery::class)->for($this->getRecord())['running'] ? ['wire:poll.5s' => ''] : [])
                ->description(fn (): string => $this->progressLine())
                ->headerActions([Action::make('asList')->label('切换为列表')->link()->icon('heroicon-o-table-cells')->action(fn () => $this->display = 'list')])
                ->schema([ViewComponent::make('filament.resources.novels.partials.outline-tree')->viewData(fn (): array => [
                    'tree' => $this->tree(), 'volumeFilter' => $this->volumeFilter, 'unitFilter' => $this->unitFilter, ...$this->filters(),
                ])]),
            EmbeddedTable::make()->visible(fn (): bool => $this->display !== 'tree'),
        ]);
    }

    /** 章纲进度一行。 */
    private function progressLine(): string
    {
        $plan = $this->plan();
        $line = $plan === null ? '尚未生成大纲；大纲进度见“全书”。' : '已生成 '.($plan->next_chapter - 1).' / '.$plan->target_chapters.' 章 · '.$plan->statusLabel().' · 已写到第'.$this->getRecord()->chapters_done.'章。默认展开当前单元和下一单元；已完成的单元只留一行，可用上方筛选看某一卷或某一单元。';
        $progress = app(NovelProgressQuery::class)->for($this->getRecord());
        if ($progress['running'] || $plan?->status === 'error') {
            return $progress['headline'].' '.$progress['detail'].' '.$line;
        }

        return $line;
    }

    /** 卷、单元筛选项。没有冻结分卷的旧书不提供筛选，整表仍按原分组显示。
     * @return array{volumeOptions: array<string, string>, unitOptions: array<string, string>}
     */
    private function filters(): array
    {
        $volumes = StoryStructureVersion::where('novel_id', $this->getRecord()->id)->where('status', 'frozen')->latest('id')->first()?->structure ?? [];
        $volumeOptions = [];
        $unitOptions = [];
        foreach ($volumes as $volume) {
            $volumeOptions[(string) $volume['start']] = $volume['title'].'（第'.$volume['start'].'–'.$volume['end'].'章）';
            if ($this->volumeFilter !== '' && (string) $volume['start'] !== $this->volumeFilter) {
                continue;
            }
            foreach ($volume['arcs'] ?? [] as $arc) {
                $unitOptions[(string) $arc['start']] = $arc['title'].'（第'.$arc['start'].'–'.$arc['end'].'章）';
            }
        }

        return ['volumeOptions' => $volumeOptions, 'unitOptions' => $unitOptions];
    }

    /** 树形数据：有分卷时按卷和单元分组。只有当前单元、下一单元或筛中的单元带章名。
     * @return list<array<string, mixed>>
     */
    private function tree(): array
    {
        $plan = $this->plan();
        $chapters = $plan === null ? collect() : NovelOutlineChapter::where('outline_plan_id', $plan->id)->orderBy('chapter_number')->get();
        $revised = OutlineChapterRevision::whereIn('outline_chapter_id', $chapters->pluck('id'))->pluck('outline_chapter_id')->flip();
        $done = (int) $this->getRecord()->chapters_done;
        $nodes = $chapters->mapWithKeys(fn (NovelOutlineChapter $chapter): array => [$chapter->chapter_number => $this->chapterNode($chapter, $done, $revised->has($chapter->id))]);
        $stored = StoryStructureVersion::where('novel_id', $this->getRecord()->id)->where('status', 'frozen')->latest('id')->first()?->structure;
        $volumes = $stored ?? [['title' => '全部章节', 'start' => 1, 'end' => max($this->getRecord()->target_chapters, (int) $chapters->max('chapter_number')), 'goal' => '', 'arcs' => []]];
        $cursor = $done + 1;
        $focus = $this->focusStarts($volumes, $cursor);
        $group = function (int $start, int $end) use ($nodes): array {
            $items = $nodes->filter(fn (array $node, int $number): bool => $number >= $start && $number <= $end)->values()->all();

            return ['chapters' => $items, 'outlined' => count($items), 'size' => $end - $start + 1, 'written' => count(array_filter($items, fn (array $node): bool => $node['written']))];
        };
        $show = function (array $arc, array $volume) use ($focus, $stored): bool {
            if ($stored === null) {
                return true;
            }
            if ($this->unitFilter !== '') {
                return (string) $arc['start'] === $this->unitFilter;
            }

            return in_array((int) $arc['start'], $focus, true);
        };
        $tree = [];
        foreach ($volumes as $volume) {
            if ($stored !== null && $this->volumeFilter !== '' && (string) $volume['start'] !== $this->volumeFilter) {
                continue;
            }
            $arcs = [];
            foreach ($volume['arcs'] ?? [] as $arc) {
                $packed = $group((int) $arc['start'], (int) $arc['end']);
                $visible = $show($arc, $volume);
                $arcs[] = ['title' => $arc['title'], 'start' => $arc['start'], 'end' => $arc['end'], 'goal' => $arc['goal'],
                    'open' => $visible, 'show_chapters' => $visible, 'chapters' => $visible ? $packed['chapters'] : [],
                    'outlined' => $packed['outlined'], 'size' => $packed['size'], 'written' => $packed['written'],
                    'summary' => ! $visible && (int) $arc['end'] <= $done ? '已写完 '.$packed['written'].' 章。'.$arc['goal'] : null];
            }
            $packed = $group((int) $volume['start'], (int) $volume['end']);
            $open = $arcs === [] ? $stored === null : collect($arcs)->contains(fn (array $arc): bool => $arc['show_chapters']);
            $tree[] = ['title' => $volume['title'], 'start' => $volume['start'], 'end' => $volume['end'], 'goal' => $volume['goal'] ?? '',
                'open' => $open, 'writing' => $cursor >= (int) $volume['start'] && $cursor <= (int) $volume['end'],
                'show_chapters' => $arcs === [] && $open, 'chapters' => $arcs === [] && $open ? $packed['chapters'] : [],
                'outlined' => $packed['outlined'], 'size' => $packed['size'], 'written' => $packed['written'], 'summary' => null, 'arcs' => $arcs];
        }

        return $tree;
    }

    /** 下一章所在单元和紧跟着的那个单元。还没开写时是前两个单元。
     * @param  list<array<string, mixed>>  $volumes
     * @return list<int>
     */
    private function focusStarts(array $volumes, int $cursor): array
    {
        $units = [];
        foreach ($volumes as $volume) {
            foreach ($volume['arcs'] ?? [] as $arc) {
                $units[] = ['start' => (int) $arc['start'], 'end' => (int) $arc['end']];
            }
        }
        if ($units === []) {
            return [];
        }
        $index = 0;
        foreach ($units as $position => $unit) {
            if ($cursor >= $unit['start'] && $cursor <= $unit['end']) {
                $index = $position;
                break;
            }
            if ($cursor > $unit['end']) {
                $index = $position;
            }
        }
        $starts = [$units[$index]['start']];
        if (isset($units[$index + 1])) {
            $starts[] = $units[$index + 1]['start'];
        }

        return $starts;
    }

    /** 单章节点：章名、目标、兑现点、钩子、线索与视角、短切和状态。
     * @return array<string, mixed>
     */
    private function chapterNode(NovelOutlineChapter $chapter, int $done, bool $revised): array
    {
        $payoff = $chapter->rhythm['payoff'] ?? null;
        $hasPayoff = $payoff !== null && $payoff['type'] !== OutlineRhythm::NONE;

        return [
            'id' => $chapter->id, 'number' => $chapter->chapter_number, 'title' => $chapter->title, 'objective' => $chapter->objective,
            'payoff_size' => $hasPayoff ? $payoff['size'] : null,
            'payoff_label' => $hasPayoff ? OutlineRhythm::SIZES[$payoff['size']].'·'.$payoff['type'] : null,
            'payoff_text' => $hasPayoff ? $payoff['description'] : null,
            'hook' => isset($chapter->rhythm['hook_type']) ? OutlineRhythm::HOOK_TYPES[$chapter->rhythm['hook_type']] ?? null : null,
            'threads' => $chapter->threads['focus'] ?? [], 'pov' => $chapter->threads['pov'] ?? null,
            'cutaways' => array_map(fn (array $cut): string => $cut['thread'].' '.$cut['content'], $chapter->threads['cutaways'] ?? []),
            'points' => count($chapter->progression_points), 'written' => $chapter->chapter_number <= $done, 'next' => $chapter->chapter_number === $done + 1,
            'revised' => $revised, 'revisable' => $chapter->chapter_number > $done,
        ];
    }

    /** 章纲按章序分页；完整推进点通过只读弹窗查看。 */
    public function table(Table $table): Table
    {
        return $table->query(NovelOutlineChapter::query()->where('outline_plan_id', $this->plan()?->id ?? 0))->defaultSort('chapter_number')->paginated([10, 25, 50])->poll('5s')
            ->heading('章纲')->headerActions([Action::make('asTree')->label('切换为树形')->link()->icon('heroicon-o-bars-3-bottom-left')->action(fn () => $this->display = 'tree')])->description(fn (): ?string => $this->plan() === null ? null : '已生成 '.($this->plan()->next_chapter - 1).' / '.$this->plan()->target_chapters.' 章 · '.$this->plan()->statusLabel().'。全书走向见“全书”，分卷见“卷与单元”。')
            ->emptyStateHeading('尚无章纲')->emptyStateDescription('每批通过结构校验后显示；大纲进度见“全书”。')
            ->columns([
                TextColumn::make('chapter_number')->label('章序'), TextColumn::make('title')->label('章名')->wrap(),
                TextColumn::make('objective')->label('本章目标')->limit(70)->wrap(),
                TextColumn::make('payoff')->label('兑现点')->placeholder('—')->wrap()->limit(60)
                    ->state(fn (NovelOutlineChapter $record): ?string => $record->rhythm === null ? null : ($record->rhythm['payoff']['type'] === OutlineRhythm::NONE ? '无'
                        : OutlineRhythm::SIZES[$record->rhythm['payoff']['size']].'·'.$record->rhythm['payoff']['type'].'：'.$record->rhythm['payoff']['description']))
                    ->description(fn (NovelOutlineChapter $record): ?string => $record->rhythm === null ? null : '钩子：'.OutlineRhythm::HOOK_TYPES[$record->rhythm['hook_type']]
                        .(($record->rhythm['device'] ?? '') === '' ? '' : ' · 手段：'.$record->rhythm['device'])),
                TextColumn::make('chapter_threads')->label('线索 · 视角')->placeholder('—')->wrap()
                    ->state(fn (NovelOutlineChapter $record): ?string => $record->threads === null ? null : implode(' + ', $record->threads['focus']).' · '.$record->threads['pov'])
                    ->description(fn (NovelOutlineChapter $record): ?string => ($record->threads['cutaways'] ?? []) === [] ? null : '短切：'.implode('；', array_map(fn (array $cut): string => $cut['thread'].' '.$cut['content'], $record->threads['cutaways']))),
                TextColumn::make('points_count')->label('推进点数')->state(fn (NovelOutlineChapter $record): int => count($record->progression_points)),
                TextColumn::make('revision')->label('章纲修订')->state(fn (NovelOutlineChapter $record): string => ($latest = app(OutlineRevisions::class)->latest($record->id)) === null ? '原章纲' : '修订 #'.$latest->id)->badge()
                    ->color(fn (string $state): string => $state === '原章纲' ? 'gray' : 'warning'),
            ])->recordActions([
                Action::make('readChapter')->label('查看推进点')->modalHeading(fn (NovelOutlineChapter $record): string => '第'.$record->chapter_number.'章 · '.$record->title)
                    ->modalWidth('3xl')->modalAutofocus(false)->modalSubmitAction(false)->modalCancelActionLabel('关闭')
                    ->modalContent(fn (NovelOutlineChapter $record): View => view('filament.resources.novels.pages.outline-chapter-points', $this->pointsViewData($record))),
                Action::make('reviseOutline')->label('修订章纲')->icon('heroicon-o-pencil-square')
                    ->visible(fn (NovelOutlineChapter $record): bool => $record->chapter_number > $this->getRecord()->chapters_done)
                    ->modalHeading(fn (NovelOutlineChapter $record): string => '修订第'.$record->chapter_number.'章章纲 · '.$record->title)
                    ->modalDescription('只对还没正式提交的章节生效：保存为新修订版本，原章纲和已开始运行的快照不变。之后新建或整章重写的运行按最新修订冻结。适用于章纲与前文正式正文矛盾、评审和核对互相否决的情况。')
                    ->fillForm(fn (NovelOutlineChapter $record): array => ['expected_id' => app(OutlineRevisions::class)->latest($record->id)?->id, ...$this->effective($record)])
                    ->schema(fn (NovelOutlineChapter $record): array => [
                        Hidden::make('expected_id'),
                        Textarea::make('summary')->label('摘要')->required()->rows(2)->maxLength(5000),
                        Textarea::make('objective')->label('目标')->required()->rows(2)->maxLength(5000),
                        Textarea::make('conflict')->label('冲突')->required()->rows(2)->maxLength(5000),
                        Textarea::make('hook')->label('章末钩子')->required()->rows(2)->maxLength(5000),
                        Repeater::make('progression_points')->label('推进点（编号和数量不变）')->addable(false)->deletable(false)->reorderable(false)->columns(2)
                            ->itemLabel(fn (array $state): ?string => $state['id'] ?? null)
                            ->schema([
                                Hidden::make('id'),
                                Select::make('change_type')->label('变化类型')->required()->native(false)
                                    ->options(['information' => '信息', 'decision' => '决定', 'relationship' => '关系', 'resource' => '资源', 'position' => '位置', 'risk' => '风险']),
                                TextInput::make('subject')->label('主体')->required()->maxLength(2000),
                                Textarea::make('before')->label('变化前状态')->required()->rows(2)->maxLength(2000),
                                Textarea::make('action')->label('具体行动')->required()->rows(2)->maxLength(2000),
                                Textarea::make('after')->label('变化后状态')->required()->rows(2)->maxLength(2000),
                                Textarea::make('verification')->label('正文完成条件')->required()->rows(2)->maxLength(2000),
                            ]),
                        Textarea::make('reason')->label('修订原因')->required()->rows(2)->maxLength(2000),
                    ])
                    ->action(function (NovelOutlineChapter $record, array $data): void {
                        app(OutlineRevisions::class)->revise($this->getRecord()->id, $record->id, Filament::auth()->user(), $data, $data['reason'],
                            filled($data['expected_id'] ?? null) ? (int) $data['expected_id'] : null);
                        Notification::make()->success()->title('章纲修订已保存')->body('该章下一次新建或整章重写的运行会按修订冻结。')->send();
                    }),
            ])->toolbarActions([]);
    }

    /** 当前生效的章纲内容：有修订时取最新修订，否则取原章纲。
     * @return array<string, mixed>
     */
    private function effective(NovelOutlineChapter $record): array
    {
        $latest = app(OutlineRevisions::class)->latest($record->id);
        $content = $latest === null ? app(OutlineRevisions::class)->original($record) : app(OutlineRevisions::class)->content($latest);

        return [...$content, 'progression_points' => array_values($content['progression_points'])];
    }

    /** “查看推进点”弹窗数据：当前生效章纲（有修订取最新修订）与推进点的中文展示。
     * @return array{revision: ?array{id: int, reason: string}, summary: ?string, objective: ?string, conflict: ?string, hook: ?string, points: list<array<string, ?string>>}
     */
    private function pointsViewData(NovelOutlineChapter $record): array
    {
        $latest = app(OutlineRevisions::class)->latest($record->id);
        $content = $this->effective($record);
        $points = array_map(fn (mixed $point): array => [
            'id' => FieldDiff::text(data_get($point, 'id')), 'type' => self::CHANGE_TYPES[data_get($point, 'change_type')] ?? FieldDiff::text(data_get($point, 'change_type')),
            'subject' => FieldDiff::text(data_get($point, 'subject')), 'before' => FieldDiff::text(data_get($point, 'before')), 'action' => FieldDiff::text(data_get($point, 'action')),
            'after' => FieldDiff::text(data_get($point, 'after')), 'verification' => FieldDiff::text(data_get($point, 'verification')),
        ], $content['progression_points']);

        return ['revision' => $latest === null ? null : ['id' => $latest->id, 'reason' => (string) $latest->reason],
            'summary' => FieldDiff::text($content['summary'] ?? null), 'objective' => FieldDiff::text($content['objective'] ?? null),
            'conflict' => FieldDiff::text($content['conflict'] ?? null), 'hook' => FieldDiff::text($content['hook'] ?? null), 'points' => $points];
    }

    /** 推进点变化类型的中文名，与修订表单一致。 */
    private const CHANGE_TYPES = ['information' => '信息', 'decision' => '决定', 'relationship' => '关系', 'resource' => '资源', 'position' => '位置', 'risk' => '风险', 'payoff' => '兑现', 'emotion' => '情绪立场'];
}
