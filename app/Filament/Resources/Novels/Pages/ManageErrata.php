<?php

namespace App\Filament\Resources\Novels\Pages;

use App\Filament\Resources\Novels\NovelResource;
use App\Models\Erratum;
use App\Services\Pipeline\ErrataLedger;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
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
use Illuminate\Validation\ValidationException;
use UnitEnum;

/** 勘误表：作者登记"第N章写了X，以后按Y算"，不改旧章，往后的新运行按勘误写。 */
class ManageErrata extends Page implements HasTable
{
    use InteractsWithRecord;
    use InteractsWithTable;

    /** 复用小说后台权限。 */
    protected static string $resource = NovelResource::class;

    /** 单本小说子导航中的名称。 */
    protected static ?string $navigationLabel = '勘误表';

    /** 子导航分组。 */
    protected static string|UnitEnum|null $navigationGroup = '正文';

    /** 子导航排序。 */
    protected static ?int $navigationSort = 12;

    /** 中文页面标题。 */
    protected static ?string $title = '勘误表';

    /** 解析当前小说并验证查看权限。 */
    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        abort_unless(NovelResource::canView($this->getRecord()), 403);
    }

    /** 说明与勘误列表。 */
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('错了不回头重算，往后修正')->compact()
                ->description('发现前文写错或前后矛盾时，在这里登记“第N章写了什么，以后按什么算”。旧章正文不改；从下一章新开始的生成起，细纲、正文、修订和检查都按勘误为准。撤回后不再带入以后的生成。')
                ->schema([EmbeddedTable::make()]),
        ]);
    }

    /** 勘误按登记先后排列，可撤回。 */
    public function table(Table $table): Table
    {
        return $table->query(Erratum::where('novel_id', $this->getRecord()->id))->defaultSort('id')->columns([
            TextColumn::make('source_chapter')->label('写错的章')->formatStateUsing(fn (int $state): string => '第'.$state.'章'),
            TextColumn::make('written')->label('旧章写了')->wrap(),
            TextColumn::make('correction')->label('以后按')->wrap()->weight('bold'),
            TextColumn::make('effective_from')->label('生效')->formatStateUsing(fn (int $state): string => '第'.$state.'章起'),
            TextColumn::make('status')->label('状态')->badge()->formatStateUsing(fn (string $state): string => $state === 'active' ? '生效中' : '已撤回')
                ->color(fn (string $state): string => $state === 'active' ? 'success' : 'gray'),
        ])->recordActions([
            Action::make('withdraw')->label('撤回')->color('danger')->requiresConfirmation()->modalDescription('撤回后以后新开始的生成不再带这条勘误，已经生成的章节不变。')
                ->visible(fn (Erratum $record): bool => $record->status === 'active')
                ->action(function (Erratum $record): void {
                    abort_unless($record->novel_id === $this->getRecord()->id, 403);
                    app(ErrataLedger::class)->withdraw($record);
                    Notification::make()->success()->title('勘误已撤回')->send();
                }),
        ])->emptyStateHeading('尚无勘误')->emptyStateDescription('发现前文写错时，点“登记勘误”。');
    }

    /** 登记勘误与返回。
     * @return list<Action>
     */
    protected function getHeaderActions(): array
    {
        return [Action::make('record')->label('登记勘误')->schema([
            Select::make('source_chapter')->label('写错的章')->required()->native(false)
                ->options(fn (): array => $this->getRecord()->chapters()->orderBy('number')->get()->mapWithKeys(fn ($chapter): array => [$chapter->number => '第'.$chapter->number.'章 · '.$chapter->title])->all()),
            Textarea::make('written')->label('旧章写了什么')->required()->rows(2)->maxLength(2000)->placeholder('例如：县衙账上只剩三十七贯'),
            Textarea::make('correction')->label('以后按什么算')->required()->rows(2)->maxLength(2000)->placeholder('例如：实际只有二十七贯，三十七贯里有十贯是虚账'),
        ])->action(function (array $data): void {
            try {
                app(ErrataLedger::class)->record($this->getRecord(), Filament::auth()->user(), (int) $data['source_chapter'], $data['written'], $data['correction']);
            } catch (ValidationException $exception) {
                Notification::make()->danger()->title(collect($exception->errors())->flatten()->first() ?? '登记失败')->send();

                return;
            }
            Notification::make()->success()->title('勘误已登记')->body('从下一章新开始的生成起按勘误写。')->send();
        }), Action::make('back')->label('返回小说')->url(fn (): string => NovelResource::getUrl('view', ['record' => $this->getRecord()]))];
    }
}
