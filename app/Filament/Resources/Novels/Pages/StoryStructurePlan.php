<?php

namespace App\Filament\Resources\Novels\Pages;

use App\Filament\Resources\Novels\NovelResource;
use App\Filament\Support\HelpHint;
use App\Models\StoryStructureVersion;
use App\Services\Pipeline\StoryStructure;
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
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View as ViewComponent;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/** 分卷与单元：展示当前冻结的分卷（新书由全书大纲自动生成），作者可另存新版本修改；草稿与冻结版本分开。 */
class StoryStructurePlan extends Page implements HasTable
{
    use InteractsWithRecord;
    use InteractsWithTable;

    /** 小说资源权限及面包屑。 */
    protected static string $resource = NovelResource::class;

    /** 单本小说子导航中的名称。 */
    protected static ?string $navigationLabel = '分卷与单元';

    /** 子导航排序。 */
    protected static ?int $navigationSort = 3;

    /** 子导航分组。 */
    protected static string|UnitEnum|null $navigationGroup = '规划';

    /** 页面名称。 */
    protected static ?string $title = '分卷与单元';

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
            Section::make('当前分卷')->compact()
                ->description('章节大纲和正文按最新冻结的版本生成；新书生成全书大纲时会自动建一版。点卷名展开目标、高潮和卷内的单元（旧书叫故事弧）。新书的章纲按单元生成，只领先已写正文一两个单元。')
                ->headerActions([HelpHint::action('编辑、调整顺序和改章范围都另存新版本，历史版本保留。冻结的版本必须覆盖全部目标章数，单元的范围须落在所属卷内。冻结后只影响之后新建的大纲批次和章节运行，已开始的运行和已提交章节不变。')])
                ->schema([ViewComponent::make('filament.resources.novels.partials.volume-plan')->viewData(fn (): array => $this->volumeViewData())]),
            Section::make('版本记录')->compact()->collapsible()->collapsed()
                ->description(fn (): string => '共 '.StoryStructureVersion::where('novel_id', $this->getRecord()->id)->count().' 个版本，含草稿和已冻结版本。')
                ->schema([EmbeddedTable::make()]),
        ]);
    }

    /** 分卷卡片数据：当前冻结结构、下一章所在卷的序号与线索名称。
     * @return array{volumes: list<array<string, mixed>>, current: int|null, threads: array<string, string>}
     */
    private function volumeViewData(): array
    {
        $volumes = StoryStructureVersion::where('novel_id', $this->getRecord()->id)->where('status', 'frozen')->latest('id')->first()?->structure ?? [];
        $next = $this->getRecord()->chapters_done + 1;
        $current = collect($volumes)->search(fn (array $volume): bool => $next >= $volume['start'] && $next <= $volume['end']);

        return ['volumes' => array_values($volumes), 'current' => $current === false ? null : $current, 'threads' => $this->threadOptions()];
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

    /** 表单支持增加、细化、拖动顺序；服务端最终校验章范围和并发版本。 */
    protected function getHeaderActions(): array
    {
        return [Action::make('edit')->label('编辑并保存新版本')->fillForm(function (): array {
            $latest = StoryStructureVersion::where('novel_id', $this->getRecord()->id)->latest('id')->first();

            return ['expected_id' => $latest?->id, 'volumes' => $latest?->structure ?? [], 'freeze' => false, 'acknowledged' => false];
        })->schema([
            Hidden::make('expected_id'),
            Repeater::make('volumes')->label('卷')->minItems(1)->maxItems(100)->schema([
                ...$this->editFields(), $this->threadsField(),
                Repeater::make('arcs')->label('单元')->minItems(1)->maxItems(100)->schema([...$this->editFields(), $this->threadsField()])->columns(2)->columnSpanFull(),
            ])->columns(2),
            Textarea::make('reason')->label('修订原因')->required()->maxLength(2000),
            Checkbox::make('freeze')->label('冻结：之后生成的章节大纲和正文按此版本')->default(false),
            Checkbox::make('acknowledged')->label('我确认此版本；冻结不改写旧运行或已正式提交章节。')->accepted(),
        ])->action(function (array $data): void {
            app(StoryStructure::class)->save($this->getRecord()->id, Filament::auth()->user(), array_values($data['volumes']), (bool) ($data['freeze'] ?? false), $data['reason'], isset($data['expected_id']) ? (int) $data['expected_id'] : null);
            Notification::make()->success()->title('分卷新版本已保存')->send();
        })];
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
