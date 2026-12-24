<?php

namespace App\Filament\Resources\Novels\Pages;

use App\Filament\Resources\Novels\NovelResource;
use App\Models\ChapterGenerationRun;
use App\Models\ChapterVersion;
use App\Services\Pipeline\ContentQualityContract;
use App\Services\Pipeline\ContentReadingAudit;
use App\Services\Pipeline\ContentSchema;
use App\Services\Pipeline\FormalBodyEdit;
use App\Services\Pipeline\ManualEditIssues;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Pages\Concerns\HasUnsavedDataChangesAlert;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Locked;

/** 正式正文编辑页：沿用人工编辑的标题和正文控件，保存后原位覆盖已提交章节。 */
class EditFormalChapter extends Page
{
    use HasUnsavedDataChangesAlert;
    use InteractsWithRecord;

    /** 所属小说资源。 */
    protected static string $resource = NovelResource::class;

    /** 不进入子导航，从阅读器进入。 */
    protected static bool $shouldRegisterNavigation = false;

    /** 页面标题。 */
    protected static ?string $title = '编辑正式正文';

    /** 与人工编辑页共用同一套正文编辑外观。 */
    protected string $view = 'filament.pages.edit-formal-chapter';

    /** 未保存就离开页面时提醒。 */
    protected function hasUnsavedDataChangesAlert(): bool
    {
        return true;
    }

    /** 编辑字段。 */
    public array $data = [];

    /** 当前章号不接受客户端修改。 */
    #[Locked]
    public int $chapterNumber = 1;

    /** 正在编辑的正式版本由服务器确定。 */
    #[Locked]
    public ?int $versionId = null;

    /** 保存结果和不可编辑原因。 */
    public string $message = '';

    /** 只打开本章已经正式提交、并且计入连续正式章的版本。 */
    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        abort_unless(NovelResource::canView($this->getRecord()), 403);
        $this->chapterNumber = max(1, request()->integer('chapter', 1));
        $chapter = $this->getRecord()->chapters()->where('number', $this->chapterNumber)->first();
        $version = $chapter?->formal_version_id === null ? null : ChapterVersion::where('chapter_id', $chapter->id)->find($chapter->formal_version_id);
        if ($chapter === null || $version === null || $chapter->number > $this->getRecord()->chapters_done) {
            $this->message = '本章还没有已经正式提交的正文，请先回阅读器或正文工作台。';

            return;
        }
        $this->versionId = $version->id;
        $this->form->fill(['title' => $version->title, 'body' => EditChapterDraft::displayBody($version->body)]);
        $this->message = '这里改的是已经正式提交的标题和正文。保存后直接覆盖，不另存一版，也不会重新生成。';
        $this->rememberData();
    }

    /** 标题和正文与人工编辑页同一套控件；正文按段缩进显示。 */
    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            TextInput::make('title')->label('标题')->required()->maxLength(255),
            ViewField::make('body')->label('正文')->view('filament.forms.highlight-textarea')->viewData(fn (): array => ['source' => $this->markSource()]),
        ]);
    }

    /** 保存后原位覆盖正式标题和正文，并回到阅读器查看结果。 */
    public function save(): void
    {
        abort_if($this->versionId === null, 403);
        $version = ChapterVersion::findOrFail($this->versionId);
        try {
            app(FormalBodyEdit::class)->replace($version, (string) ($this->data['title'] ?? ''), (string) ($this->data['body'] ?? ''));
        } catch (InvalidArgumentException $error) {
            $this->message = '保存未完成：'.$error->getMessage();
            Notification::make()->danger()->title('正文未保存')->body($error->getMessage())->send();
            $field = str_contains($error->getMessage(), '标题') || str_contains($error->getMessage(), '章名') ? 'title' : 'body';
            throw ValidationException::withMessages(['data.'.$field => $error->getMessage()]);
        }
        Notification::make()->success()->title('已替换正式正文')->send();
        $this->redirect(NovelResource::getUrl('reader', ['record' => $this->getRecord(), 'chapter' => $this->chapterNumber]));
    }

    /** 编辑框需要标记的原文片段：正式版本走到的最后一关，以及当前正文的本地复核线索。
     * @return list<array{kind: string, label: string, quote: string}>
     */
    public function issueMarks(): array
    {
        return $this->markSource()['marks'];
    }

    /** 正式稿的问题来源：该版本的推进检查或提交问题，另加当前正文的本地复核线索。
     *
     * @return array{version: ?int, origin: string, title: string, notice: ?string, issues: list<array<string, mixed>>, marks: list<array{kind: string, label: string, quote: string}>}
     */
    public function markSource(): array
    {
        $version = $this->versionId === null ? null : ChapterVersion::find($this->versionId);
        if ($version === null) {
            return ['version' => null, 'origin' => 'none', 'title' => '', 'notice' => null, 'issues' => [], 'marks' => []];
        }
        $body = EditChapterDraft::storedBody((string) ($this->data['body'] ?? $version->body));
        $best = app(ManualEditIssues::class)->forVersion($version);
        $marks = [];
        foreach ($best['issues'] as $issue) {
            $kind = $best['origin'] === 'check' ? 'check' : ($issue['severity'] === 'blocking' ? 'block' : 'advise');
            foreach ($issue['quotes'] as $quote) {
                $marks[] = $this->mark($kind, $issue['category'].'：'.$issue['reason'], $quote);
            }
        }
        foreach (ContentReadingAudit::inspect($body)['issues'] as $issue) {
            if (($issue['type'] ?? null) === 'repeated_text') {
                $marks[] = $this->mark('repeat', '重复原文', (string) ($issue['evidence'][0]['quote'] ?? ''));
            } else {
                foreach ($issue['evidence'] ?? [] as $item) {
                    $marks[] = $this->mark('timeline', '可能的时序倒退', (string) ($item['quote'] ?? ''));
                }
            }
        }
        $unique = [];
        foreach (array_filter($marks) as $mark) {
            $unique[$mark['kind']."\0".$mark['quote']] ??= $mark;
        }

        return [...$best, 'marks' => array_values($unique)];
    }

    /** 当前正文的本地检查，不调用模型：字数范围、混入写作说明、叙述先转述对白原话、逐字照搬细纲。
     *
     * @return array{count: int, min: ?int, max: ?int, length_ok: bool, problems: list<array{label: string, quote: string}>}|null
     */
    public function localChecks(): ?array
    {
        $version = $this->versionId === null ? null : ChapterVersion::find($this->versionId);
        if ($version === null) {
            return null;
        }
        $run = ChapterGenerationRun::find($version->run_id);
        $snapshot = is_array($run?->snapshot) ? $run->snapshot : [];
        $policy = $snapshot['novel']['chapter_length_policy'] ?? [];
        $body = EditChapterDraft::storedBody((string) ($this->data['body'] ?? $version->body));
        $count = ContentSchema::count($body);
        $min = isset($policy['min_characters']) ? (int) $policy['min_characters'] : null;
        $max = isset($policy['max_characters']) ? (int) $policy['max_characters'] : null;
        $problems = [];
        foreach (ContentQualityContract::issues($body, ['min_characters' => 0, 'max_characters' => PHP_INT_MAX]) as $issue) {
            if ($issue['type'] === 'meta_text') {
                $problems[] = ['label' => 'p'.$issue['paragraph'].' 混入写作说明，须删去', 'quote' => (string) $issue['quotes'][0]];
            }
        }
        foreach (ContentQualityContract::echoedDialogue($body, ContentQualityContract::characterNames($snapshot)) as $issue) {
            $problems[] = ['label' => 'p'.$issue['paragraph'].' 叙述先转述了 p'.$issue['dialogue_paragraph'].' 对白的原话，删去叙述里的转述', 'quote' => (string) $issue['quotes'][0]];
        }
        foreach (ContentQualityContract::planCopies($body, $run?->plan_data) as $issue) {
            $problems[] = ['label' => 'p'.$issue['paragraph'].' 逐字照搬细纲句子，改写为人物言行或自然叙述', 'quote' => (string) $issue['quotes'][0]];
        }

        return ['count' => $count, 'min' => $min, 'max' => $max, 'length_ok' => ($min === null || $count >= $min) && ($max === null || $count <= $max), 'problems' => $problems];
    }

    /** 单条标记；过短的引文不标记。
     * @return array{kind: string, label: string, quote: string}|null
     */
    private function mark(string $kind, string $label, string $quote): ?array
    {
        $quote = trim($quote);

        return mb_strlen($quote) >= 2 ? ['kind' => $kind, 'label' => mb_strimwidth($label, 0, 120, '…'), 'quote' => $quote] : null;
    }

    /** 保存和返回阅读器。 */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('save')->label('保存并替换')->color('primary')
                ->visible(fn (): bool => $this->versionId !== null)
                ->action(fn () => $this->save()),
            Action::make('reader')->label('回阅读器')->color('gray')
                ->url(fn (): string => NovelResource::getUrl('reader', ['record' => $this->getRecord(), 'chapter' => $this->chapterNumber])),
        ];
    }
}
