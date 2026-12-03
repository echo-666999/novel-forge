<?php

namespace App\Filament\Resources\Novels\Pages;

use App\Filament\Resources\Novels\NovelResource;
use App\Models\SocialOrderVersion;
use App\Models\User;
use App\Services\Pipeline\SocialOrder;
use App\Services\Pipeline\SocialOrderVersions;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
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
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/** 世界与社会秩序：一处查看本书的时代、背景、世界规则（来自确认设定，只读）和当前生效的社会秩序（时代常理、机构职权与时代用语）；
 * 社会秩序在大纲生成后也能修订（另存新版本），之后新开始的大纲批次和章节按最新版本写和检查。 */
class SocialOrderPlan extends Page implements HasTable
{
    use InteractsWithRecord;
    use InteractsWithTable;

    /** 小说资源权限及面包屑。 */
    protected static string $resource = NovelResource::class;

    /** 单本小说子导航中的名称。 */
    protected static ?string $navigationLabel = '世界与社会秩序';

    /** 子导航排序。 */
    protected static ?int $navigationSort = 8;

    /** 子导航分组。 */
    protected static string|UnitEnum|null $navigationGroup = '人物与世界';

    /** 页面名称。 */
    protected static ?string $title = '世界与社会秩序';

    /** 解析授权小说。 */
    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        abort_unless(NovelResource::canView($this->getRecord()), 403);
    }

    /** 当前生效的社会秩序与版本记录。 */
    public function content(Schema $schema): Schema
    {
        $world = $this->getRecord()->settingConfirmations()->latest('id')->first()?->setting['world'] ?? null;

        return $schema->components([
            Section::make('世界与规则')->compact()->visible($world !== null)
                ->description('来自确认设定，是本书特有的世界规则（检查规则 world-编号）。大纲生成后不能直接改；写错的地方可以在“勘误表”登记，往后按勘误写。')
                ->schema([
                    TextEntry::make('era')->label('时代')->state($world['era'] ?? null),
                    TextEntry::make('background')->label('背景')->state($world['background'] ?? null),
                    TextEntry::make('rules')->label('世界规则')->listWithLineBreaks()->bulleted()->state($world['rules'] ?? []),
                ]),
            Section::make('社会秩序（当前生效）')->compact()
                ->description(fn (): string => $this->sourceLabel().'大纲和正文按它安排人物能做什么、怎么说话；职权与常理作为检查规则，人物越权或违背常理会送修订。修订只影响之后新开始的大纲批次和章节，已开始的运行和已提交章节不变；已写章节里的错误可以登记勘误或走正式稿修订。')
                ->schema([ViewComponent::make('filament.resources.novels.partials.social-order')->viewData(fn (): array => ['order' => app(SocialOrderVersions::class)->current($this->getRecord())['order'] ?? null])]),
            Section::make('版本记录')->compact()->collapsible()->collapsed()
                ->description(fn (): string => '共 '.SocialOrderVersion::where('novel_id', $this->getRecord()->id)->count().' 次修订。')
                ->schema([EmbeddedTable::make()]),
        ]);
    }

    /** 当前版本的来源说明。 */
    private function sourceLabel(): string
    {
        $current = app(SocialOrderVersions::class)->current($this->getRecord());

        return match (true) {
            $current === null => '本书还没有社会秩序，可以点右上角新建一份。',
            $current['version_id'] !== null => '当前是作者修订版本 #'.$current['version_id'].'。',
            default => '当前取自确认设定，尚未修订。',
        };
    }

    /** 修订历史只读。 */
    public function table(Table $table): Table
    {
        return $table->query(SocialOrderVersion::where('novel_id', $this->getRecord()->id))->defaultSort('id', 'desc')->columns([
            TextColumn::make('id')->label('版本')->prefix('#')->color('gray'),
            TextColumn::make('reason')->label('修订原因')->wrap(),
            TextColumn::make('actor_id')->label('修订人')->state(fn (SocialOrderVersion $record): string => User::find($record->actor_id)?->name ?? '账号 #'.$record->actor_id),
            TextColumn::make('created_at')->label('保存时间')->since()->dateTimeTooltip('Y-m-d H:i:s')->color('gray'),
        ])->paginated([10, 25]);
    }

    /** 修订：表单预填当前生效内容，另存新版本。 */
    protected function getHeaderActions(): array
    {
        return [Action::make('revise')->label(fn (): string => app(SocialOrderVersions::class)->current($this->getRecord()) === null ? '新建社会秩序' : '修订社会秩序')
            ->modalHeading('修订社会秩序')->modalWidth('5xl')
            ->modalDescription('保存为新版本，旧版本保留。之后新开始的大纲批次和章节按新版本写和检查。')
            ->fillForm(fn (): array => ['social_order' => app(SocialOrderVersions::class)->current($this->getRecord())['order'] ?? []])
            ->schema([
                Repeater::make('social_order.era_norms')->label('时代常理（'.SocialOrder::MIN_NORMS.'–'.SocialOrder::STORED_MAX_NORMS.'条）')->simple(Textarea::make('norm')->label('常理')->required()->rows(2)->maxLength(500))
                    ->minItems(SocialOrder::MIN_NORMS)->maxItems(SocialOrder::STORED_MAX_NORMS),
                Repeater::make('social_order.institutions')->label('机构与身份的职权（'.SocialOrder::MIN_INSTITUTIONS.'–'.SocialOrder::STORED_MAX_INSTITUTIONS.'个）')->schema([
                    TextInput::make('who')->label('机构或身份')->required()->maxLength(255),
                    Textarea::make('can')->label('管得了什么')->required()->rows(2)->maxLength(500),
                    Textarea::make('cannot')->label('管不了什么')->required()->rows(2)->maxLength(500),
                    Textarea::make('channel')->label('想对主角施压只能走的渠道')->required()->rows(2)->maxLength(500),
                ])->columns(2)->minItems(SocialOrder::MIN_INSTITUTIONS)->maxItems(SocialOrder::STORED_MAX_INSTITUTIONS),
                Repeater::make('social_order.language.address')->label('口语称谓')->schema([
                    TextInput::make('say')->label('口语里怎么叫')->required()->maxLength(255),
                    TextInput::make('avoid')->label('不要用的叫法')->required()->maxLength(255),
                ])->columns(2)->defaultItems(0),
                TagsInput::make('social_order.language.avoid_words')->label('不用的词'),
                TextInput::make('social_order.language.money_measure')->label('钱和度量的说法')->maxLength(500),
                Textarea::make('reason')->label('修订原因')->required()->rows(2)->maxLength(2000),
            ])->action(function (array $data): void {
                try {
                    $version = app(SocialOrderVersions::class)->save($this->getRecord(), Filament::auth()->user(), (array) ($data['social_order'] ?? []), (string) ($data['reason'] ?? ''),
                        app(SocialOrderVersions::class)->latest($this->getRecord())?->id);
                } catch (ValidationException $error) {
                    Notification::make()->danger()->title('社会秩序未保存')->body(implode('；', $error->validator->errors()->all()))->send();

                    return;
                }
                Notification::make()->success()->title('已保存修订版本 #'.$version->id)->body('之后新开始的大纲批次和章节按这个版本写和检查。')->send();
            })];
    }
}
