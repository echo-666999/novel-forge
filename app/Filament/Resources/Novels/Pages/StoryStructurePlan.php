<?php

namespace App\Filament\Resources\Novels\Pages;

use App\Filament\Resources\Novels\NovelResource;
use App\Filament\Support\HelpHint;
use App\Models\Chapter;
use App\Models\NovelOutlineChapter;
use App\Models\StoryStructureVersion;
use App\Models\StorySummary;
use App\Services\Pipeline\StoryStructure;
use App\Services\Pipeline\VolumeMilestones;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View as ViewComponent;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/** 卷与单元：卷 → 单元。每个节点标状态、进度、落点、复盘摘要，并把节奏和分卷提醒挂在所属节点上。 */
class StoryStructurePlan extends Page implements HasTable
{
    use InteractsWithRecord;
    use InteractsWithTable;

    /** 小说资源权限及面包屑。 */
    protected static string $resource = NovelResource::class;

    /** 单本小说子导航中的名称。 */
    protected static ?string $navigationLabel = '卷与单元';

    /** 子导航排序。 */
    protected static ?int $navigationSort = 3;

    /** 子导航分组。 */
    protected static string|UnitEnum|null $navigationGroup = '规划';

    /** 页面名称。 */
    protected static ?string $title = '卷与单元';

    /**
     * 正在编辑的新版本。null 表示这一页只读。
     *
     * @var array<string, mixed>|null
     */
    public ?array $editor = null;

    /** 解析授权小说。 */
    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        abort_unless(NovelResource::canView($this->getRecord()), 403);
    }

    /** 顶部按卷分卡片展示当前生效的分卷（正在写的卷默认展开），历史版本收进默认收起的区块。 */
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedSchema::make('structureEditor')->visible(fn (): bool => is_array($this->editor)),
            Section::make('当前分卷')->compact()
                ->description('章节大纲和正文按最新冻结的版本生成。每个节点标已完成、在写、已细化或只有粗纲；节奏和分卷上的问题挂在对应的卷或单元下。旧书没有分卷时，列在下面。')
                ->headerActions([HelpHint::action('编辑、调整顺序和改章范围都另存新版本，历史版本保留。冻结的版本必须覆盖全部目标章数，单元的范围须落在所属卷内。冻结后只影响之后新建的大纲批次和章节运行，已开始的运行和已提交章节不变。')])
                ->schema([ViewComponent::make('filament.resources.novels.partials.volume-plan')->viewData(fn (): array => $this->volumeViewData())]),
            Section::make('版本记录')->compact()->collapsible()->collapsed()
                ->description(fn (): string => '共 '.StoryStructureVersion::where('novel_id', $this->getRecord()->id)->count().' 个版本，含草稿和已冻结版本。')
                ->schema([EmbeddedTable::make()]),
        ]);
    }

    /** 分卷卡片数据：状态、进度、落点、复盘摘要，以及归到本节点的提醒。
     * @return array{volumes: list<array<string, mixed>>, current: int|null, threads: array<string, string>, loose: array{rhythm: list<string>, volume: list<string>}}
     */
    private function volumeViewData(): array
    {
        $novel = $this->getRecord();
        $volumes = array_values(StoryStructureVersion::where('novel_id', $novel->id)->where('status', 'frozen')->latest('id')->first()?->structure ?? []);
        $done = (int) $novel->chapters_done;
        $next = $done + 1;
        $current = collect($volumes)->search(fn (array $volume): bool => $next >= $volume['start'] && $next <= $volume['end']);
        $planId = $novel->outlinePlans()->latest('id')->value('id');
        $outlined = $planId === null ? collect() : NovelOutlineChapter::where('outline_plan_id', $planId)->pluck('chapter_number');
        $ends = [];
        foreach ($volumes as $volume) {
            $ends[] = (int) $volume['end'];
            foreach ($volume['arcs'] ?? [] as $arc) {
                $ends[] = (int) $arc['end'];
            }
        }
        $reviews = $ends === [] ? collect() : Chapter::where('novel_id', $novel->id)->whereIn('number', array_values(array_unique($ends)))->get()->keyBy('number');
        $summaries = [];
        foreach (StorySummary::where('novel_id', $novel->id)->orderBy('id')->get() as $summary) {
            $summaries[$summary->scope.':'.$summary->start_chapter.':'.$summary->end_chapter] = $summary;
        }
        $detailed = $novel->stages()->where('stage', 'outline')->where('status', 'completed')->where('input->mode', 'volume_detail')->get()
            ->map(fn ($stage): int => (int) data_get($stage->input, 'range.start'))->all();
        $reminders = $this->reminders($planId);
        $rhythm = $this->place($reminders['rhythm'], $volumes);
        $volumeIssues = $this->place($reminders['volume'], $volumes);
        $decorate = function (array $node, bool $isVolume, int $index) use ($done, $outlined, $reviews, $summaries, $detailed, $rhythm, $volumeIssues): array {
            $start = (int) $node['start'];
            $end = (int) $node['end'];
            $written = $done < $start ? 0 : min($done, $end) - $start + 1;
            $size = $end - $start + 1;
            $scope = $isVolume ? 'volume' : 'unit';
            $summary = $summaries[$scope.':'.$start.':'.$end] ?? null;
            $review = $reviews->get($end)?->progression_result['milestone_review'] ?? null;
            $bucket = $isVolume ? 'volume' : 'arc';

            return [...$node,
                'status' => $this->nodeStatus($node, $done, $isVolume, $detailed),
                'progress' => '已写 '.$written.'/'.$size.' 章'.($outlined->isEmpty() ? '' : ' · 章纲 '.$outlined->filter(fn (mixed $number): bool => (int) $number >= $start && (int) $number <= $end)->count().'/'.$size),
                'landing' => $this->landing($review),
                'recap' => $summary === null ? null : '复盘：'.mb_substr(trim($summary->ending_state) !== '' ? $summary->ending_state : $summary->summary, 0, 80),
                'rhythm' => $rhythm[$bucket][$index] ?? [],
                'volume_issues' => $volumeIssues[$bucket][$index] ?? [],
            ];
        };
        foreach ($volumes as $index => $volume) {
            $arcs = [];
            foreach (array_values($volume['arcs'] ?? []) as $arcIndex => $arc) {
                $arcs[] = $decorate($arc, false, $index * 1000 + $arcIndex);
            }
            $volumes[$index] = [...$decorate($volume, true, $index), 'arcs' => $arcs];
        }

        return ['volumes' => $volumes, 'current' => $current === false ? null : $current, 'threads' => $this->threadOptions(),
            'loose' => ['rhythm' => $rhythm['loose'], 'volume' => $volumeIssues['loose']]];
    }

    /** 已完成、在写、已细化，或还只有一整卷占位、没有细卷纲。 */
    private function nodeStatus(array $node, int $done, bool $isVolume, array $detailedStarts): string
    {
        $start = (int) $node['start'];
        $end = (int) $node['end'];
        if ($end <= $done) {
            return '已完成';
        }
        if ($done + 1 >= $start && $done + 1 <= $end) {
            return '在写';
        }
        if (! $isVolume) {
            return '已细化';
        }
        $arcs = array_values($node['arcs'] ?? []);
        $coarse = ($arcs === [] || (count($arcs) === 1 && (int) $arcs[0]['start'] === $start && (int) $arcs[0]['end'] === $end))
            && ! in_array($start, $detailedStarts, true);

        return $coarse ? '只有粗纲' : '已细化';
    }

    /** @param  array<string, mixed>|null  $review */
    private function landing(?array $review): ?string
    {
        if (! is_array($review) || ! array_key_exists($review['achievement'] ?? '', VolumeMilestones::ACHIEVEMENT)) {
            return null;
        }
        $reason = trim((string) ($review['reason'] ?? ''));

        return '落点：'.VolumeMilestones::ACHIEVEMENT[$review['achievement']].($reason === '' ? '' : '，'.$reason);
    }

    /** 各成功批次的节奏提醒和分卷提醒。
     * @return array{rhythm: list<string>, volume: list<string>}
     */
    private function reminders(mixed $planId): array
    {
        if ($planId === null) {
            return ['rhythm' => [], 'volume' => []];
        }
        $stages = $this->getRecord()->stages()->where('stage', 'outline')->where('status', 'completed')->where('input->outline_plan_id', $planId)->orderBy('id')->get();
        $collect = fn (string $field): array => $stages->flatMap(fn ($stage): array => array_values(array_filter(data_get($stage->output, 'data.'.$field) ?? [], 'is_string')))->all();

        return ['rhythm' => $collect('rhythm_issues'), 'volume' => $collect('volume_issues')];
    }

    /** 提醒按章序归到能装下它的单元；装不下就归到卷；没有分卷或没有章序时留在页面上方。
     * @param  list<string>  $issues
     * @param  list<array<string, mixed>>  $volumes
     * @return array{arc: array<int, list<string>>, volume: array<int, list<string>>, loose: list<string>}
     */
    private function place(array $issues, array $volumes): array
    {
        $placed = ['arc' => [], 'volume' => [], 'loose' => []];
        foreach ($issues as $issue) {
            $range = $this->issueRange($issue);
            if ($range === null || $volumes === []) {
                $placed['loose'][] = $issue;

                continue;
            }
            [$start, $end] = $range;
            $fitted = false;
            foreach ($volumes as $volumeIndex => $volume) {
                foreach (array_values($volume['arcs'] ?? []) as $arcIndex => $arc) {
                    if ((int) $arc['start'] <= $start && (int) $arc['end'] >= $end) {
                        $placed['arc'][$volumeIndex * 1000 + $arcIndex][] = $issue;
                        $fitted = true;
                        break 2;
                    }
                }
            }
            if ($fitted) {
                continue;
            }
            foreach ($volumes as $volumeIndex => $volume) {
                if ((int) $volume['end'] >= $start && (int) $volume['start'] <= $end) {
                    $placed['volume'][$volumeIndex][] = $issue;
                    $fitted = true;
                }
            }
            if (! $fitted) {
                $placed['loose'][] = $issue;
            }
        }

        return $placed;
    }

    /** @return array{0: int, 1: int}|null */
    private function issueRange(string $issue): ?array
    {
        if (preg_match('/第(\d+)至(\d+)章/u', $issue, $match) === 1) {
            return [(int) $match[1], (int) $match[2]];
        }
        if (preg_match('/第(\d+)章/u', $issue, $match) === 1) {
            return [(int) $match[1], (int) $match[1]];
        }

        return null;
    }

    /** 版本和层级可展开核对，历史记录没有原地编辑或删除按钮。 */
    public function table(Table $table): Table
    {
        return $table->query(StoryStructureVersion::where('novel_id', $this->getRecord()->id))->defaultSort('id', 'desc')->columns([
            TextColumn::make('id')->label('版本编号')->prefix('#')->color('gray'), TextColumn::make('parent_id')->label('来源记录编号')->placeholder('首次')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('status')->label('状态')->formatStateUsing(fn (string $state): string => $state === 'frozen' ? '已冻结' : '草稿'),
            TextColumn::make('reason')->label('原因')->wrap(), TextColumn::make('created_at')->label('保存时间')->since()->dateTimeTooltip('Y-m-d H:i:s')->color('gray'),
        ])->filters([SelectFilter::make('status')->label('状态')->options(['draft' => '草稿', 'frozen' => '已冻结'])])->recordActions([
            Action::make('inspect')->label('查看分卷')->modalSubmitAction(false)->schema(fn (StoryStructureVersion $record): array => [
                RepeatableEntry::make('volumes')->label('卷')->state($record->structure)->schema([
                    ...$this->displayFields(),
                    RepeatableEntry::make('arcs')->label('单元')->schema([...$this->displayFields(), TextEntry::make('threads_in_play')->label('在走的线索')->placeholder('未标注')
                        ->formatStateUsing(fn (string $state): string => ($this->threadOptions()[$state] ?? $state))->badge()])->columnSpanFull(),
                ]),
            ]),
        ])->emptyStateHeading('尚无分卷版本')->emptyStateDescription('草稿只保存不生效；勾选冻结且通过范围校验的版本才用于之后的生成。');
    }

    /** 在页面上展开编辑。弹窗装不下整本书的卷和单元，点开后窗口在表单画出来之前就关了。 */
    protected function getHeaderActions(): array
    {
        return [Action::make('edit')->label(fn (): string => is_array($this->editor) ? '取消编辑' : '编辑并保存新版本')
            ->color(fn (): string => is_array($this->editor) ? 'gray' : 'primary')
            ->action(function (): void {
                if (is_array($this->editor)) {
                    $this->editor = null;

                    return;
                }
                $latest = StoryStructureVersion::where('novel_id', $this->getRecord()->id)->latest('id')->first();
                $this->getSchema('structureEditor')->fill([
                    'expected_id' => $latest?->id,
                    'volumes' => $latest?->structure ?? [],
                    'reason' => null,
                    'freeze' => true,
                    'acknowledged' => false,
                ]);
            })];
    }

    /** 编辑区：直接改卷和单元，保存时另存一个版本。 */
    public function structureEditor(Schema $schema): Schema
    {
        return $schema->statePath('editor')->components([
            Section::make('编辑新版本')->description('改下面的卷和单元，保存后另存一个版本，旧版本还在。勾选冻结后，这一页和之后新建的大纲、正文才改用新版本；不勾选只存草稿。')
                ->headerActions([
                    Action::make('saveVersion')->label('保存新版本')->action(fn () => $this->saveEditor()),
                    Action::make('cancelEdit')->label('取消')->color('gray')->action(fn () => $this->editor = null),
                ])
                ->schema($this->editorFields()),
        ]);
    }

    /** 校验后另存版本。范围不合法或和已写章节冲突时留在编辑区，不写新版本。 */
    public function saveEditor(): void
    {
        $editor = $this->getSchema('structureEditor')->getState();
        $expected = $editor['expected_id'] ?? null;
        try {
            $version = app(StoryStructure::class)->save(
                $this->getRecord()->id,
                Filament::auth()->user(),
                array_values($editor['volumes'] ?? []),
                (bool) ($editor['freeze'] ?? false),
                (string) ($editor['reason'] ?? ''),
                ($expected === null || $expected === '') ? null : (int) $expected,
            );
        } catch (ValidationException $exception) {
            Notification::make()->danger()->title('没有保存新版本')->body(collect($exception->errors())->flatten()->implode(' '))->send();

            return;
        }
        $this->editor = null;
        Notification::make()->success()->title('分卷新版本已保存')->body($version->status === 'frozen'
            ? '版本 #'.$version->id.' 已冻结。这一页和之后新建的大纲、正文都按它。'
            : '版本 #'.$version->id.' 先存成草稿。这一页仍显示原来的冻结版本，生成也不会改用它。')->send();
    }

    /** 卷、单元、原因和是否冻结。
     * @return list<Hidden|Repeater|Textarea|Checkbox>
     */
    private function editorFields(): array
    {
        return [
            Hidden::make('expected_id'),
            Textarea::make('reason')->label('修订原因')->required()->maxLength(2000)->helperText('写清这次改了什么。保存后旧版本还在，可以对照。'),
            Checkbox::make('freeze')->label('冻结：这一页和之后生成的章节大纲、正文按此版本')->default(true)
                ->helperText('不勾选只存草稿。草稿出现在下面的版本记录里，这一页和之后的生成仍用现在的冻结版本。'),
            Checkbox::make('acknowledged')->label('我确认此版本；冻结不改写旧运行或已正式提交章节。')->accepted(),
            Repeater::make('volumes')->label('卷')->minItems(1)->maxItems(100)->defaultItems(0)->addActionLabel('加一卷')
                ->itemLabel(fn (array $state): ?string => $this->nodeLabel($state))->collapsible()->schema([
                    ...$this->editFields(), $this->threadsField(),
                    Repeater::make('arcs')->label('单元')->minItems(1)->maxItems(100)->defaultItems(0)->addActionLabel('加一个单元')
                        ->itemLabel(fn (array $state): ?string => $this->nodeLabel($state))->collapsible()->schema([...$this->editFields(), $this->threadsField()])->columns(2)->columnSpanFull(),
                ])->columns(2)->columnSpanFull(),
        ];
    }

    /** 折叠后的卷或单元标题。 */
    private function nodeLabel(array $state): ?string
    {
        $title = trim((string) ($state['title'] ?? ''));
        if ($title === '') {
            return null;
        }

        return $title.' · 第'.($state['start'] ?? '?').'–'.($state['end'] ?? '?').'章';
    }

    /** 卷弧共用范围、目标、转折、高潮和结束状态字段。 */
    private function editFields(): array
    {
        return [TextInput::make('title')->label('标题')->required()->maxLength(2000),
            TextInput::make('start')->label('起始章')->integer()->minValue(1)->required(), TextInput::make('end')->label('结束章')->integer()->minValue(1)->required(),
            Textarea::make('goal')->label('目标')->required()->maxLength(2000), Textarea::make('turning_point')->label('转折')->required()->maxLength(2000),
            Textarea::make('climax')->label('高潮')->required()->maxLength(2000), Textarea::make('ending_state')->label('结束状态')->required()->maxLength(2000)];
    }

    /** 弧上在走的线索：选项取本书大纲首批定义的线索；大纲没有多线时不显示。 */
    private function threadsField(): Select
    {
        return Select::make('threads_in_play')->label('本单元在走的线索（可选）')->multiple()->native(false)->options(fn (): array => $this->threadOptions())
            ->visible(fn (): bool => $this->threadOptions() !== [])->helperText('大纲和正文会以这些线索为主；不选则不限制。')->columnSpanFull();
    }

    /** 本书最新大纲定义的线索：编号 => 编号 + 名称。
     * @return array<string, string>
     */
    private function threadOptions(): array
    {
        $threads = $this->getRecord()->outlinePlans()->latest('id')->first()?->roadmap['threads'] ?? [];

        return collect($threads)->mapWithKeys(fn (array $thread): array => [$thread['key'] => $thread['key'].' '.$thread['name']])->all();
    }

    /** 同一字段结构用于只读层级展示。 */
    private function displayFields(): array
    {
        return array_map(fn (string $key, string $label): TextEntry => TextEntry::make($key)->label($label),
            ['title', 'start', 'end', 'goal', 'turning_point', 'climax', 'ending_state'], ['标题', '起始章', '结束章', '目标', '转折', '高潮', '结束状态']);
    }
}
