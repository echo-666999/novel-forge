<?php

namespace App\Filament\Resources\Novels\Pages;

use App\Filament\Resources\Novels\NovelResource;
use App\Jobs\GenerateVolumeReviewJob;
use App\Models\VolumePlanReview;
use App\Services\Pipeline\PlanReview;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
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

/** 卷复盘：一卷写完后对照粗卷纲给出后续各卷的调整建议，作者确认后另存版本。 */
class VolumeReviewPlan extends Page implements HasTable
{
    use InteractsWithRecord;
    use InteractsWithTable;

    protected static string $resource = NovelResource::class;

    protected static ?string $navigationLabel = '卷复盘';

    protected static string|UnitEnum|null $navigationGroup = '规划';

    protected static ?int $navigationSort = 16;

    protected static ?string $title = '卷复盘';

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        abort_unless(NovelResource::canView($this->getRecord()), 403);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('写完的卷')->compact()
                ->description(fn (): string => PlanReview::enabled($this->getRecord()->generation_config)
                    ? '一卷写完后，可以对照粗卷纲和已写正文生成后续各卷的调整建议。确认后另存一版分卷，只改还没写到的卷；驳回则规划不变。下一单元的章纲会带上前一单元的摘要和落点检查。'
                    : '本书没有开启卷复盘。新书在单元写完后，才会用摘要和落点检查调整下一单元章纲，并在卷写完后给出后续卷纲建议。')
                ->schema([EmbeddedTable::make()]),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table->query(VolumePlanReview::where('novel_id', $this->getRecord()->id))
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->orderByDesc('id'))
            ->columns([
                TextColumn::make('title')->label('卷')->weight('bold')
                    ->description(fn (VolumePlanReview $record): string => '第'.$record->volume_start.'–'.$record->volume_end.'章'),
                TextColumn::make('differences')->label('和粗卷纲的差别')->listWithLineBreaks()->bulleted()->wrap(),
                TextColumn::make('adjustments')->label('建议修改的后续卷')->wrap()
                    ->state(fn (VolumePlanReview $record): string => $record->adjustments === [] ? '没有要改的后续卷' : implode('；', array_map(fn (array $item): string => '第'.($item['start'] ?? '?').'章起：'.($item['goal'] ?? $item['ending_state'] ?? ''), $record->adjustments))),
                TextColumn::make('status')->label('状态')->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'proposed' => '待确认', 'accepted' => '已采纳', 'rejected' => '已驳回', default => $state,
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'accepted' => 'success', 'rejected' => 'gray', default => 'warning',
                    }),
            ])->recordActions([
                Action::make('accept')->label('确认')->color('success')
                    ->visible(fn (VolumePlanReview $record): bool => $record->status === 'proposed')
                    ->schema([Textarea::make('reason')->label('采纳原因')->default('采纳这一卷复盘对后续卷纲的调整')->required()->maxLength(2000)])
                    ->action(function (VolumePlanReview $record, array $data): void {
                        abort_unless($record->novel_id === $this->getRecord()->id, 403);
                        app(PlanReview::class)->confirm($record, Filament::auth()->user(), $data['reason']);
                        Notification::make()->success()->title('已采纳，后续卷纲另存新版本')->send();
                    }),
                Action::make('reject')->label('驳回')->color('gray')
                    ->visible(fn (VolumePlanReview $record): bool => $record->status === 'proposed')
                    ->schema([Textarea::make('reason')->label('驳回原因')->required()->maxLength(2000)])
                    ->action(function (VolumePlanReview $record, array $data): void {
                        abort_unless($record->novel_id === $this->getRecord()->id, 403);
                        app(PlanReview::class)->reject($record, Filament::auth()->user(), $data['reason']);
                        Notification::make()->success()->title('已驳回，分卷没有改动')->send();
                    }),
            ])->paginated(false)->emptyStateHeading('还没有卷复盘')->emptyStateDescription('写完一卷后可以生成。');
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [Action::make('generate')->label('生成卷复盘')->icon('heroicon-o-sparkles')
            ->visible(fn (): bool => app(PlanReview::class)->due($this->getRecord()) !== [])
            ->requiresConfirmation()
            ->modalDescription(fn (): string => '将复盘：'.implode('、', array_map(fn (array $volume): string => '「'.$volume['title'].'」（第'.$volume['start'].'–'.$volume['end'].'章）', app(PlanReview::class)->due($this->getRecord()))).'。每卷一次模型请求，只生成建议，不改分卷。')
            ->action(function (): void {
                $actorId = Filament::auth()->id();
                foreach (app(PlanReview::class)->due($this->getRecord()) as $volume) {
                    dispatch(new GenerateVolumeReviewJob($this->getRecord()->id, $actorId, $volume['start']));
                }
                Notification::make()->success()->title('已开始生成，稍后刷新查看')->send();
            })];
    }
}
