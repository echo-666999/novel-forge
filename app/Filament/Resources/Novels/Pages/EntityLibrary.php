<?php

namespace App\Filament\Resources\Novels\Pages;

use App\Filament\Resources\Novels\NovelResource;
use App\Models\EntityDefinitionVersion;
use App\Models\StoryEntity;
use App\Services\Pipeline\EntityDefinitions;
use App\Services\Pipeline\FieldDiff;
use App\Services\Pipeline\RecurringCharacters;
use App\Services\Pipeline\SettingVersionDiff;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View as ViewComponent;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use UnitEnum;

/** 作者设定、别名候选及关系版本管理，与正式动态状态分离。 */
class EntityLibrary extends Page implements HasTable
{
    use InteractsWithRecord;
    use InteractsWithTable;

    /** 沿用小说权限。 */
    protected static string $resource = NovelResource::class;

    /** 单本小说子导航中的名称。 */
    protected static ?string $navigationLabel = '人物与实体库';

    /** 子导航排序。 */
    protected static ?int $navigationSort = 5;

    /** 子导航分组。 */
    protected static string|UnitEnum|null $navigationGroup = '本书设定';

    /** 页面中文名称。 */
    protected static ?string $title = '人物与实体库';

    /** 校验所属小说访问权限。 */
    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        abort_unless(NovelResource::canView($this->getRecord()), 403);
    }

    /** 顶部概览数量，实体以卡片网格展示，下方为作者设定版本表。 */
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('正式实体')->compact()->schema([
                Flex::make([
                    TextEntry::make('entity_count')->hiddenLabel()->badge()->color('primary')->state(fn (): string => '正式实体 '.count($this->entityCards()).' 个'),
                    TextEntry::make('type_counts')->hiddenLabel()->badge()->color('gray')->state(fn (): array => collect($this->entityCards())->countBy('type')->map(fn (int $count, string $type): string => $type.' '.$count)->values()->all()),
                    TextEntry::make('candidate_count')->hiddenLabel()->badge()->color('warning')->state(fn (): string => '待批准候选 '.$this->candidateCount().' 条')->visible(fn (): bool => $this->candidateCount() > 0),
                ])->extraAttributes(['style' => 'flex-wrap: wrap']),
                TextEntry::make('rule')->hiddenLabel()->color('gray')->size('sm')
                    ->state('这里是作者设定，不改变正式事件、存亡、位置或角色知识。修改先存候选，批准后另存版本；既有实体不能改名或删除，可提交别名合并。'),
                RepeatableEntry::make('catalog')->hiddenLabel()->grid(['default' => 1, 'md' => 2, 'xl' => 3])->state(fn (): array => $this->entityCards())->placeholder('尚无正式实体')->schema([
                    Flex::make([
                        TextEntry::make('name')->hiddenLabel()->weight('bold'),
                        TextEntry::make('type')->hiddenLabel()->badge()->grow(false)->color(fn (string $state): string => $state === '人物' ? 'info' : 'gray'),
                    ])->verticallyAlignCenter(),
                    TextEntry::make('summary')->hiddenLabel()->lineClamp(3)->placeholder('未填写描述'),
                    TextEntry::make('aliases')->hiddenLabel()->badge()->color('gray')->visible(fn (?array $state): bool => filled($state)),
                    TextEntry::make('source')->hiddenLabel()->color('gray')->size('sm'),
                ]),
            ]),
            // 反复出场却没有人物卡的人物：提示作者补简卡，只用称呼当名字的单独标出。
            Section::make('反复出场、还没有人物卡')->compact()->visible(fn (): bool => $this->recurring() !== [])
                ->description('在至少'.RecurringCharacters::MIN_CHAPTERS.'章的正式事件里出场，但不在设定人物卡里、也没有作者设定。补一张简卡（名字、欲望、小习惯、代表台词），以后的章节会按卡写他，说话能分辨。')
                ->headerActions([$this->draftCardAction(), $this->addCardAction()])->schema([
                    RepeatableEntry::make('recurring')->hiddenLabel()->grid(['default' => 1, 'md' => 2, 'xl' => 3])->state(fn (): array => array_map(fn (array $row): array => [...$row,
                        'appearances' => '出场'.count($row['chapters']).'章：第'.implode('、', $row['chapters']).'章', 'flag' => $row['title_only'] ? '只有称呼，没有名字' : '有名字，缺人物卡'], $this->recurring()))->schema([
                            Flex::make([
                                TextEntry::make('name')->hiddenLabel()->weight('bold'),
                                TextEntry::make('flag')->hiddenLabel()->badge()->grow(false)->color(fn (string $state): string => str_starts_with($state, '只有') ? 'warning' : 'gray'),
                            ])->verticallyAlignCenter(),
                            TextEntry::make('appearances')->hiddenLabel()->color('gray')->size('sm'),
                        ]),
                ]),
            Section::make('作者设定版本')->compact()->description('新增与修订的候选及已批准版本；新运行冻结批准版本，历史运行保留原输入。')->schema([EmbeddedTable::make()]),
        ]);
    }

    /** 实体卡片：名称、类型、一句话简介、别名与来源；同类实体排在一起。
     * @return list<array{name: string, type: string, summary: ?string, aliases: list<string>, source: string}>
     */
    private function entityCards(): array
    {
        $order = array_flip(array_keys(self::TYPES));

        return StoryEntity::where('novel_id', $this->getRecord()->id)->orderBy('id')->get()
            ->sortBy(fn (StoryEntity $entity): int => $order[$entity->type] ?? PHP_INT_MAX)->values()
            ->map(function (StoryEntity $entity): array {
                $description = $entity->definition['description'] ?? null;

                return [
                    'name' => $entity->name,
                    'type' => self::TYPES[$entity->type] ?? $entity->type,
                    'summary' => is_array($description) ? FieldDiff::text($description['role'] ?? null) : FieldDiff::text($description),
                    'aliases' => array_values($entity->aliases ?? []),
                    'source' => '#'.$entity->id.' · '.match ($entity->origin['kind'] ?? null) {
                        'confirmed_setting' => '来自作者确认设定', 'canonical_commit' => '正文提交时引入', default => '其他来源',
                    },
                ];
            })->all();
    }

    /** 同一次渲染内只统计一次。
     * @var list<array{entity_id: int, name: string, chapters: list<int>, title_only: bool}>|null
     */
    private ?array $recurringRows = null;

    /** 反复出场却没有人物卡的人物。
     * @return list<array{entity_id: int, name: string, chapters: list<int>, title_only: bool}>
     */
    private function recurring(): array
    {
        return $this->recurringRows ??= app(RecurringCharacters::class)->report($this->getRecord());
    }

    /** 让模型起草一张简卡。只在新书出现，点击才发请求，保存为候选，不自动批准。 */
    public function draftCardAction(): Action
    {
        return Action::make('draftCard')->label('让模型起草')->visible(fn (): bool => ($this->getRecord()->generation_config['character_card_draft'] ?? null) === RecurringCharacters::DRAFT_VERSION)
            ->requiresConfirmation()->modalHeading('让模型起草人物简卡')->modalDescription('发一次请求，按这个人物的出场起草一张简卡。保存为候选，不会自动批准。')
            ->schema([
                Select::make('entity_id')->label('人物')->required()->native(false)
                    ->options(fn (): array => collect($this->recurring())->mapWithKeys(fn (array $row): array => [$row['entity_id'] => $row['name'].'（出场'.count($row['chapters']).'章）'])->all()),
            ])->action(function (array $data): void {
                try {
                    app(RecurringCharacters::class)->draft($this->getRecord(), (int) $data['entity_id'], Filament::auth()->user());
                } catch (InvalidArgumentException|ValidationException $exception) {
                    Notification::make()->danger()->title($exception instanceof ValidationException ? (collect($exception->errors())->flatten()->first() ?? '起草失败') : $exception->getMessage())->send();

                    return;
                }
                $this->recurringRows = null;
                Notification::make()->success()->title('人物简卡草稿已保存')->body('还没有批准。核对后在下面的版本表里批准，以后的章节才会按这张卡写他。')->send();
            });
    }

    /** 补人物简卡：选人物，填名字、简介、欲望、小习惯和代表台词，保存即以作者身份批准。 */
    public function addCardAction(): Action
    {
        return Action::make('addCard')->label('补人物简卡')->modalHeading('补人物简卡')
            ->schema([
                Select::make('entity_id')->label('人物')->required()->native(false)
                    ->options(fn (): array => collect($this->recurring())->mapWithKeys(fn (array $row): array => [$row['entity_id'] => $row['name'].'（出场'.count($row['chapters']).'章）'])->all()),
                TextInput::make('real_name')->label('名字（只有称呼的人物请起一个）')->maxLength(200)->helperText('记为这个人物的别名，以后正文称呼他时用这个名字。'),
                Textarea::make('description')->label('他是谁、和主角什么关系')->required()->maxLength(2000),
                Textarea::make('desire')->label('他想要什么（具体、可能失去）')->required()->maxLength(1000),
                TagsInput::make('quirks')->label('小习惯（口头禅、动作、穿着，1–3个）')->required(),
                TagsInput::make('voice_samples')->label('代表台词（1–3句，每句回车确认）')->required(),
            ])->action(function (array $data): void {
                try {
                    app(RecurringCharacters::class)->addCard($this->getRecord(), (int) $data['entity_id'], Filament::auth()->user(), ['real_name' => $data['real_name'] ?? null,
                        'description' => $data['description'], 'desire' => $data['desire'], 'quirks' => array_values($data['quirks'] ?? []), 'voice_samples' => array_values($data['voice_samples'] ?? [])]);
                } catch (ValidationException $exception) {
                    Notification::make()->danger()->title(collect($exception->errors())->flatten()->first() ?? '保存失败')->send();

                    return;
                }
                $this->recurringRows = null;
                Notification::make()->success()->title('人物简卡已保存并批准')->body('以后新开始的章节会按这张卡写他。')->send();
            });
    }

    /** 尚未批准且没有后继的候选数量。 */
    private function candidateCount(): int
    {
        return EntityDefinitionVersion::where('novel_id', $this->getRecord()->id)->where('status', 'candidate')
            ->whereNotIn('id', EntityDefinitionVersion::where('novel_id', $this->getRecord()->id)->whereNotNull('parent_id')->select('parent_id'))->count();
    }

    /** 不可变版本可筛选、比较，批准需要显示完整定义并确认。 */
    public function table(Table $table): Table
    {
        return $table->query(EntityDefinitionVersion::where('novel_id', $this->getRecord()->id))->defaultSort('id', 'desc')->columns([
            TextColumn::make('definition.name')->label('名称')->searchable()->weight('bold')
                ->description(fn (EntityDefinitionVersion $record): string => (self::TYPES[$record->definition['type'] ?? ''] ?? '未标类型').' · '.($record->entity_id === null ? '新增实体' : '实体 #'.$record->entity_id)),
            TextColumn::make('status')->label('状态')->badge()->formatStateUsing(fn (string $state): string => $state === 'approved' ? '已批准' : '候选')
                ->color(fn (string $state): string => $state === 'approved' ? 'success' : 'warning'),
            // 来源编号明确版本链，不以同名候选或空实体编号推断同一对象。
            TextColumn::make('id')->label('版本')->formatStateUsing(fn (EntityDefinitionVersion $record): string => '#'.$record->id.($record->parent_id === null ? '（首次）' : ' ← #'.$record->parent_id))->color('gray'),
            TextColumn::make('effective_from')->label('生效')->formatStateUsing(fn (?int $state): string => '第'.$state.'章起')->placeholder('—'),
            TextColumn::make('reason')->label('原因')->wrap()->lineClamp(2),
            TextColumn::make('created_at')->label('时间')->since()->dateTimeTooltip()->color('gray'),
        ])->filters([SelectFilter::make('status')->label('状态')->options(['candidate' => '候选', 'approved' => '已批准']),
            SelectFilter::make('type')->label('类型')->options(self::TYPES)->query(fn ($query, array $data) => filled($data['value'] ?? null) ? $query->where('definition->type', $data['value']) : $query)])->recordActions([
                Action::make('inspect')->label('定义与版本比较')->modalHeading(fn (EntityDefinitionVersion $record): string => '实体定义 · '.($record->definition['name'] ?? '').' · 记录 #'.$record->id)
                    ->modalWidth('4xl')->modalAutofocus(false)->modalSubmitAction(false)->modalCancelActionLabel('关闭')
                    ->modalContent(fn (EntityDefinitionVersion $record): View => $this->definitionView($record)),
                Action::make('revise')->label('编辑新候选')->fillForm(fn (EntityDefinitionVersion $record): array => ['definition' => $record->definition])->schema(fn (): array => [...$this->fields(), Textarea::make('reason')->label('修订原因')->required()])->action(function (EntityDefinitionVersion $record, array $data): void {
                    app(EntityDefinitions::class)->propose($this->getRecord()->id, Filament::auth()->user(), $data['definition'], $data['reason'], $record->entity_id, $record->id);
                    Notification::make()->success()->title('已保存实体候选')->send();
                }),
                Action::make('approve')->label('批准此候选')->visible(fn (EntityDefinitionVersion $record): bool => $record->status === 'candidate' && ! EntityDefinitionVersion::where('parent_id', $record->id)->exists())->schema(fn (EntityDefinitionVersion $record): array => [
                    ViewComponent::make('filament.resources.novels.pages.entity-definition')->viewData(fn (): array => $this->definitionViewData($record)), Textarea::make('reason')->label('批准原因')->required(),
                    Checkbox::make('acknowledged')->label('我批准此作者设定；它不覆盖正式历史事实。')->accepted()->default(false),
                ])->action(function (EntityDefinitionVersion $record, array $data): void {
                    app(EntityDefinitions::class)->approve($this->getRecord()->id, $record->id, Filament::auth()->user(), $data['reason'], (bool) ($data['acknowledged'] ?? false));
                    Notification::make()->success()->title('实体设定新版本已批准')->send();
                }),
            ])->emptyStateHeading('尚无独立作者版本')->emptyStateDescription('既有正式实体仍可在状态页查看；可选择既有实体建立修订候选。');
    }

    /** 新实体与既有实体都从候选入口开始，不隐式批准。 */
    protected function getHeaderActions(): array
    {
        return [Action::make('create')->label('新增候选')->schema(fn (): array => [...$this->fields(), Textarea::make('reason')->label('新增原因')->required()])->action(function (array $data): void {
            app(EntityDefinitions::class)->propose($this->getRecord()->id, Filament::auth()->user(), $data['definition'], $data['reason']);
            Notification::make()->success()->title('已保存实体候选')->send();
        }), Action::make('existing')->label('修订既有实体 / 别名')->schema([Select::make('entity_id')->label('实体')->options(fn (): array => $this->entities())->required(), Textarea::make('reason')->label('建立修订草稿原因')->required()])->action(function (array $data): void {
            $entity = StoryEntity::where('novel_id', $this->getRecord()->id)->findOrFail($data['entity_id']);
            $definition = app(EntityDefinitions::class)->effective($entity, $this->getRecord()->chapters_done + 1);
            $definition += ['traits' => '', 'rules' => '', 'scope' => '本书作者设定，非正式动态事实', 'relationships' => []];
            app(EntityDefinitions::class)->propose($this->getRecord()->id, Filament::auth()->user(), $definition, $data['reason'], $entity->id);
            Notification::make()->success()->title('已建立修订候选，请编辑新候选')->send();
        }), Action::make('state')->label('正式状态与来源')->url(fn (): string => NovelResource::getUrl('state', ['record' => $this->getRecord()])), Action::make('knowledge')->label('角色知识与经历')->url(fn (): string => NovelResource::getUrl('knowledge', ['record' => $this->getRecord()])), Action::make('back')->label('返回小说')->url(fn (): string => NovelResource::getUrl('view', ['record' => $this->getRecord()]))];
    }

    /** 编辑字段不包含存亡或位置等正式投影属性。 */
    private function fields(): array
    {
        return [TextInput::make('definition.name')->label('稳定名称')->required()->maxLength(200),
            Select::make('definition.type')->label('实体类型')->options(['character' => '人物', 'group' => '群体', 'location' => '地点', 'item' => '物品', 'organization' => '组织', 'animal' => '动物', 'rule' => '世界规则', 'ability' => '能力'])->required(),
            TagsInput::make('definition.aliases')->label('别名（经批准合并到此身份）')->default([]), Textarea::make('definition.description')->label('描述')->required()->maxLength(10000),
            Textarea::make('definition.traits')->label('身份、外貌、价值观、目标、底线与口吻')->default('')->maxLength(10000), Textarea::make('definition.rules')->label('规则与能力限制')->default('')->maxLength(10000),
            Textarea::make('definition.scope')->label('适用范围及引入策略')->required()->maxLength(2000),
            Repeater::make('definition.relationships')->label('初始关系 / 未来关系约束')->schema([Select::make('target_id')->label('同书实体')->options(fn (): array => $this->entities())->required(), Textarea::make('description')->label('关系描述及限制')->required()->maxLength(2000)])->default([])];
    }

    /** 实体类型的中文名，与编辑表单选项一致。 */
    private const TYPES = ['character' => '人物', 'group' => '群体', 'location' => '地点', 'item' => '物品', 'organization' => '组织', 'animal' => '动物', 'rule' => '世界规则', 'ability' => '能力'];

    /** 定义弹窗内容。 */
    private function definitionView(EntityDefinitionVersion $record): View
    {
        return view('filament.resources.novels.pages.entity-definition', $this->definitionViewData($record));
    }

    /** 本版本的分组展示，以及与来源版本的字段对照（没有来源版本时为空）。
     * @return array{groups: list<array{title: ?string, rows: list<array<string, mixed>>}>, diff: ?array, parentLabel: ?string, currentLabel: string, hash: string}
     */
    private function definitionViewData(EntityDefinitionVersion $record): array
    {
        $parent = $record->parent_id === null ? null : EntityDefinitionVersion::where('novel_id', $this->getRecord()->id)->find($record->parent_id);
        $names = StoryEntity::where('novel_id', $this->getRecord()->id)->pluck('name', 'id')->all();

        return [
            'groups' => $this->definitionGroups($record->definition, $names),
            'diff' => $parent === null ? null : $this->definitionDiff($parent->definition, $record->definition, $names),
            'parentLabel' => $parent === null ? null : '#'.$parent->id.'（'.($parent->status === 'approved' ? '已批准' : '候选').'）',
            'currentLabel' => '#'.$record->id.'（'.($record->status === 'approved' ? '已批准' : '候选').'）',
            'hash' => (string) $record->content_hash,
        ];
    }

    /** 按编辑表单的字段顺序分组；表单以外的字段归入“其他”，不丢失内容。
     * @param  array<int, string>  $names
     * @return list<array{title: ?string, rows: list<array<string, mixed>>}>
     */
    private function definitionGroups(array $definition, array $names): array
    {
        $known = ['name', 'type', 'aliases', 'description', 'traits', 'rules', 'scope', 'relationships'];
        $groups = [
            ['title' => '基本信息', 'rows' => [
                ['label' => '稳定名称', 'value' => FieldDiff::text($definition['name'] ?? null)],
                ['label' => '实体类型', 'value' => self::TYPES[$definition['type'] ?? ''] ?? FieldDiff::text($definition['type'] ?? null)],
                ['label' => '别名', 'items' => array_values(array_filter(array_map(FieldDiff::text(...), FieldDiff::listOf($definition['aliases'] ?? null)))), 'tags' => true],
            ]],
            ['title' => '设定内容', 'rows' => [
                ['label' => '描述', 'value' => FieldDiff::text($definition['description'] ?? null)],
                ['label' => '身份、外貌、价值观、目标、底线与口吻', 'value' => FieldDiff::text($definition['traits'] ?? null)],
                ['label' => '规则与能力限制', 'value' => FieldDiff::text($definition['rules'] ?? null)],
                ['label' => '适用范围及引入策略', 'value' => FieldDiff::text($definition['scope'] ?? null)],
            ]],
            ['title' => '关系', 'rows' => [['label' => '初始关系 / 未来关系约束', 'items' => $this->relationships($definition, $names)]]],
        ];
        $other = SettingVersionDiff::lines(array_diff_key($definition, array_flip($known)));
        if ($other !== []) {
            $groups[] = ['title' => '其他', 'rows' => [['label' => '其他字段', 'items' => $other]]];
        }

        return $groups;
    }

    /** 与来源版本按字段对照：别名与关系按条目比较。
     * @param  array<int, string>  $names
     */
    private function definitionDiff(array $old, array $new, array $names): array
    {
        $known = ['name', 'type', 'aliases', 'description', 'traits', 'rules', 'scope', 'relationships'];
        $type = fn (array $definition): ?string => self::TYPES[$definition['type'] ?? ''] ?? FieldDiff::text($definition['type'] ?? null);
        $other = fn (array $definition): array => SettingVersionDiff::lines(array_diff_key($definition, array_flip($known)));

        return FieldDiff::summarize([
            FieldDiff::section('基本信息', [
                FieldDiff::scalar('稳定名称', $old['name'] ?? null, $new['name'] ?? null),
                FieldDiff::scalar('实体类型', $type($old), $type($new)),
                ...FieldDiff::set('别名', $old['aliases'] ?? null, $new['aliases'] ?? null),
            ]),
            FieldDiff::section('设定内容', [
                FieldDiff::scalar('描述', $old['description'] ?? null, $new['description'] ?? null),
                FieldDiff::scalar('身份、外貌、价值观、目标、底线与口吻', $old['traits'] ?? null, $new['traits'] ?? null),
                FieldDiff::scalar('规则与能力限制', $old['rules'] ?? null, $new['rules'] ?? null),
                FieldDiff::scalar('适用范围及引入策略', $old['scope'] ?? null, $new['scope'] ?? null),
            ]),
            FieldDiff::section('关系', FieldDiff::set('关系', $this->relationships($old, $names), $this->relationships($new, $names))),
            FieldDiff::section('其他', FieldDiff::set('其他字段', $other($old), $other($new))),
        ]);
    }

    /** 关系显示为“对象：描述”，对象用同书实体名称代替编号。
     * @param  array<int, string>  $names
     * @return list<string>
     */
    private function relationships(array $definition, array $names): array
    {
        $items = [];
        foreach (FieldDiff::listOf($definition['relationships'] ?? null) as $relationship) {
            $relationship = (array) $relationship;
            $target = $relationship['target_id'] ?? null;
            $items[] = ($names[$target] ?? ('实体 #'.$target)).'：'.(FieldDiff::text($relationship['description'] ?? null) ?? '未填写');
        }

        return $items;
    }

    /** 所有关系选项按小说隔离。 */
    private function entities(): array
    {
        return StoryEntity::where('novel_id', $this->getRecord()->id)->pluck('name', 'id')->all();
    }
}
