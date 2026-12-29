<?php

namespace App\Filament\Resources\Novels\Pages;

use App\Filament\Resources\Novels\NovelResource;
use App\Filament\Resources\Novels\Schemas\NovelPreparationForm;
use App\Filament\Support\NovelSettingsActions;
use App\Models\Novel;
use App\Models\NovelOutlineChapter;
use App\Models\NovelOutlinePlan;
use App\Models\OutlineChapterRevision;
use App\Models\SettingRevision;
use App\Models\User;
use App\Services\Pipeline\BookAuthorship;
use App\Services\Pipeline\ContentGenerationService;
use App\Services\Pipeline\NovelPreparationService;
use App\Services\Pipeline\OutlineRevisions;
use App\Services\Pipeline\OutlineRhythm;
use App\Services\Pipeline\ProductionRunService;
use App\Services\Pipeline\SettingRevisionService;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Locked;

/** 引导建书的筹备页：从生成设定一步步走到确认开书。付费生成都要作者先确认。 */
class PrepareNovel extends Page
{
    use InteractsWithRecord;

    protected static string $resource = NovelResource::class;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $breadcrumb = '筹备';

    private const VIEWS = 'filament.resources.novels.partials.';

    /** 正在看的步骤。 */
    #[Locked]
    public string $step = 'generate';

    /** 审定设定时正在看的分段。 */
    #[Locked]
    public string $part = 'world';

    /** 当前这一步显示的是进度（running / stopped）还是内容（done）。 */
    #[Locked]
    public string $phase = 'running';

    /** 表单载入时的设定来源，防止把旧表单写到新来源上。 */
    #[Locked]
    public ?string $sourceHash = null;

    /** 表单载入时的分卷版本。 */
    #[Locked]
    public ?int $structureId = null;

    /** 页面上显示的 AI 修改稿。 */
    #[Locked]
    public ?int $revisionId = null;

    /** 页面上这份修改稿的状态。 */
    #[Locked]
    public ?string $revisionStatus = null;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    private ?SettingRevision $resolvedRevision = null;

    /** 本次请求已经离开筹备页。 */
    private bool $left = false;

    private bool $planResolved = false;

    private ?NovelOutlinePlan $resolvedPlan = null;

    /** @var array<string, mixed>|null */
    private ?array $resolvedProgress = null;

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        abort_unless(NovelResource::canView($this->getRecord()), 403);
        if (! $this->novel()->isPreparing()) {
            $this->leave('view');

            return;
        }
        $this->enter($this->service()->currentStep($this->novel()));
    }

    /** 别的页面已经开书或归档时离开本页。 */
    #[Unexposed]
    public function hydrate(): void
    {
        if (! $this->novel()->isPreparing()) {
            $this->leave('view');
        }
    }

    #[Unexposed]
    public function getTitle(): string
    {
        return '筹备《'.$this->novel()->title.'》';
    }

    #[Unexposed]
    public function getSubheading(): string
    {
        return '筹备中。确认开书后才开始写正文；离开后可以在小说书架点「继续筹备」回来。';
    }

    /** 筹备期间不显示工作台导航。
     * @return array<never>
     */
    #[Unexposed]
    public function getSubNavigation(): array
    {
        return [];
    }

    /** @return array<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('costs')->label('费用明细')->color('gray')->icon('heroicon-m-banknotes')
                ->url(fn (): string => NovelResource::getUrl('costs', ['record' => $this->getRecord()])),
            NovelSettingsActions::stageModels(fn (): Novel => $this->novel(),
                '只影响之后新开始的请求：设定在重新生成或让 AI 修改时生效；全书大纲和单元划分在锁定设定时定下；章节大纲在开始或继续生成时生效；细纲、正文、检查与评审在开书后生效。')->color('gray'),
            Action::make('restart')->label('另起一份筹备')->color('gray')->icon('heroicon-m-arrow-path')
                ->modalHeading('另起一份筹备')->modalIcon('heroicon-o-arrow-path')
                ->modalDescription('适合要大改创意或篇幅的时候。之前填写的内容会带回一份新草稿，由你修改后再开始生成。现在这份筹备会归档，已有内容和费用都保留，可以在书架的归档里找回。这一步不调用模型。')
                ->modalSubmitActionLabel('带回草稿并归档这一份')
                ->action(function (): void {
                    $draft = null;
                    $this->attempt('还不能另起一份', function () use (&$draft): void {
                        $draft = $this->service()->restart($this->novel(), $this->author());
                    });
                    if ($draft !== null) {
                        Notification::make()->success()->title('已带回一份新草稿')->body('原来的筹备已归档。')->send();
                        $this->left = true;
                        $this->cacheSchema('content', null);
                        $this->redirect(NovelResource::getUrl('guide', ['draft' => $draft->id]));
                    }
                }),
        ];
    }

    #[Unexposed]
    public function form(Schema $schema): Schema
    {
        $fields = match ($this->mode()) {
            'questions' => NovelPreparationForm::questions($this->service()->questions($this->novel())),
            'setting' => NovelPreparationForm::part($this->part),
            'master' => NovelPreparationForm::volumes($this->volumes(), $this->novel()->target_chapters),
            'launch' => NovelPreparationForm::launch($this->novel(), ProductionRunService::launchLimit($this->novel()),
                count(app(ContentGenerationService::class)->unacknowledgedUnknownIds($this->novel())),
                $this->plan()->next_chapter <= $this->novel()->target_chapters),
            default => [],
        };

        return $schema->statePath('data')->components($fields);
    }

    #[Unexposed]
    public function content(Schema $schema): Schema
    {
        if ($this->left) {
            return $schema->components([]);
        }

        return $schema->components([
            View::make(self::VIEWS.'preparation-steps')->viewData(fn (): array => ['steps' => $this->stepBar()]),
            ...$this->stepComponents(),
            View::make(self::VIEWS.'preparation-footer')->viewData(fn (): array => $this->footer()),
        ]);
    }

    /** 回答和开书选择随填随存；改了授权范围要重新勾选确认。 */
    #[Unexposed]
    public function updated(string $property): void
    {
        if (! str_starts_with($property, 'data.')) {
            return;
        }
        if ($this->mode() === 'launch' && in_array($property, ['data.mode', 'data.count'], true)) {
            $this->data['accept'] = false;
        }
        $this->attempt('没有保存', function (): void {
            match ($this->mode()) {
                'questions' => $this->saveCurrent(complete: false),
                'launch' => $this->saveCurrent(),
                default => null,
            };
        });
    }

    /** 轮询生成进度；生成结束或停下时换到对应内容。 */
    public function refreshProgress(): void
    {
        if ($this->left) {
            return;
        }
        $this->forget();
        if ($this->mode() === 'revising') {
            if ($this->revision()?->id !== $this->revisionId || $this->revision()?->status !== $this->revisionStatus) {
                $this->enter($this->step);
            }

            return;
        }
        $state = $this->progress()['state'];
        if ($this->phase !== 'done' && $state !== $this->phase) {
            $this->enter($this->service()->currentStep($this->novel()));
        }
    }

    /** 采纳页面上的 AI 修改稿。 */
    public function adoptRevision(): void
    {
        $this->settleRevision('没有采纳', '已采纳修改稿', fn (int $id) => $this->revisions()->adopt($this->novel(), $id));
    }

    /** 取消还在排队的修改请求。 */
    public function cancelRevision(): void
    {
        $this->settleRevision('没有取消', '已取消，请求没有发出', fn (int $id) => $this->revisions()->cancel($this->novel(), $id));
    }

    /** 保存当前内容后去另一步。 */
    public function goTo(string $step): void
    {
        $this->attempt('还不能离开这一步', function () use ($step): void {
            if ($step === $this->step) {
                return;
            }
            $this->saveCurrent(complete: $step === 'setting');
            $this->enter($this->service()->moveTo($this->novel(), $step));
            $this->js('window.scrollTo({ top: 0 })');
        });
    }

    /** 保存这一段设定后去另一段。 */
    public function goToPart(string $part): void
    {
        $this->attempt('这一段还没保存', function () use ($part): void {
            if ($this->mode() !== 'setting' || $part === $this->part || ! array_key_exists($part, NovelPreparationService::PARTS)) {
                return;
            }
            $this->saveCurrent(next: $part);
            $this->enter('setting');
            $this->js('window.scrollTo({ top: 0 })');
        });
    }

    /** 回到流程当前所在的步骤。 */
    public function backToCurrent(): void
    {
        $this->attempt('还不能继续', fn () => $this->goTo($this->service()->currentStep($this->novel())));
    }

    public function save(): void
    {
        if ($this->attempt('没有保存', fn () => $this->saveCurrent(complete: false))) {
            Notification::make()->success()->title('已保存')->send();
        }
    }

    public function launch(): void
    {
        $this->attempt('没有开书', function (): void {
            if ($this->mode() !== 'launch') {
                return;
            }
            $data = $this->formState();
            $mode = (string) $data['mode'];
            $page = $this->service()->launch($this->novel(), $this->author(), $mode, (int) ($data['count'] ?? 1), (string) $data['review_strictness'], (bool) ($data['confirm_unknown'] ?? false));
            Notification::make()->success()->title('已开书')->body($page === 'run' ? '自动生成已开始，可以在这里查看进度。' : '第1章候选已开始生成。')->send();
            $this->leave($page);
        });
    }

    #[Unexposed]
    public function retargetProfileAction(): Action
    {
        return NovelSettingsActions::retargetProfile(fn (): Novel => $this->novel());
    }

    #[Unexposed]
    public function reviseSettingAction(): Action
    {
        return Action::make('reviseSetting')->label('让 AI 修改')->visible(fn (): bool => $this->mode() === 'setting')
            ->beforeFormFilled(fn (Action $action) => $this->prepareModal($action, '这一段还没保存', fn () => $this->saveCurrent()))
            ->modalHeading('让 AI 修改设定')->modalIcon('heroicon-o-sparkles')
            ->modalDescription(fn (): HtmlString => $this->briefing(
                'AI 按你的意见在当前设定上修改，生成一份修改稿。你看过对照并采纳后才会生效，采纳后还可以接着提意见。',
                $this->service()->forecast($this->novel(), 'revision'),
            ))
            ->fillForm(function (): array {
                $last = $this->revision();
                $retry = $last !== null && in_array($last->status, ['failed', 'unchanged', 'cancelled', 'discarded'], true);

                return ['feedback' => $retry ? $last->feedback : '', 'parts' => $retry ? $last->parts : array_keys(NovelPreparationService::PARTS), 'accept' => false, 'confirm_unknown' => false];
            })
            ->schema(fn (): array => [...NovelPreparationForm::settingRevision(),
                ...($this->revisions()->resultUnknown($this->novel()) ? [NovelPreparationForm::unknownConfirmation()] : []),
                NovelPreparationForm::acceptance('我确认调用模型生成修改稿并产生费用。')])
            ->modalSubmitActionLabel('生成修改稿')
            ->action(function (array $data): void {
                $this->attempt('没有开始修改', function () use ($data): void {
                    $this->saveCurrent();
                    $this->announce($this->revisions()->start($this->novel(), $this->author(), (string) $data['feedback'], array_values((array) $data['parts']), (bool) ($data['confirm_unknown'] ?? false)), '已开始生成修改稿');
                });
                $this->enterCurrent();
            });
    }

    #[Unexposed]
    public function discardRevisionAction(): Action
    {
        return Action::make('discardRevision')->label('放弃修改稿')->visible(fn (): bool => $this->mode() === 'proposal')
            ->requiresConfirmation()->color('danger')->modalHeading('放弃这份修改稿')
            ->modalDescription('设定保持修改前的样子。这份修改稿放弃后不能再采纳，已产生的费用照常记录。')
            ->modalSubmitActionLabel('放弃修改稿')
            ->action(fn () => $this->settleRevision('没有放弃', '已放弃修改稿', fn (int $id) => $this->revisions()->discard($this->novel(), $id)));
    }

    #[Unexposed]
    public function undoRevisionAction(): Action
    {
        return Action::make('undoRevision')->label('撤销上次采纳')->visible(fn (): bool => $this->mode() === 'setting')
            ->requiresConfirmation()->color('warning')->modalHeading('撤销上次采纳的修改稿')
            ->modalDescription(fn (): string => '设定会恢复到采纳「'.str($this->revisions()->undoable($this->novel())?->feedback ?? '')->limit(60).'」之前的样子。不调用模型。')
            ->modalSubmitActionLabel('撤销')
            ->action(function (): void {
                $this->attempt('没有撤销', function (): void {
                    $this->saveCurrent();
                    $revision = $this->revisions()->undoable($this->novel());
                    if ($revision === null) {
                        throw ValidationException::withMessages(['preparation' => '采纳之后设定又改过，不能撤销。你刚才的修改已保存。']);
                    }
                    $this->revisions()->undo($this->novel(), $revision->id);
                    Notification::make()->success()->title('已撤销上次采纳')->send();
                });
                $this->enterCurrent();
            });
    }

    #[Unexposed]
    public function resumeAction(): Action
    {
        $label = fn (): string => $this->plan() === null ? '重新生成设定' : '继续生成';

        return Action::make('resume')->label($label)->visible(fn (): bool => ! $this->left && $this->progress()['state'] === 'stopped')
            ->modalHeading($label)->modalIcon('heroicon-o-sparkles')
            ->modalDescription(fn (): HtmlString => $this->briefing(
                $this->plan() === null ? '用原来的创意再生成一次设定。已有的记录和费用会保留。' : '从停下的地方接着生成，已完成的部分不会重跑。',
                $this->service()->forecast($this->novel(), match (true) {
                    $this->plan() === null => 'setting',
                    $this->plan()->roadmap === null => 'master',
                    default => 'chapters',
                }),
            ))
            ->schema(fn (): array => [...$this->unknownFields(), NovelPreparationForm::acceptance('我确认调用模型并产生费用。')])
            ->modalSubmitActionLabel($label)
            ->action(function (array $data): void {
                $this->attempt('没有开始生成', function () use ($data): void {
                    $this->announce($this->service()->resume($this->novel(), $this->author(), (bool) ($data['confirm_unknown'] ?? false)), '已开始生成');
                });
                $this->enterCurrent();
            });
    }

    #[Unexposed]
    public function lockAction(): Action
    {
        return Action::make('lock')->label('锁定设定并生成全书大纲')->visible(fn (): bool => $this->mode() === 'setting')
            ->beforeFormFilled(fn (Action $action) => $this->prepareModal($action, '设定还不能锁定', function (): void {
                $this->saveCurrent();
                if ($this->service()->hasUnanswered($this->novel())) {
                    throw ValidationException::withMessages(['preparation' => '还有阻塞问题没回答，请回到「回答待确认问题」补上。']);
                }
            }))
            ->modalHeading('锁定设定并生成全书大纲')->modalIcon('heroicon-o-lock-closed')->color('warning')
            ->modalDescription(fn (): HtmlString => $this->briefing(
                '锁定后，设定、回答、题材和文风都不能再改。全书大纲和之后的正文都按这份设定写。',
                '接着会生成全书大纲与分卷，生成后停下来等你审定。',
                $this->service()->forecast($this->novel(), 'master'),
            ))
            ->schema([NovelPreparationForm::acceptance('我已审定设定，确认锁定并调用模型生成全书大纲，接受相应费用。')])
            ->modalSubmitActionLabel('锁定并开始生成')
            ->action(function (): void {
                $this->attempt('设定没有锁定', function (): void {
                    $this->saveCurrent();
                    $plan = $this->service()->lock($this->novel(), $this->author());
                    $this->announce($plan->status !== 'error', '设定已锁定，开始生成全书大纲');
                });
                $this->enterCurrent();
            });
    }

    #[Unexposed]
    public function startChaptersAction(): Action
    {
        return Action::make('startChapters')->label('审定分卷并生成开头章纲')->visible(fn (): bool => $this->mode() === 'master')
            ->beforeFormFilled(fn (Action $action) => $this->prepareModal($action, '分卷还没保存', fn () => $this->saveCurrent()))
            ->modalHeading('生成开头章纲')->modalIcon('heroicon-o-sparkles')
            ->modalDescription(fn (): HtmlString => $this->briefing(
                '按现在的分卷，先划分第一卷的单元，再生成开头两个单元的章纲，生成后停下来等你审定。',
                '开始后，筹备页里不能再调整分卷。',
                $this->service()->forecast($this->novel(), 'chapters'),
            ))
            ->schema(fn (): array => [...$this->unknownFields(), NovelPreparationForm::acceptance('我确认按这份分卷调用模型生成开头章纲，接受相应费用。')])
            ->modalSubmitActionLabel('开始生成')
            ->action(function (array $data): void {
                $this->attempt('没有开始生成', function () use ($data): void {
                    $this->saveCurrent();
                    $plan = $this->service()->startChapters($this->novel(), $this->author(), (bool) ($data['confirm_unknown'] ?? false));
                    $this->announce($plan->status !== 'error', '开始生成开头章纲');
                });
                $this->enterCurrent();
            });
    }

    #[Unexposed]
    public function reviseChapterAction(): Action
    {
        return Action::make('reviseChapter')->label('修订')->visible(fn (): bool => $this->mode() === 'chapters')
            ->slideOver()->modalWidth('3xl')->modalAutofocus(false)
            ->modalHeading(function (array $arguments): string {
                $chapter = $this->chapter($arguments);

                return '修订第'.$chapter->chapter_number.'章 · '.$chapter->title;
            })
            ->modalDescription('保存后，这一章的正文按修订后的章纲写。不调用模型。')
            ->fillForm(function (array $arguments): array {
                $chapter = $this->chapter($arguments);

                return ['expected_id' => app(OutlineRevisions::class)->latest($chapter->id)?->id, ...$this->effective($chapter)];
            })
            ->schema(NovelPreparationForm::chapterRevision())
            ->modalSubmitActionLabel('保存修订')
            ->action(function (array $arguments, array $data, Action $action): void {
                $chapter = $this->chapter($arguments);
                try {
                    app(OutlineRevisions::class)->revise($this->novel()->id, $chapter->id, $this->author(), $data, '筹备时修订开头章纲',
                        filled($data['expected_id'] ?? null) ? (int) $data['expected_id'] : null);
                } catch (ValidationException $exception) {
                    Notification::make()->danger()->title('修订没有保存')->body($this->message($exception))->send();
                    $action->halt();
                }
                Notification::make()->success()->title('第'.$chapter->chapter_number.'章章纲已修订')->send();
            });
    }

    /** 当前显示的内容：可编辑的步骤名，或 progress、review。 */
    private function mode(): string
    {
        if ($this->left) {
            return 'left';
        }
        if ($this->phase !== 'done') {
            return 'progress';
        }
        $locked = $this->plan() !== null;

        return match ($this->step) {
            'questions' => $locked ? 'review' : $this->step,
            'setting' => match (true) {
                $locked => 'review',
                in_array($this->revisionStatus, ['pending', 'running'], true) => 'revising',
                $this->revisionStatus === 'ready' => 'proposal',
                default => 'setting',
            },
            'master' => $this->service()->canEditVolumes($this->plan()) && $this->volumes() !== [] ? 'master' : 'review',
            'chapters', 'launch' => $this->step,
            default => 'review',
        };
    }

    private function enterCurrent(): void
    {
        $this->forget();
        if (! $this->novel()->isPreparing()) {
            $this->leave('view');

            return;
        }
        $this->enter($this->service()->currentStep($this->novel()));
    }

    /** 换到某一步并重新载入表单。 */
    private function enter(string $step): void
    {
        $this->forget();
        $service = $this->service();
        $novel = $this->novel();
        $reachable = $service->reachable($novel);
        $this->step = $step;
        $this->phase = $step === end($reachable) ? $this->progress()['state'] : 'done';
        $this->sourceHash = null;
        $this->structureId = null;
        $revision = $step === 'setting' && $this->plan() === null ? $this->revision() : null;
        $this->revisionId = $revision?->id;
        $this->revisionStatus = $revision?->status;
        $this->resetErrorBag();
        $state = [];
        switch ($this->mode()) {
            case 'questions':
            case 'setting':
                $review = $service->review($novel);
                $this->sourceHash = $review['source_hash'];
                $this->part = $review['part'];
                $state = $this->step === 'questions' ? ['answers' => $review['answers']] : ['setting' => $review['setting']];
                break;
            case 'master':
                $this->structureId = $service->structure($novel)?->id;
                $state = ['volumes' => array_map(fn (array $volume): array => array_intersect_key($volume, ['end' => 1, ...NovelPreparationService::VOLUME_FIELDS]), $this->volumes())];
                break;
            case 'launch':
                $state = [...$service->launchChoice($novel), 'confirm_unknown' => false, 'accept' => false];
                break;
        }
        $this->data = [];
        $this->cacheSchema('form', null);
        $this->cacheSchema('content', null);
        $this->form->fill($state);
    }

    private function saveCurrent(bool $complete = true, ?string $next = null): void
    {
        $service = $this->service();
        $novel = $this->novel();
        $mode = $this->mode();
        if (in_array($mode, ['questions', 'setting'], true) && $service->review($novel)['source_hash'] !== $this->sourceHash) {
            throw ValidationException::withMessages(['preparation' => '设定来源已变化，请刷新页面后再审定。']);
        }
        switch ($mode) {
            case 'questions':
                $answers = $complete ? ($this->formState()['answers'] ?? []) : ($this->data['answers'] ?? []);
                $service->saveAnswers($novel, (array) $answers, $complete);
                break;
            case 'setting':
                $service->savePart($novel, $this->part, (array) ($this->formState()['setting'] ?? []), $next);
                break;
            case 'master':
                $service->saveVolumes($novel, $this->author(), (array) ($this->formState()['volumes'] ?? []), $this->structureId);
                $this->structureId = $service->structure($novel)?->id;
                break;
            case 'launch':
                $service->saveLaunchChoice($novel, (array) $this->data);
                break;
        }
    }

    /** 收起的条目里也有错误，校验失败时一并提示。
     * @return array<string, mixed>
     */
    private function formState(): array
    {
        try {
            return $this->form->getState();
        } catch (ValidationException $exception) {
            Notification::make()->danger()->title('还有内容需要补全')->body(collect($exception->errors())->flatten()->unique()->take(3)->implode(' '))->send();

            throw $exception;
        }
    }

    /** @param  Closure(): mixed  $operation */
    private function prepareModal(Action $action, string $title, Closure $operation): void
    {
        if (! $this->attempt($title, $operation)) {
            $action->cancel();
        }
    }

    /** 执行操作；业务拒绝用通知说明，对应到本页字段的错误同时标在字段下。
     * @param  Closure(): mixed  $operation
     */
    private function attempt(string $title, Closure $operation): bool
    {
        if ($this->left) {
            return false;
        }
        try {
            $operation();

            return true;
        } catch (ValidationException $exception) {
            $keys = array_keys($exception->errors());
            if (collect($keys)->every(fn (string $key): bool => str_starts_with($key, 'data.'))) {
                throw $exception;
            }
            Notification::make()->danger()->title($title)->body($this->message($exception))->send();
            foreach ($exception->errors() as $key => $messages) {
                if (preg_match('/\A(answers\.\d+|volumes\.\d+\.[a-z_]+)\z/', $key) === 1 && data_get($this->data, $key) !== null) {
                    $this->addError('data.'.$key, $messages[0]);
                }
            }
        } catch (InvalidArgumentException $exception) {
            Notification::make()->danger()->title($title)->body($exception->getMessage())->send();
        }

        return false;
    }

    private function message(ValidationException $exception): string
    {
        return collect($exception->errors())->flatten()->unique()->implode(' ');
    }

    private function announce(bool $queued, string $title): void
    {
        $queued
            ? Notification::make()->success()->title($title)->send()
            : Notification::make()->warning()->title('生成任务投递未确认')->body('请看页面上的状态。')->send();
    }

    private function leave(string $page): void
    {
        $this->left = true;
        $this->cacheSchema('form', null);
        $this->cacheSchema('content', null);
        $this->redirect(NovelResource::getUrl($page, ['record' => $this->getRecord()]));
    }

    /** @return list<Component> */
    private function stepComponents(): array
    {
        $mode = $this->mode();
        if ($mode === 'progress') {
            return [View::make(self::VIEWS.'preparation-progress')->viewData(fn (): array => [
                'progress' => $this->progress(),
                'action' => $this->plan() === null ? '重新生成设定' : '继续生成',
                'workbench' => $this->plan()?->stop_reason === 'budget_exhausted' ? NovelResource::getUrl('view', ['record' => $this->getRecord()]) : null,
            ])];
        }
        $plan = $this->plan();

        return match ($mode) {
            'revising' => [View::make(self::VIEWS.'preparation-progress')->viewData(fn (): array => [
                'progress' => $this->revisions()->progress($this->revision()), 'action' => '', 'workbench' => null,
                'feedback' => $this->revision()->feedback, 'cancellable' => $this->revisionStatus === 'pending',
            ])],
            'proposal' => [
                View::make(self::VIEWS.'preparation-revision')->viewData(fn (): array => [
                    'feedback' => $this->revision()->feedback, 'summary' => (string) $this->revision()->summary,
                    'kept' => (array) ($this->revision()->input['kept_parts'] ?? []),
                ]),
                Section::make('修改对照')->compact()->schema([View::make(self::VIEWS.'field-diff')->viewData(fn (): array => [
                    'diff' => $this->revisions()->diff($this->revision()->base_setting, $this->revision()->setting), 'oldLabel' => '当前设定', 'newLabel' => 'AI 修改稿',
                ])]),
            ],
            'questions' => [EmbeddedSchema::make('form')],
            'setting' => [
                View::make(self::VIEWS.'preparation-parts')->viewData(fn (): array => [
                    'parts' => array_map(fn (array $part): string => $part[0], NovelPreparationService::PARTS), 'current' => $this->part,
                    'profile' => NovelPreparationForm::profile($this->novel()), 'editable' => $this->novel()->settingConfirmations()->doesntExist(),
                    'revision' => $this->revisionPanel(),
                ]),
                ...$this->answersReminder(),
                EmbeddedSchema::make('form'),
                ...($this->part === array_key_last(NovelPreparationService::PARTS)
                    ? [Callout::make('下一步将锁定设定')->warning()->description('锁定后设定、回答、题材和文风都不能再改。可以点上面的分段回去再检查一遍。')]
                    : []),
            ],
            'master' => [
                $this->roadmapSection(),
                Section::make('分卷')->compact()->description('可以调整每卷的范围和内容。开始生成开头章纲后，这里不能再改；直接离开这一页前，请先点底部「保存」。')->schema([EmbeddedSchema::make('form')]),
            ],
            'chapters' => [View::make(self::VIEWS.'preparation-chapters')->viewData(fn (): array => ['units' => $this->units(), 'through' => $this->plan()->next_chapter - 1, 'more' => $this->plan()->next_chapter <= $this->novel()->target_chapters])],
            'launch' => [
                ...$this->authorshipNotice(),
                Section::make('已定下的内容')->compact()->schema([
                    View::make(self::VIEWS.'launch-summary')->viewData(fn (): array => NovelPreparationForm::summary($this->novel(), $this->plan(), $this->volumes(),
                        OutlineChapterRevision::query()->where('novel_id', $this->novel()->id)->distinct()->count('outline_chapter_id'))),
                ]),
                Section::make('怎么开始写')->compact()->schema([EmbeddedSchema::make('form')]),
            ],
            default => match ($this->step) {
                'generate' => [Callout::make('设定已生成')->success()
                    ->description('设定生成成功后不能重新生成。要大改创意或篇幅，请点右上角「另起一份筹备」。'),
                    $this->fields('原始创意', [['title' => null, 'rows' => [['label' => '创意', 'value' => $this->novel()->premise_raw]]]])],
                'questions' => [$this->fields('已锁定的回答', [['title' => null, 'rows' => array_map(fn (array $decision): array => ['label' => $decision['question'], 'value' => filled($decision['answer'] ?? null) ? $decision['answer'] : '暂未决定'], (array) $plan->confirmation->decisions)
                    ?: [['label' => '待确认问题', 'value' => '这份设定没有待确认问题。']]]])],
                'setting' => [Section::make('已锁定的设定')->compact()->schema([
                    View::make('filament.resources.novels.pages.setting-confirmation')->viewData(['setting' => BlueprintVersions::presentation($plan->confirmation->setting, $plan->confirmation->decisions ?? []), 'confirmation' => $plan->confirmation, 'plans' => [$plan->id]]),
                ])],
                default => [$this->roadmapSection(), ...($this->volumes() === [] ? [] : [$this->fields('分卷', NovelPreparationForm::volumeList($this->volumes()))])],
            },
        };
    }

    /** @return list<Component> */
    private function answersReminder(): array
    {
        $answers = $this->service()->review($this->novel())['answers'];
        $rows = [];
        foreach ($this->service()->questions($this->novel()) as $index => $question) {
            if (filled($answers[$index] ?? null)) {
                $rows[] = ['label' => $question['question'], 'value' => $answers[$index]];
            }
        }
        if ($rows === []) {
            return [];
        }

        return [Section::make('你对问题的回答（'.count($rows).'）')->compact()->collapsible()->collapsed($this->part !== 'world')
            ->description('回答不会自动改写设定。相关内容可以在下面改，也可以点「让 AI 修改」。')
            ->schema([View::make(self::VIEWS.'field-list')->viewData(['groups' => [['title' => null, 'rows' => $rows]]])])];
    }

    /** @return list<Component> */
    private function authorshipNotice(): array
    {
        $authorship = app(BookAuthorship::class);
        $author = $this->plan()->confirmation->confirmed_by;
        if ($authorship->allows($this->novel()->id, $this->author(), $author)) {
            return [];
        }

        return [Callout::make('本书设定由账号「'.$authorship->requiredAccountName($this->novel()->id, $author).'」锁定')->warning()
            ->description('只能由该账号开书。请换用该账号登录，或打开工作台，在「更多」里接管本书。')
            ->actions([Action::make('workbench')->label('打开工作台')->color('gray')->url(NovelResource::getUrl('view', ['record' => $this->getRecord()]))])];
    }

    private function roadmapSection(): Section
    {
        return $this->fields('全书走向', NovelPreparationForm::roadmap($this->plan()->roadmap), '这一部分只读。');
    }

    /** @param  list<array<string, mixed>>  $groups */
    private function fields(string $title, array $groups, ?string $description = null): Section
    {
        return Section::make($title)->compact()->description($description)
            ->schema([View::make(self::VIEWS.'field-list')->viewData(['groups' => $groups])]);
    }

    /** @return list<array{key: string, number: int, label: string, state: string}> */
    private function stepBar(): array
    {
        $reachable = $this->service()->reachable($this->novel());
        $steps = [];
        $number = 0;
        foreach (NovelPreparationService::STEPS as $key => $label) {
            $number++;
            $steps[] = ['key' => $key, 'number' => $number, 'label' => $label,
                'state' => $key === $this->step ? 'current' : (in_array($key, $reachable, true) ? 'open' : 'closed')];
        }

        return $steps;
    }

    /** @return array{back: ?array{label: string, click: string}, actions: list<array{label: string, click: string, primary: bool}>} */
    private function footer(): array
    {
        $go = fn (string $step): string => "goTo('".$step."')";
        $goPart = fn (string $part): string => "goToPart('".$part."')";
        $modal = fn (string $name): string => "mountAction('".$name."')";
        $primary = fn (string $label, string $click): array => ['label' => $label, 'click' => $click, 'primary' => true];
        $save = ['label' => '保存', 'click' => 'save', 'primary' => false];
        $back = fn (string $click): array => ['label' => '上一步', 'click' => $click];
        $parts = array_keys(NovelPreparationService::PARTS);
        $index = (int) array_search($this->part, $parts, true);
        $hasQuestions = $this->plan() === null && $this->step === 'setting' && $this->service()->questions($this->novel()) !== [];

        return match ($this->mode()) {
            'progress', 'revising' => ['back' => null, 'actions' => []],
            'proposal' => ['back' => ['label' => '放弃修改稿', 'click' => $modal('discardRevision')], 'actions' => [$primary('采纳修改稿', 'adoptRevision')]],
            'questions' => ['back' => null, 'actions' => [$primary('下一步：审定设定', $go('setting'))]],
            'setting' => [
                'back' => $index > 0 ? $back($goPart($parts[$index - 1])) : ($hasQuestions ? $back($go('questions')) : null),
                'actions' => [$save, isset($parts[$index + 1])
                    ? $primary('下一步：'.NovelPreparationService::PARTS[$parts[$index + 1]][0], $goPart($parts[$index + 1]))
                    : $primary('锁定设定并生成全书大纲', $modal('lock'))],
            ],
            'master' => ['back' => null, 'actions' => [$save, $primary('审定分卷并生成开头章纲', $modal('startChapters'))]],
            'chapters' => ['back' => null, 'actions' => [$primary('下一步：确认开书', $go('launch'))]],
            'launch' => ['back' => $back($go('chapters')), 'actions' => [$primary('确认开书', 'launch')]],
            default => ['back' => null, 'actions' => [$primary('回到当前步骤', 'backToCurrent')]],
        };
    }

    /** 已生成的章纲按单元分组，显示当前生效的内容。
     * @return list<array{title: ?string, goal: ?string, chapters: list<array<string, mixed>>}>
     */
    private function units(): array
    {
        $chapters = NovelOutlineChapter::query()->where('outline_plan_id', $this->plan()->id)->orderBy('chapter_number')->get();
        $revisions = app(OutlineRevisions::class);
        $latest = OutlineChapterRevision::query()->whereIn('outline_chapter_id', $chapters->pluck('id'))->orderBy('id')->get()->keyBy('outline_chapter_id');
        $arcs = array_merge([], ...array_map(fn (array $volume): array => $volume['arcs'] ?? [], $this->volumes()));
        $units = [];
        foreach ($chapters as $chapter) {
            $revision = $latest->get($chapter->id);
            $content = $revision === null ? $revisions->original($chapter) : $revisions->content($revision);
            $arc = collect($arcs)->first(fn (array $arc): bool => $chapter->chapter_number >= $arc['start'] && $chapter->chapter_number <= $arc['end']);
            $key = $arc['start'] ?? 0;
            $units[$key] ??= ['title' => $arc === null ? null : $arc['title'].'（第'.$arc['start'].'～'.$arc['end'].'章）', 'goal' => $arc['goal'] ?? null, 'chapters' => []];
            $payoff = $chapter->rhythm['payoff'] ?? null;
            $units[$key]['chapters'][] = [
                'id' => $chapter->id, 'number' => $chapter->chapter_number, 'title' => $chapter->title, 'revised' => $revision !== null,
                'summary' => $content['summary'], 'objective' => $content['objective'], 'conflict' => $content['conflict'], 'hook' => $content['hook'],
                'hook_type' => OutlineRhythm::HOOK_TYPES[$chapter->rhythm['hook_type'] ?? ''] ?? null,
                'payoff' => $payoff !== null && $payoff['type'] !== OutlineRhythm::NONE ? (OutlineRhythm::SIZES[$payoff['size']] ?? '').'·'.$payoff['type'].'：'.$payoff['description'] : null,
                'points' => array_map(fn (array $point): array => [...$point, 'type' => NovelPreparationForm::CHANGE_TYPES[$point['change_type']] ?? $point['change_type']], array_values($content['progression_points'])),
            ];
        }

        return array_values($units);
    }

    /** @param  array<string, mixed>  $arguments */
    private function chapter(array $arguments): NovelOutlineChapter
    {
        return NovelOutlineChapter::query()->where('outline_plan_id', $this->plan()?->id ?? 0)->findOrFail((int) ($arguments['id'] ?? 0));
    }

    /** @return array<string, mixed> */
    private function effective(NovelOutlineChapter $chapter): array
    {
        $revisions = app(OutlineRevisions::class);
        $latest = $revisions->latest($chapter->id);
        $content = $latest === null ? $revisions->original($chapter) : $revisions->content($latest);

        return [...$content, 'progression_points' => array_values($content['progression_points'])];
    }

    /** @param  Closure(int): mixed  $operation */
    private function settleRevision(string $failure, string $success, Closure $operation): void
    {
        if ($this->revisionId === null) {
            return;
        }
        if ($this->attempt($failure, fn () => $operation($this->revisionId))) {
            Notification::make()->success()->title($success)->send();
        }
        $this->enterCurrent();
        $this->js('window.scrollTo({ top: 0 })');
    }

    /** 审定设定页上的 AI 修改入口：上一轮的结果和历次意见。
     * @return array{notice: ?array{failed: bool, title: string, detail: string}, undoable: bool, history: list<array{label: string, feedback: string, detail: string}>}
     */
    private function revisionPanel(): array
    {
        $last = $this->revision();
        $notice = match ($last?->status) {
            'failed' => ['failed' => true, 'title' => '修改稿没有生成', 'detail' => rtrim((string) $last->error, '。').'。设定没有改动。'
                .($last->outcome_unknown ? '这次可能已经计费，可以先点右上角「费用明细」核对。' : '').'点「让 AI 修改」可以再试一次。'],
            'unchanged' => ['failed' => false, 'title' => 'AI 这次没有改动设定', 'detail' => (filled($last->summary) ? rtrim($last->summary, '。').'。' : '').'点「让 AI 修改」可以换个说法或放开更多部分。'],
            default => null,
        };

        return ['notice' => $notice, 'undoable' => $last !== null && $this->revisions()->undoable($this->novel()) !== null,
            'history' => $last === null ? [] : $this->revisions()->history($this->novel())->map(fn (SettingRevision $revision): array => [
                'label' => (SettingRevision::LABELS[$revision->status] ?? $revision->status).' · '.$revision->created_at->format('m-d H:i'),
                'feedback' => $revision->feedback, 'detail' => (string) ($revision->error ?? $revision->summary),
            ])->all()];
    }

    private function revision(): ?SettingRevision
    {
        return $this->resolvedRevision ??= $this->revisions()->latest($this->novel());
    }

    private function revisions(): SettingRevisionService
    {
        return app(SettingRevisionService::class);
    }

    /** @return list<Component> */
    private function unknownFields(): array
    {
        return $this->service()->resultUnknown($this->novel()) ? [NovelPreparationForm::unknownConfirmation()] : [];
    }

    private function briefing(string ...$lines): HtmlString
    {
        return new HtmlString(implode('', array_map(fn (string $line): string => '<p style="margin:0 0 .5rem;text-align:start">'.e($line).'</p>', $lines)));
    }

    /** @return list<array<string, mixed>> */
    private function volumes(): array
    {
        return $this->service()->structure($this->novel())?->structure ?? [];
    }

    private function plan(): ?NovelOutlinePlan
    {
        if (! $this->planResolved) {
            $this->resolvedPlan = $this->service()->plan($this->novel());
            $this->planResolved = true;
        }

        return $this->resolvedPlan;
    }

    /** @return array<string, mixed> */
    private function progress(): array
    {
        return $this->resolvedProgress ??= $this->service()->progress($this->novel());
    }

    private function forget(): void
    {
        $this->novel()->refresh();
        $this->planResolved = false;
        $this->resolvedPlan = null;
        $this->resolvedProgress = null;
        $this->resolvedRevision = null;
    }

    private function service(): NovelPreparationService
    {
        return app(NovelPreparationService::class);
    }

    private function novel(): Novel
    {
        /** @var Novel */
        return $this->getRecord();
    }

    private function author(): User
    {
        return Filament::auth()->user();
    }
}
