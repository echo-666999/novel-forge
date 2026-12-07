<?php

namespace App\Filament\Resources\Novels\Pages;

use App\Filament\Resources\Novels\NovelResource;
use App\Jobs\GenerateStorySummariesJob;
use App\Models\StorySummary;
use App\Services\Pipeline\StorySummaries;
use Filament\Actions\Action;
use Filament\Facades\Filament;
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
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/** 单元与卷摘要：查看每个已写完的单元和卷的摘要，可补齐缺的、重算依据已变的。 */
class StorySummaryPlan extends Page implements HasTable
{
    use InteractsWithRecord;
    use InteractsWithTable;

    /** 复用小说后台权限。 */
    protected static string $resource = NovelResource::class;

    /** 单本小说子导航中的名称。 */
    protected static ?string $navigationLabel = '单元与卷摘要';

    /** 子导航分组。 */
    protected static string|UnitEnum|null $navigationGroup = '正文';

    /** 子导航排序。 */
    protected static ?int $navigationSort = 12;

    /** 中文页面标题。 */
    protected static ?string $title = '单元与卷摘要';

    /** 解析当前小说并验证查看权限。 */
    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        abort_unless(NovelResource::canView($this->getRecord()), 403);
    }

    /** 说明与摘要列表。 */
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('写完的单元和卷')->compact()
                ->description(fn (): string => StorySummaries::frozen($this->getRecord()->generation_config)
                    ? '每写完一个单元、一卷，自动按已提交正文生成摘要。之后的章节回顾前情时，更早的卷看卷摘要、本卷更早的单元看单元摘要，最近两个单元仍逐章列事件。正文改过后，状态一栏会提示重算。'
                    : '本书没有开启摘要分层：可以手动生成摘要查看，但写正文时不会用到。')
                ->schema([EmbeddedTable::make()]),
        ]);
    }

    /** 每个范围只列当前（最新）摘要。 */
    public function table(Table $table): Table
    {
        $novelId = $this->getRecord()->id;

        return $table->query(StorySummary::where('novel_id', $novelId)
            ->whereIn('id', fn ($query) => $query->selectRaw('max(id)')->from('story_summaries')->where('novel_id', $novelId)->groupBy('scope', 'start_chapter', 'end_chapter')))
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->orderBy('start_chapter')->orderByRaw("case when scope = 'unit' then 0 else 1 end"))
            ->columns([
                TextColumn::make('title')->label('范围')->weight('bold')
                    ->description(fn (StorySummary $record): string => ($record->scope === 'unit' ? '单元' : '卷').' · 第'.$record->start_chapter.'–'.$record->end_chapter.'章'),
                TextColumn::make('summary')->label('摘要')->wrap(),
                TextColumn::make('ending_state')->label('结束时的处境')->wrap(),
                TextColumn::make('carry_over')->label('带到后文的事')->listWithLineBreaks()->bulleted(),
                TextColumn::make('stale')->label('状态')->badge()
                    ->state(fn (StorySummary $record): string => app(StorySummaries::class)->stale($record) ? '需要重算' : '最新')
                    ->color(fn (string $state): string => $state === '最新' ? 'success' : 'warning'),
            ])->recordActions([
                Action::make('regenerate')->label('重算')->requiresConfirmation()->modalDescription('按当前正式正文重新生成这份摘要（一次模型请求），旧摘要保留。之后新开始的章节用新摘要。')
                    ->action(function (StorySummary $record): void {
                        abort_unless($record->novel_id === $this->getRecord()->id, 403);
                        dispatch(new GenerateStorySummariesJob($record->novel_id, Filament::auth()->id(), ['scope' => $record->scope, 'start' => $record->start_chapter, 'end' => $record->end_chapter, 'title' => $record->title]));
                        Notification::make()->success()->title('已开始重算，稍后刷新查看')->send();
                    }),
            ])->paginated(false)->emptyStateHeading('还没有摘要')->emptyStateDescription('写完第一个单元后会自动生成。');
    }

    /** 补齐缺的摘要。
     * @return list<Action>
     */
    protected function getHeaderActions(): array
    {
        return [Action::make('fillMissing')->label('补齐缺少的摘要')->icon('heroicon-o-sparkles')
            ->visible(fn (): bool => app(StorySummaries::class)->due($this->getRecord(), $this->getRecord()->chapters_done + 1) !== [])
            ->requiresConfirmation()
            ->modalDescription(fn (): string => '将生成：'.implode('、', array_map(fn (array $range): string => ($range['scope'] === 'unit' ? '单元' : '卷').'「'.$range['title'].'」（第'.$range['start'].'–'.$range['end'].'章）',
                array_slice(app(StorySummaries::class)->due($this->getRecord(), $this->getRecord()->chapters_done + 1), 0, 3))).'。每份一次模型请求，一次最多三份。')
            ->action(function (): void {
                dispatch(new GenerateStorySummariesJob($this->getRecord()->id, Filament::auth()->id()));
                Notification::make()->success()->title('已开始生成，稍后刷新查看')->send();
            })];
    }
}
