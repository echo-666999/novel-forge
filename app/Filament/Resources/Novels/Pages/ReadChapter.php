<?php

namespace App\Filament\Resources\Novels\Pages;

use App\Filament\Resources\Novels\NovelResource;
use App\Models\Chapter;
use App\Models\ChapterReadingScore;
use App\Models\ChapterVersion;
use App\Services\Pipeline\BodyVersionDiff;
use App\Services\Pipeline\FormalBodyEdit;
use App\Services\Pipeline\ReadingQuality;
use App\Services\Pipeline\ReadingRecordService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View as ViewComponent;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use UnitEnum;

/** 按书及不可变版本隔离的阅读页。阅读反馈不替代全文核对或正式提交。 */
class ReadChapter extends Page
{
    use InteractsWithRecord;

    /** 所属小说资源。 */
    protected static string $resource = NovelResource::class;

    /** 单本小说子导航中的名称。 */
    protected static ?string $navigationLabel = '阅读器';

    /** 子导航排序。 */
    protected static ?int $navigationSort = 10;

    /** 子导航分组。 */
    protected static string|UnitEnum|null $navigationGroup = '正文';

    /** 阅读页标题。 */
    protected static ?string $title = '阅读器';

    /** URL确定的章号不可在请求中伪造。 */
    #[Locked]
    public int $chapterNumber = 1;

    /** 指定历史版本；空值默认正式版本，其次当前候选。 */
    #[Locked]
    public ?int $versionId = null;

    /** 对照版本只能由服务端校验后的动作设置。 */
    #[Locked]
    public ?int $compareVersionId = null;

    /** 阅读字体大小仅限服务端枚举。 */
    public int $fontSize = 20;

    /** 验证小说、章节及版本必须属于同一来源。 */
    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        abort_unless(NovelResource::canView($this->getRecord()), 403);
        $this->chapterNumber = max(1, request()->integer('chapter', 1));
        $this->versionId = request()->has('version') ? request()->integer('version') : null;
        $this->version();
    }

    /** 读取指定章，不因编号缺失悄悄切换到其他章。 */
    public function chapter(): ?Chapter
    {
        return Chapter::where('novel_id', $this->getRecord()->id)->where('number', $this->chapterNumber)->first();
    }

    /** 显式历史版本必须属于本章；自动选择优先正式稿。 */
    public function version(): ?ChapterVersion
    {
        $chapter = $this->chapter();
        $id = $this->versionId ?? $chapter?->formal_version_id ?? $chapter?->current_candidate_version_id;
        if ($id === null) {
            return null;
        }

        return ChapterVersion::where('chapter_id', $chapter?->id)->findOrFail($id);
    }

    /** 正文按段落排版：每段首行缩进，先转义，不渲染作者或模型 HTML。字号由调用方自己决定。 */
    public static function prose(?string $body): HtmlString
    {
        $paragraphs = collect(preg_split('/\R/u', $body ?? ''))
            ->filter(fn (string $paragraph): bool => trim($paragraph) !== '')
            ->map(fn (string $paragraph): string => '<p style="margin:0 0 .9em;text-indent:2em">'.e(trim($paragraph)).'</p>')
            ->implode('');

        return new HtmlString($paragraphs);
    }

    /** 正文按段落排版并自动转义；来源、版本与字数压成标题下一排标签，历史记录不暴露其他账号私有阅读备注。 */
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(fn (): string => $this->chapter() === null ? '第'.$this->chapterNumber.'章' : (new Chapter(['number' => $this->chapterNumber, 'title' => $this->version()?->title ?? $this->chapter()->title]))->numberedTitle())
                ->schema([
                    Flex::make([
                        TextEntry::make('source_kind')->hiddenLabel()->badge()->grow(false)
                            ->state(fn (): ?string => $this->version() === null ? null : ($this->chapter()->formal_version_id === $this->version()->id ? '正式版本' : '候选 / 历史版本'))
                            ->color(fn (string $state): string => $state === '正式版本' ? 'success' : 'warning'),
                        TextEntry::make('source_version')->hiddenLabel()->badge()->grow(false)->color('gray')->state(fn (): ?string => $this->version()?->displayVersion()),
                        TextEntry::make('source_characters')->hiddenLabel()->badge()->grow(false)->color('gray')->state(fn (): ?string => $this->version() === null ? null : number_format($this->version()->character_count).' 字'),
                        TextEntry::make('manually_edited')->hiddenLabel()->badge()->grow(false)->color('info')->state('已编辑')
                            ->visible(fn (): bool => $this->formalOnScreen() && $this->version()?->manually_edited === true),
                    ])->extraAttributes(['style' => 'flex-wrap: wrap']),
                    TextEntry::make('body')->hiddenLabel()->state(fn (): ?string => $this->version()?->body)->placeholder('本章尚无正文，请先在工作台生成候选。')
                        ->formatStateUsing(fn (?string $state): HtmlString => self::prose($state))
                        ->extraAttributes(fn (): array => ['style' => 'max-width:42em;margin:1rem auto 0;overflow-wrap:anywhere;line-height:1.9;font-size:'.(in_array($this->fontSize, [16, 20, 24, 28], true) ? $this->fontSize : 20).'px']),
                    ViewComponent::make('filament.resources.novels.partials.reader-pager')->viewData(fn (): array => [
                        'previousUrl' => $this->adjacentChapterExists(-1) ? $this->readingUrl($this->chapterNumber - 1) : null,
                        'nextUrl' => $this->adjacentChapterExists(1) ? $this->readingUrl($this->chapterNumber + 1) : null,
                    ]),
                ]),
            Section::make('正文区段对照')->compact()->description('旧版为选择的对照版本，新版为当前阅读版本；未变化的段落默认折叠。')->visible(fn (): bool => $this->compareVersionId !== null)->schema([
                ViewComponent::make('filament.resources.novels.partials.body-diff')->viewData(function (): array {
                    if ($this->compareVersionId === null || $this->version() === null) {
                        return ['diff' => BodyVersionDiff::paragraphs('', ''), 'oldLabel' => '', 'newLabel' => ''];
                    }
                    $old = ChapterVersion::where('chapter_id', $this->chapter()?->id)->findOrFail($this->compareVersionId);

                    return ['diff' => BodyVersionDiff::paragraphs($old->body, $this->version()->body), 'oldLabel' => '记录 #'.$old->id, 'newLabel' => '当前阅读 #'.$this->version()->id];
                }),
            ]),
            Section::make(fn (): string => '我的原文问题（'.count($this->issues()).'）')->compact()->collapsible()->visible(fn (): bool => $this->issues() !== [])->schema([
                RepeatableEntry::make('issues')->hiddenLabel()->state(fn (): array => $this->issues())->schema([
                    TextEntry::make('note')->hiddenLabel()->weight('bold'),
                    TextEntry::make('quote')->hiddenLabel()->color('gray')->extraAttributes(['style' => 'border-left:3px solid rgba(127,127,127,.35);padding-left:.75rem;white-space:pre-line']),
                    TextEntry::make('created_at')->hiddenLabel()->color('gray')->size('sm'),
                ]),
            ]),
        ]);
    }

    /** 当前账号在此版本记录的原文问题，只读本人记录。
     * @return list<array<string, mixed>>
     */
    private function issues(): array
    {
        return DB::table('reading_records')->where(['actor_id' => Filament::auth()->id(), 'version_id' => $this->version()?->id, 'kind' => 'issue'])->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();
    }

    /** 相邻章、字体、版本和阅读证据动作均不触发模型请求。 */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('previous')->label('上一章')->visible(fn (): bool => $this->adjacentChapterExists(-1))->url(fn (): string => $this->readingUrl($this->chapterNumber - 1)),
            Action::make('next')->label('下一章')->visible(fn (): bool => $this->adjacentChapterExists(1))->url(fn (): string => $this->readingUrl($this->chapterNumber + 1)),
            // 阅读反馈：原文问题与本章打分合在一处，两项都选填、至少填一项；打分与模型评分并列显示在章节正文页，用来校准。
            Action::make('feedback')->label('记录阅读反馈')->visible(fn (): bool => $this->version() !== null)
                ->modalDescription('原文问题和本章打分都可以只填一项。打分只用来校准模型评分，不影响生成和提交；同一版本再次打分会覆盖自己上一次的分数。')
                ->fillForm(fn (): array => ['scores' => ChapterReadingScore::where('version_id', $this->version()?->id)->where('user_id', Filament::auth()->id())->first()?->scores ?? []])
                ->schema([
                    Section::make('原文问题')->compact()->schema([
                        Textarea::make('quote')->label('原文摘录')->helperText('支持多处摘录，请用空行分隔，每处内部须连续；不含章名。复制产生的空格和换行不影响匹配，文字与标点须一致。')->maxLength(5000),
                        Textarea::make('note')->label('问题说明')->maxLength(2000),
                    ]),
                    Section::make('本章打分（1–5分，3分及格）')->compact()->collapsible()->columns(3)->schema(array_map(fn (string $key, array $item): Select => Select::make('scores.'.$key)->label($item[0])->helperText($item[1])
                        ->options(array_combine(range(1, 5), range(1, 5)))->native(false), array_keys(ReadingQuality::DIMENSIONS), ReadingQuality::DIMENSIONS)),
                ])->action(function (array $data, Schema $schema): void {
                    $saved = [];
                    try {
                        $saved = $this->saveFeedback($data);
                    } catch (ValidationException $error) {
                        // 服务层使用业务字段名；映射到当前弹窗路径，确保失败可见且保留输入供修改。
                        Notification::make()->danger()->title('阅读反馈未保存')->body(implode('；', $error->validator->errors()->all()))->send();
                        $messages = [];
                        foreach ($error->errors() as $field => $errors) {
                            $messages[$schema->getStatePath().'.'.$field] = $errors;
                        }
                        throw ValidationException::withMessages($messages);
                    }
                    Notification::make()->success()->title('已保存'.implode('和', $saved))->send();
                }),
            Action::make('editBody')->label('编辑正文')->visible(fn (): bool => $this->formalOnScreen())
                ->modalHeading('编辑正式正文')->modalDescription('保存后直接替换这一章已经正式提交的正文。可以反复保存，每次都覆盖上一次。')
                ->modalSubmitActionLabel('保存并替换')->modalWidth('4xl')
                ->fillForm(fn (): array => ['body' => $this->version()?->body ?? ''])
                ->schema([
                    Textarea::make('body')->label('正文')->required()->rows(18)->helperText('这里改的是已经正式提交的正文，不另存一版，也不会重新生成。'),
                ])->action(function (array $data, Schema $schema): void {
                    $version = $this->version();
                    abort_if($version === null, 404);
                    try {
                        app(FormalBodyEdit::class)->replace($version, (string) ($data['body'] ?? ''));
                    } catch (InvalidArgumentException $error) {
                        Notification::make()->danger()->title('正文未保存')->body($error->getMessage())->send();
                        throw ValidationException::withMessages([$schema->getStatePath().'.body' => $error->getMessage()]);
                    }
                    Notification::make()->success()->title('已替换正式正文')->send();
                }),
            ActionGroup::make([
                Action::make('versions')->label('选择版本')->schema([Select::make('version')->label('版本')->options(fn (): array => ChapterVersion::where('chapter_id', $this->chapter()?->id)->orderByDesc('version')->get()->mapWithKeys(fn (ChapterVersion $version): array => [$version->id => $version->displayVersion()])->all())->required()])->action(function (array $data): void {
                    $this->redirect(NovelResource::getUrl('reader', ['record' => $this->getRecord(), 'chapter' => $this->chapterNumber, 'version' => $data['version']]));
                }),
                Action::make('compare')->label('对照历史版本')->visible(fn (): bool => $this->version() !== null)->schema([
                    Select::make('version')->label('旧版 / 对照版本')->options(fn (): array => ChapterVersion::where('chapter_id', $this->chapter()?->id)->orderByDesc('version')->get()->mapWithKeys(fn (ChapterVersion $version): array => [$version->id => $version->displayVersion()])->all())->required(),
                ])->action(function (array $data): void {
                    $this->compareVersionId = ChapterVersion::where('chapter_id', $this->chapter()?->id)->findOrFail((int) $data['version'])->id;
                }),
                Action::make('font')->label('阅读字号')->schema([Select::make('size')->label('字号')->options([16 => '16px', 20 => '20px', 24 => '24px', 28 => '28px'])->default(20)->required()])->action(function (array $data): void {
                    $this->fontSize = (int) $data['size'];
                }),
            ])->label('版本与字号')->icon('heroicon-m-adjustments-horizontal')->button()->color('gray'),
            ActionGroup::make([
                Action::make('workbench')->label('正文与提交工作台')->url(fn (): string => NovelResource::getUrl('content', ['record' => $this->getRecord(), 'chapter' => $this->chapterNumber])),
                Action::make('directory')->label('章节目录')->url(fn (): string => NovelResource::getUrl('chapters', ['record' => $this->getRecord()])),
            ])->label('前往')->icon('heroicon-m-arrow-top-right-on-square')->button()->color('gray'),
        ];
    }

    /** 当前屏幕上的是本章已经正式提交、并且处在连续正式章里的那一版。 */
    private function formalOnScreen(): bool
    {
        $chapter = $this->chapter();
        $version = $this->version();

        return $chapter !== null && $version !== null
            && $chapter->formal_version_id === $version->id
            && $chapter->number <= $this->getRecord()->chapters_done;
    }

    /** 构造本书阅读链接，章节切换不沿用旧章版本编号。 */
    private function readingUrl(int $number): string
    {
        return NovelResource::getUrl('reader', ['record' => $this->getRecord(), 'chapter' => $number]);
    }

    /** 本书是否还有指定偏移的相邻章。 */
    private function adjacentChapterExists(int $offset): bool
    {
        return $this->getRecord()->chapters()->where('number', $this->chapterNumber + $offset)->exists();
    }

    /** 保存阅读反馈：填了原文问题就记问题（摘录与说明都要有），填了打分就要六项都填；两项都没填时报错。
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private function saveFeedback(array $data): array
    {
        $version = $this->version();
        abort_if($version === null, 404);
        $hasIssue = filled($data['quote'] ?? null) || filled($data['note'] ?? null);
        $scores = array_filter((array) ($data['scores'] ?? []), 'filled');
        if (! $hasIssue && $scores === []) {
            throw ValidationException::withMessages(['note' => '请至少填写原文问题或本章打分中的一项。']);
        }
        if ($scores !== [] && count($scores) !== count(ReadingQuality::DIMENSIONS)) {
            throw ValidationException::withMessages(['scores' => '打分要六项都填。']);
        }
        if ($hasIssue && (! filled($data['quote'] ?? null) || ! filled($data['note'] ?? null))) {
            throw ValidationException::withMessages([filled($data['quote'] ?? null) ? 'note' : 'quote' => '原文问题要同时填写原文摘录和问题说明。']);
        }
        $saved = [];
        if ($hasIssue) {
            app(ReadingRecordService::class)->record($this->getRecord()->id, $version->id, Filament::auth()->user(), 'issue', $data['quote'], $data['note']);
            $saved[] = '原文问题';
        }
        if ($scores !== []) {
            ChapterReadingScore::updateOrCreate(['version_id' => $version->id, 'user_id' => Filament::auth()->id()],
                ['chapter_id' => $version->chapter_id, 'scores' => array_map('intval', $scores)]);
            $saved[] = '本章打分';
        }

        return $saved;
    }
}
