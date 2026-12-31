<?php

namespace App\Filament\Resources\Novels\Pages;

use App\Filament\Resources\Novels\NovelResource;
use App\Filament\Resources\Novels\Schemas\GuidedNovelForm;
use App\Models\NovelDraft;
use App\Models\StoryPreset;
use App\Services\Ai\AiGenerationException;
use App\Services\Ai\GuidedFieldDraft;
use App\Services\Ai\ModelProfiles;
use App\Services\Ai\PremiseAssistant;
use App\Services\Pipeline\GuidedPremise;
use App\Services\Pipeline\NovelCreationResult;
use App\Services\Pipeline\NovelPreparationService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Exceptions\Halt;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

/** 引导建书：分步填写并自动存草稿，最后预览原始创意并确认生成设定，之后进入筹备页。 */
class GuidedCreateNovel extends CreateNovel
{
    protected static ?string $title = '引导建书';

    protected static ?string $breadcrumb = '引导建书';

    /** 草稿里保存的字段。 */
    private const DRAFT_FIELDS = ['guide', 'title', 'genre', 'genre_pack', 'story_elements', 'era_preset', 'premise_raw', 'creative_brief',
        'style_preset', 'style_intensity', 'style_layers', 'style_boosts', 'target_chapters', 'expected_words', 'chapter_length_policy',
        'budget_amount', 'budget_currency', 'automatic_model', 'stage_models'];

    /** 单份草稿的大小上限，防止异常输入写进库。 */
    private const DRAFT_BYTES = 500000;

    #[Locked]
    public ?int $draftId = null;

    /** 当前步骤键；浏览器里点回前面的步骤时也会更新。 */
    public string $step = 'idea';

    /** 最近一次按填写内容拼出的原始创意。 */
    #[Locked]
    public string $composedPremise = '';

    /** 这一次填写的固定编号：同一页的并发保存只建一份草稿，也用来区分助手里的对话。 */
    #[Locked]
    public string $assistantKey = '';

    private bool $needsSave = false;

    private bool $creationRefused = false;

    public function mount(): void
    {
        CreateRecord::mount();
        $this->assistantKey = (string) Str::uuid();
        if (request()->has('draft')) {
            $draft = NovelDraft::query()->ownedBy(Filament::auth()->id())->findOrFail(request()->integer('draft'));
            $this->draftId = $draft->id;
            $this->assistantKey = $draft->client_key ?? 'draft-'.$draft->id;
            $this->composedPremise = (string) $draft->composed_premise;
            $this->form->fill($this->restored((array) $draft->answers));
            $this->step = in_array($draft->step, $this->visibleSteps(), true) ? $draft->step : 'idea';
            $this->syncPremise();

            return;
        }
        $premise = PremiseAssistant::storedDraft();
        if ($premise !== null) {
            $this->data['guide']['mode'] = GuidedPremise::PASTE;
            $this->data['guide']['pasted'] = $premise;
            $this->data['premise_raw'] = $premise;
            $this->composedPremise = $premise;
        }
    }

    #[Unexposed]
    public function form(Schema $schema): Schema
    {
        return parent::form($schema)->live(debounce: 800);
    }

    #[Unexposed]
    public function getWizardComponent(): Component
    {
        return parent::getWizardComponent()
            ->startOnStep(fn (): int => $this->getStartStep())
            ->extraAttributes(['class' => 'nf-guide'])
            ->extraAlpineAttributes(['x-effect' => "if (step && step.split('guide-')[1] !== \$wire.step) { \$wire.\$set('step', step.split('guide-')[1], false) }"]);
    }

    #[Unexposed]
    public function getFooter(): ?View
    {
        return view('filament.resources.novels.partials.guide-steps');
    }

    /** @return list<Step> */
    #[Unexposed]
    public function getSteps(): array
    {
        return GuidedNovelForm::steps($this);
    }

    #[Unexposed]
    public function getStartStep(): int
    {
        $index = array_search($this->step, $this->visibleSteps(), true);

        return $index === false ? 1 : $index + 1;
    }

    #[Unexposed]
    public function getSubheading(): string
    {
        return $this->draftId === null
            ? '填写后自动保存草稿。点「开始生成设定」之前不会生成小说。'
            : '草稿已自动保存，可以随时离开，之后在小说书架点「继续填写」。';
    }

    /** @return array<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('saveDraft')->label('保存草稿')->color('gray')->icon('heroicon-m-bookmark')->action('saveDraft'),
            Action::make('quickCreate')->label('快速创建')->color('gray')->url(NovelResource::getUrl('create')),
        ];
    }

    /** 去掉快捷键，避免顺手按保存就启动付费生成。 */
    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()->label('开始生成设定')->keyBindings(null);
    }

    protected function getCancelFormAction(): Action
    {
        return Action::make('cancel')->label('返回书架')->color('gray')->url(NovelResource::getUrl('index'));
    }

    #[Unexposed]
    public function updated(string $property): void
    {
        if ($property === 'step' || $property === 'data' || str_starts_with($property, 'data.')) {
            $this->needsSave = true;
        }
    }

    /** 等联动字段都更新完再同步预览并存草稿。 */
    #[Unexposed]
    public function rendering(): void
    {
        if (! $this->needsSave || $this->isCreating) {
            return;
        }
        $this->needsSave = false;
        $this->syncPremise();
        $this->persist();
    }

    /** 通过当前步骤的校验后记下下一步。 */
    #[Unexposed]
    public function advanceFrom(string $step): void
    {
        $steps = $this->visibleSteps();
        $index = array_search($step, $steps, true);
        if ($index !== false && isset($steps[$index + 1])) {
            $this->step = $steps[$index + 1];
        }
        $this->syncPremise();
        $this->persist();
    }

    public function saveDraft(): void
    {
        $this->syncPremise();
        if ($this->persist()) {
            Notification::make()->success()->title('草稿已保存')->send();
        } elseif ($this->draftId === null && blank($this->data['title'] ?? null) && GuidedPremise::compose((array) $this->data) === '') {
            Notification::make()->warning()->title('草稿还没保存')->body('先写下书名或创意。')->send();
        } elseif ($this->draftId !== null && ! NovelDraft::query()->ownedBy(Filament::auth()->id())->whereKey($this->draftId)->exists()) {
            Notification::make()->warning()->title('草稿未保存')->body('这份草稿已经用来建书或已被删除。')->send();
        }
    }

    /** 按已填内容起草一个输入框，并写回这一项。框里已有的文字会被替换。 */
    public function generateField(string $field): void
    {
        $path = GuidedFieldDraft::path($field);
        if ($path === null) {
            Notification::make()->danger()->title('没有生成')->body('没有这一项可以生成。')->send();

            return;
        }
        $rateKey = 'guided-field-draft.'.Filament::auth()->id();
        if (RateLimiter::tooManyAttempts($rateKey, 20)) {
            Notification::make()->warning()->title('没有生成')->body('生成得太频繁，请稍后再试。')->send();

            return;
        }
        try {
            $text = app(GuidedFieldDraft::class)->draft($field, (array) $this->data);
        } catch (ValidationException $exception) {
            Notification::make()->warning()->title('没有生成')->body(collect($exception->errors())->flatten()->implode(' '))->send();

            return;
        } catch (AiGenerationException $exception) {
            Notification::make()->danger()->title('没有生成')->body($exception->getMessage())->send();

            return;
        }
        RateLimiter::hit($rateKey, 60);
        data_set($this->data, $path, $text);
        $this->syncPremise();
        $this->persist();
        Notification::make()->success()->title('已填入「'.GuidedFieldDraft::FIELDS[$field][0].'」')->body('可以继续修改。这次调用已记入费用。')->send();
    }

    /** 交给助手带入已填内容，助手切到「整理创意」后自己打开侧栏，由作者决定是否发送。 */
    public function openPremiseAssistant(): void
    {
        $this->syncPremise();
        $this->persist();
        $content = GuidedPremise::forAssistant((array) $this->data, (string) ($this->data['premise_raw'] ?? ''));
        if (mb_strlen($content) > GuidedPremise::ASSISTANT_LIMIT) {
            $content = mb_substr($content, 0, GuidedPremise::ASSISTANT_LIMIT);
            Notification::make()->warning()->title('只带入了前 2000 字')->body('助手一次最多接收 2000 字，其余内容请在对话里补充。')->send();
        }
        $this->dispatch('open-premise-assistant', content: $content, owner: $this->assistantKey);
    }

    /** 助手整理稿写进预览，之后改前面的回答也不会覆盖它。 */
    #[On('premise-draft-accepted')]
    public function applyPremiseDraft(string $premise): void
    {
        $premise = trim($premise);
        if ($premise === '') {
            return;
        }
        session()->forget(PremiseAssistant::draftSessionKey());
        $data = (array) $this->data;
        if (GuidedPremise::isPasted($data) || blank(data_get($data, 'guide.idea'))) {
            $this->data['guide']['mode'] = GuidedPremise::PASTE;
            $this->data['guide']['pasted'] = $premise;
            if (in_array($this->step, GuidedNovelForm::SPLIT_STEPS, true)) {
                $this->step = 'idea';
            }
            $this->recomposePremise();

            return;
        }
        $this->composedPremise = GuidedPremise::compose($data);
        $this->data['premise_raw'] = $premise;
        $this->persist();
        Notification::make()->info()->title('整理稿已放进原始创意预览')->body('在最后一步「生成设定」里查看和修改。')->send();
    }

    #[Unexposed]
    public function recomposePremise(): void
    {
        $this->composedPremise = GuidedPremise::compose((array) $this->data);
        $this->data['premise_raw'] = $this->composedPremise;
        $this->persist();
    }

    #[Unexposed]
    public function premiseWasEdited(): bool
    {
        $current = self::normalized($this->data['premise_raw'] ?? '');

        return $current !== '' && $current !== self::normalized($this->composedPremise);
    }

    #[Unexposed]
    public function premiseIsStale(): bool
    {
        return $this->premiseWasEdited() && self::normalized(GuidedPremise::compose((array) $this->data)) !== self::normalized($this->composedPremise);
    }

    #[Unexposed]
    public function premiseHint(): string
    {
        $hint = '可以直接修改，开始生成后原样进入设定、大纲和正文。';
        $data = (array) $this->data;
        if (GuidedPremise::isPasted($data) || $this->premiseWasEdited()) {
            return $hint;
        }
        $left = array_diff_key(GuidedPremise::QUESTIONS, GuidedPremise::answers($data), ['preserved' => true]);
        if (! GuidedPremise::hasAdvantage($data)) {
            unset($left['advantage']);
        }

        return $left === [] ? $hint : $hint.'交给 AI 起草：'.implode('、', array_column($left, 0)).'。';
    }

    /** 前面步骤里的错误在最后一步看不到，提交失败时一并提示。 */
    public function create(bool $another = false): void
    {
        try {
            parent::create($another);
        } catch (ValidationException $exception) {
            if (! $this->creationRefused) {
                Notification::make()->danger()->title('还有内容需要补全')->body(collect($exception->errors())->flatten()->unique()->implode(' '))->send();
            }

            throw $exception;
        }
    }

    protected function beforeValidate(): void
    {
        $this->syncPremise();
        $this->persist();
    }

    /** 同一份草稿只建一本书。
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        unset($data['guide'], $data['accept_setting_request']);
        $data['production_mode'] = 'manual';
        $this->draftId ??= $this->pageDraft()?->id;
        if ($this->draftId === null) {
            return $this->createNovel($data);
        }
        $lock = Cache::lock('novel-draft-'.$this->draftId, 60);
        if (! $lock->get()) {
            $this->refuse('这份草稿正在创建小说，请稍候到书架查看。');
        }
        try {
            $draft = NovelDraft::query()->ownedBy(Filament::auth()->id())->find($this->draftId);
            if ($draft === null) {
                $this->refuse('这份草稿已经用来建书或已被删除，请回书架查看。');
            }
            $novel = $this->createNovel($data);
            $draft->delete();

            return $novel;
        } finally {
            $lock->release();
        }
    }

    /** 服务端拒绝的字段可能在前面的步骤，同时用通知说明。
     * @param  array<string, mixed>  $data
     */
    private function createNovel(array $data): Model
    {
        try {
            return parent::handleRecordCreation($data);
        } catch (ValidationException $exception) {
            $errors = [];
            foreach ($exception->errors() as $field => $messages) {
                $errors[str_starts_with($field, 'data.') ? $field : 'data.'.$field] = $messages;
            }
            $this->creationRefused = true;
            Notification::make()->danger()->title('小说未创建')->body(collect($errors)->flatten()->implode(' '))->send();

            throw ValidationException::withMessages($errors);
        }
    }

    protected function startCreation(array $data, ?string $model): NovelCreationResult
    {
        return app(NovelPreparationService::class)->begin($data, Filament::auth()->user(), [
            'answers' => array_intersect_key((array) $this->data, array_flip(self::DRAFT_FIELDS)), 'composed_premise' => $this->composedPremise,
        ], $model);
    }

    protected function getCreatedNotification(): ?Notification
    {
        return $this->startupConfirmed
            ? Notification::make()->success()->title('已开始生成设定')->body('这本书现在是「筹备中」，确认开书后才开始写正文。')
            : Notification::make()->warning()->title('筹备已保存，生成任务投递未确认')->body('请在筹备页查看状态，不必重新填写。');
    }

    protected function getRedirectUrl(): string
    {
        return NovelResource::getUrl('prepare', ['record' => $this->record]);
    }

    private function refuse(string $message): never
    {
        Notification::make()->danger()->title('小说未创建')->body($message)->send();

        throw new Halt;
    }

    /** 作者没改过预览时跟着前面的填写更新。 */
    private function syncPremise(): void
    {
        if ($this->premiseWasEdited()) {
            return;
        }
        $this->composedPremise = GuidedPremise::compose((array) $this->data);
        $this->data['premise_raw'] = $this->composedPremise;
    }

    /** 有书名或创意后才建草稿，只打开页面不会留下空草稿。 */
    private function persist(): bool
    {
        $answers = array_intersect_key((array) $this->data, array_flip(self::DRAFT_FIELDS));
        $title = is_string($answers['title'] ?? null) ? trim($answers['title']) : '';
        if ($this->draftId === null && $title === '' && GuidedPremise::compose($answers) === '') {
            return false;
        }
        if (strlen((string) json_encode($answers)) > self::DRAFT_BYTES) {
            Notification::make()->danger()->title('草稿未保存')->body('填写的内容太长，请删减一些。')->send();

            return false;
        }
        $values = ['title' => $title === '' ? null : mb_substr($title, 0, 255), 'answers' => $answers, 'composed_premise' => $this->composedPremise,
            'step' => in_array($this->step, $this->visibleSteps(), true) ? $this->step : 'idea'];
        if ($this->draftId !== null) {
            $draft = NovelDraft::query()->ownedBy(Filament::auth()->id())->find($this->draftId);
            if ($draft === null) {
                return false;
            }
            $draft->update($values);

            return true;
        }
        $draft = NovelDraft::query()->firstOrCreate(['client_key' => $this->assistantKey, 'user_id' => Filament::auth()->id()], $values);
        if (! $draft->wasRecentlyCreated) {
            $draft->update($values);
        }
        $this->draftId = $draft->id;
        $this->js('history.replaceState(history.state, "", '.Js::from(NovelResource::getUrl('guide', ['draft' => $this->draftId])).')');

        return true;
    }

    /** 同一页的另一个请求刚建好的草稿。 */
    private function pageDraft(): ?NovelDraft
    {
        return NovelDraft::query()->ownedBy(Filament::auth()->id())->where('client_key', $this->assistantKey)->first();
    }

    /** 在默认值上盖回草稿；已经停用的预设和模型不再带回。
     * @param  array<string, mixed>  $answers
     * @return array<string, mixed>
     */
    private function restored(array $answers): array
    {
        $data = (array) $this->data;
        foreach (array_intersect_key($answers, array_flip(self::DRAFT_FIELDS)) as $key => $value) {
            $data[$key] = is_array($value) && is_array($data[$key] ?? null) && ! array_is_list($data[$key]) ? [...$data[$key], ...$value] : $value;
        }
        $genres = StoryPreset::options('genre');
        $styles = StoryPreset::options('style');
        $models = ModelProfiles::options();
        $keep = fn (mixed $value, array $options): ?string => is_string($value) && array_key_exists($value, $options) ? $value : null;
        $data['genre_pack'] = $keep($data['genre_pack'] ?? null, $genres);
        $data['era_preset'] = $keep($data['era_preset'] ?? null, StoryPreset::options('era'));
        $data['style_preset'] = $keep($data['style_preset'] ?? null, $styles) ?? ($this->data['style_preset'] ?? null);
        $data['automatic_model'] = $keep($data['automatic_model'] ?? null, $models);
        $data['story_elements'] = array_values(array_filter((array) ($data['story_elements'] ?? []), fn (mixed $key): bool => $keep($key, $genres) !== null));
        $data['style_layers'] = array_values(array_filter((array) ($data['style_layers'] ?? []), fn (mixed $key): bool => $keep($key, $styles) !== null));
        $data['stage_models'] = array_map(fn (mixed $model): ?string => $keep($model, $models), (array) ($data['stage_models'] ?? []));

        return $data;
    }

    /** @return list<string> */
    private function visibleSteps(): array
    {
        return GuidedNovelForm::visibleSteps(GuidedPremise::isPasted((array) $this->data));
    }

    private static function normalized(mixed $text): string
    {
        return is_string($text) ? trim(str_replace("\r\n", "\n", $text)) : '';
    }
}
