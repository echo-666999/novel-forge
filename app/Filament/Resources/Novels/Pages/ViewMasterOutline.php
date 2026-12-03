<?php

namespace App\Filament\Resources\Novels\Pages;

use App\Filament\Resources\Novels\NovelResource;
use App\Models\CostLog;
use App\Models\NovelOutlinePlan;
use App\Models\NovelStage;
use App\Models\StoryStructureVersion;
use App\Services\Pipeline\MasterOutline;
use App\Services\Pipeline\OutlineGenerationService;
use App\Services\Pipeline\OutlineThreads;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use UnitEnum;

/** 全书大纲：大纲计划的状态与下一步、全书走向、结局、主角成长线、主要转折、分卷摘要、线索、长程伏笔和节奏与多线提醒，以及大纲请求记录。
 * 逐章的章纲在“章节大纲”页，分卷与弧的修改在“分卷与单元”页。 */
class ViewMasterOutline extends Page
{
    use InteractsWithRecord;

    protected static string $resource = NovelResource::class;

    /** 单本小说子导航中的名称。 */
    protected static ?string $navigationLabel = '全书大纲';

    /** 子导航排序。 */
    protected static ?int $navigationSort = 2;

    /** 子导航分组。 */
    protected static string|UnitEnum|null $navigationGroup = '规划';

    protected static ?string $title = '全书大纲';

    /** 列表条目间距加大，长句换行后也容易分清条目（条目自带字号行高，只能加条目间距）。 */
    private const LIST_STYLE = ['style' => 'display: flex; flex-direction: column; row-gap: .625rem'];

    /** 流程交接而非故障的停止码，显示为“下一步”。 */
    private const NEXT_STEPS = ['master_ready', 'awaiting_next_volume'];

    /** 每次组件请求仅查询一次计划。 */
    private bool $planResolved = false;

    private ?NovelOutlinePlan $resolvedPlan = null;

    /** 从资源作用域解析小说，所有后续查询均限制在该小说下。 */
    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        abort_unless(NovelResource::canView($this->getRecord()), 403);
    }

    /** 本书最新的大纲计划。 */
    public function plan(): ?NovelOutlinePlan
    {
        if (! $this->planResolved) {
            $this->resolvedPlan = $this->getRecord()->outlinePlans()->latest('id')->first();
            $this->planResolved = true;
        }

        return $this->resolvedPlan;
    }

    /** 状态、总纲、结构与提醒分区展示；请求记录默认收起。 */
    public function content(Schema $schema): Schema
    {
        $roadmap = fn (string $key): mixed => data_get($this->plan()?->roadmap, $key);
        $link = fn (string $page, string $label): Action => Action::make('to_'.$page)->label($label)->link()->url(fn (): string => NovelResource::getUrl($page, ['record' => $this->getRecord()]));

        return $schema->components([
            Section::make('大纲进度')->compact()->description('规划用，不是正文；写作时以正式提交的正文为准。')
                ->headerActions([$link('outline', '查看章节大纲 →')])
                ->schema([
                    Flex::make([
                        TextEntry::make('plan_status')->hiddenLabel()->badge()->grow(false)->state(fn (): string => $this->plan()?->statusLabel() ?? '尚未生成大纲')
                            ->color(fn (): string => match ($this->plan()?->status) {
                                'completed', 'volume_ready' => 'success', 'running', 'pending' => 'info', 'paused' => 'warning', 'error' => 'danger', default => 'gray'
                            }),
                        TextEntry::make('completed')->hiddenLabel()->badge()->grow(false)->color('primary')->visible(fn (): bool => $this->plan() !== null)
                            ->state(fn (): string => '章节大纲 '.($this->plan()->next_chapter - 1).' / '.$this->plan()->target_chapters.' 章'),
                        TextEntry::make('next_chapter')->hiddenLabel()->badge()->grow(false)->color('gray')->visible(fn (): bool => $this->plan() !== null)
                            ->state(fn (): string => match (true) {
                                $this->plan()->status === 'completed' => '全部完成',
                                $this->plan()->status === 'volume_ready' => '下一'.MasterOutline::segmentName($this->plan()->config).'从第'.$this->plan()->next_chapter.'章起',
                                default => '下批从第'.$this->plan()->next_chapter.'章起',
                            }),
                    ])->extraAttributes(['style' => 'flex-wrap: wrap']),
                    TextEntry::make('stop_reason')->hiddenLabel()->weight('medium')
                        ->color(fn (): string => in_array($this->plan()?->stop_reason, self::NEXT_STEPS, true) ? 'info' : 'warning')
                        // 大纲已完成时停止码只是流程交接标记，状态标签已说明“全部完成”。
                        ->visible(fn (): bool => filled($this->plan()?->stop_reason) && $this->plan()?->status !== 'completed')
                        ->state(fn (): string => (in_array($this->plan()?->stop_reason, self::NEXT_STEPS, true) ? '下一步：' : '停止原因：').match ($this->plan()?->stop_reason) {
                            'user_paused' => '作者已暂停，成功批次保留，可显式继续', 'execution_limit' => '执行额度耗尽，请显式调整后继续', 'batch_failed' => '本批失败，前面成功章节已保留', 'queue_interrupted' => '任务中断，先核查未知费用', 'dispatch_unconfirmed' => '投递未确认，请先核查状态', 'awaiting_next_stage' => '大纲完成，等待后续阶段', 'master_ready' => '全书大纲与分卷已生成：请到“分卷与单元”页审阅或修改分卷，然后在概览页点“继续大纲”生成章节大纲', 'awaiting_next_volume' => '先写正文；写到已生成的最后一卷时，自动生成会接着生成下一卷，逐章写作时在概览页点“生成下一卷章节大纲”', default => (string) $this->plan()?->stop_reason
                        }),
                    TextEntry::make('empty')->hiddenLabel()->color('gray')->visible(fn (): bool => $this->plan() === null)
                        ->state('确认设定后，在概览页点“生成大纲”：先生成全书大纲与分卷，再按卷生成章节大纲。'),
                ]),
            Section::make('故事走向')->compact()->visible(fn (): bool => filled($roadmap('whole_story_summary')))->schema([
                TextEntry::make('roadmap')->label('全书走向')->state(fn (): ?string => $roadmap('whole_story_summary'))->extraAttributes(['style' => 'line-height: 1.8']),
                TextEntry::make('ending')->label('结局方向')->state(fn (): ?string => $roadmap('ending_direction'))->extraAttributes(['style' => 'line-height: 1.8']),
                TextEntry::make('protagonist_arc')->label('主角成长线')->state(fn (): ?string => $roadmap('protagonist_arc'))->visible(fn (): bool => filled($roadmap('protagonist_arc')))->extraAttributes(['style' => 'line-height: 1.8']),
                TextEntry::make('turning_points')->label('主要转折')->listWithLineBreaks()->bulleted()->extraAttributes(self::LIST_STYLE)->visible(fn (): bool => filled($roadmap('major_turning_points')))
                    ->state(fn (): array => array_map(fn (array $turn): string => '第'.$turn['chapter_number'].'章：'.$turn['change'], $roadmap('major_turning_points') ?? [])),
            ]),
            Section::make('分卷')->compact()->visible(fn (): bool => $this->volumes() !== [])
                ->description('每卷的目标、高潮、卷末状态和卷内的弧在“分卷与单元”页查看和修改。')
                ->headerActions([$link('structure', '查看分卷详情 →')])
                ->schema([
                    TextEntry::make('volumes')->hiddenLabel()->listWithLineBreaks()->bulleted()->extraAttributes(self::LIST_STYLE)
                        ->state(fn (): array => array_map(fn (array $volume): string => $volume['title'].'（第'.$volume['start'].'–'.$volume['end'].'章）：'.$volume['goal'], $this->volumes())),
                ]),
            Section::make('线索与伏笔')->compact()->visible(fn (): bool => filled($roadmap('threads')) || filled($roadmap('foreshadows')))->schema([
                TextEntry::make('threads')->label('线索')->listWithLineBreaks()->bulleted()->extraAttributes(self::LIST_STYLE)->visible(fn (): bool => filled($roadmap('threads')))
                    ->state(fn (): array => array_map(fn (array $thread): string => $thread['key'].' · '.(OutlineThreads::TYPES[$thread['type']] ?? $thread['type']).'「'.$thread['name'].'」 '.$thread['owner'].'：'.$thread['goal'], $roadmap('threads') ?? [])),
                TextEntry::make('foreshadows')->label('长程伏笔')->listWithLineBreaks()->bulleted()->extraAttributes(self::LIST_STYLE)->visible(fn (): bool => filled($roadmap('foreshadows')))
                    ->belowContent('已自动登记到“伏笔账本”，埋设与回收进度在那里跟踪。')
                    ->state(fn (): array => array_map(fn (array $item): string => $item['title'].'：第'.$item['plant_chapter'].'章埋下，第'.$item['payoff_from'].'～'.$item['payoff_to'].'章回收', $roadmap('foreshadows') ?? [])),
            ]),
            // 节奏与多线提醒只供参考，不阻断大纲；后一批已收到同样的提醒。
            Section::make('规划提醒')->compact()->description('只供参考，不阻断生成；下一批章节大纲生成时已带上这些提醒。')
                ->visible(fn (): bool => $this->rhythmIssues() !== [] || $this->rhythmIssues('volume_issues') !== [] || $this->latestIssues('thread_issues') !== [])
                ->schema([
                    TextEntry::make('rhythm_issues')->label('节奏提醒')->listWithLineBreaks()->bulleted()->extraAttributes(self::LIST_STYLE)->color('warning')
                        ->state(fn (): array => $this->rhythmIssues())->visible(fn (): bool => $this->rhythmIssues() !== []),
                    TextEntry::make('volume_issues')->label('分卷提醒')->listWithLineBreaks()->bulleted()->extraAttributes(self::LIST_STYLE)->color('warning')
                        ->belowContent('弧结束时没有大兑现、卷末几章没有中兑现以上；可在章节大纲里调整对应章节，正文写到弧末、卷末时还会再查一次结束状态写到没有。')
                        ->state(fn (): array => $this->rhythmIssues('volume_issues'))->visible(fn (): bool => $this->rhythmIssues('volume_issues') !== []),
                    TextEntry::make('thread_issues')->label('多线提醒（最近一批）')->listWithLineBreaks()->bulleted()->extraAttributes(self::LIST_STYLE)->color('warning')
                        ->state(fn (): array => $this->latestIssues('thread_issues'))->visible(fn (): bool => $this->latestIssues('thread_issues') !== []),
                ]),
            // 请求模型、确认来源与批次尝试统一收起，标题描述给出一行摘要。
            Section::make('请求与费用记录')->collapsible()->collapsed()->compact()->visible(fn (): bool => $this->plan() !== null)
                ->description(fn (): string => count($this->attempts()).' 个大纲批次请求'.$this->planModels())
                ->schema([
                    TextEntry::make('source')->label('来源')->color('gray')->state(fn (): string => '确认设定记录 #'.($this->plan()?->setting_confirmation_id ?? '—').($this->planModels() ?: ' · 请求模型 —')),
                    TextEntry::make('attempt_lines')->label('大纲批次')->listWithLineBreaks()->bulleted()->extraAttributes(self::LIST_STYLE)->placeholder('尚无请求')
                        ->state(fn (): array => collect($this->attempts())->map(fn (array $attempt): string => (match (true) {
                            $attempt['range'] === '0～0' => '全书大纲与分卷', $attempt['mode'] === 'volume_detail' => '细卷纲（第'.$attempt['range'].'章这一卷的单元划分）', default => '第'.$attempt['range'].'章'
                        }).' · '.$attempt['status'].' · '.$attempt['duration'].' · '.$attempt['cost']
                            .' · #'.$attempt['id'].($attempt['cost_log_id'] === null ? '' : ' / 日志 #'.$attempt['cost_log_id']).(filled($attempt['error']) ? ' · 失败：'.$attempt['error'] : ''))->all()),
                ]),
        ]);
    }

    /** 计划所用模型：全书大纲另用模型、或章节大纲中途换过模型时分开写。 */
    private function planModels(): string
    {
        $plan = $this->plan();
        $model = $plan === null ? '' : OutlineGenerationService::outlineModel($plan);
        if ($model === '') {
            return '';
        }
        $master = $plan->config['master_model'] ?? null;

        return $master !== null || $model !== ($plan->config['model'] ?? null)
            ? ' · 全书大纲模型 '.($master ?? $plan->config['model']).' · 章节大纲模型 '.$model : ' · 模型 '.$model;
    }

    /** 当前冻结的分卷。
     * @return list<array<string, mixed>>
     */
    private function volumes(): array
    {
        return StoryStructureVersion::where('novel_id', $this->getRecord()->id)->where('status', 'frozen')->latest('id')->first()?->structure ?? [];
    }

    /** 各成功批次记录的节奏或分卷提醒，按批次先后排列。
     * @return list<string>
     */
    private function rhythmIssues(string $field = 'rhythm_issues'): array
    {
        $plan = $this->plan();
        if ($plan === null) {
            return [];
        }

        return $this->getRecord()->stages()->where('stage', 'outline')->where('status', 'completed')->where('input->outline_plan_id', $plan->id)->orderBy('id')->get()
            ->flatMap(fn ($stage): array => data_get($stage->output, 'data.'.$field) ?? [])->values()->all();
    }

    /** 多线提醒反映当时的统计，只看最近一批，避免早期批次的旧数字与新数字并列。
     * @return list<string>
     */
    private function latestIssues(string $field): array
    {
        $plan = $this->plan();

        return $plan === null ? [] : (data_get($this->getRecord()->stages()->where('stage', 'outline')->where('status', 'completed')->where('input->outline_plan_id', $plan->id)
            ->whereNotNull('output->data->'.$field)->latest('id')->first()?->output, 'data.'.$field) ?? []);
    }

    /** 来源阶段和费用编号从当前计划范围读取，避免混入其他版本或小说。
     * @return list<array<string, mixed>>
     */
    private function attempts(): array
    {
        $plan = $this->plan();
        if ($plan === null) {
            return [];
        }
        $logs = CostLog::query()->select(['id', 'novel_stage_id'])->where('novel_id', $this->getRecord()->id)->get()->keyBy('novel_stage_id');

        return $this->getRecord()->stages()->where('stage', 'outline')->where('input->outline_plan_id', $plan->id)->orderBy('id')->get()->map(fn (NovelStage $stage): array => [
            'id' => $stage->id, 'range' => data_get($stage->input, 'range.start').'～'.data_get($stage->input, 'range.end'), 'mode' => data_get($stage->input, 'mode'), 'status' => $stage->status->label(),
            'duration' => $stage->duration_ms === null ? '耗时未知' : round($stage->duration_ms / 1000, 1).' 秒',
            'cost' => data_get($stage->cost, 'billing_status') === 'estimated' ? '估算 '.data_get($stage->cost, 'estimated_cost').' '.data_get($stage->cost, 'currency') : '金额未知',
            'cost_log_id' => data_get($stage->output, 'data.cost_log_id') ?? $logs->get($stage->id)?->id, 'error' => $stage->error_message,
        ])->all();
    }
}
