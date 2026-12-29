<?php

use App\Models\NovelDraft;
use App\Services\Ai\AiGenerationException;
use App\Services\Ai\PremiseAssistant;
use App\Services\Ai\ProductionAssistant as ProductionAssistantService;
use App\Services\Ai\ProductionAssistantContext;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\On;
use Livewire\Component;

new class extends Component
{
    public string $draft = '';

    public string $pageUrl = '';

    /** 生产问题，或整理创意。 */
    public string $mode = 'production';

    /** 生产问题和整理创意共用的助手模型。 */
    public string $model = '';

    /** @var list<array{role: string, text: string}> */
    public array $messages = [];

    /** 恢复这个账号最近的对话、上次打开的功能和上次选的模型。 */
    public function mount(): void
    {
        abort_unless(auth()->check(), 403);
        $this->mode = session($this->modeKey()) === 'premise' ? 'premise' : 'production';
        $this->model = $this->storedModel();
        $this->messages = $this->storedMessages();
    }

    /** 改选模型后立刻记下，下次打开侧栏还用这一项。 */
    public function updatedModel(): void
    {
        abort_unless(auth()->check(), 403);
        $assistant = app(ProductionAssistantService::class);
        if (! $assistant->accepts($this->model)) {
            $this->model = $assistant->model() ?? '';
        }
        session([$this->modelKey() => $this->model]);
    }

    /** 侧栏里可选的助手模型。
     * @return array<string, string>
     */
    public function modelOptions(): array
    {
        return app(ProductionAssistantService::class)->options($this->model !== '' ? $this->model : null);
    }

    /** 在生产问题和整理创意之间切换，两边的对话各自保留。 */
    public function switchMode(string $mode): void
    {
        abort_unless(auth()->check(), 403);
        if (! in_array($mode, ['production', 'premise'], true) || $mode === $this->mode) {
            return;
        }
        $this->remember();
        $this->mode = $mode;
        $this->draft = '';
        $this->resetErrorBag();
        session([$this->modeKey() => $mode]);
        $this->messages = $this->storedMessages();
    }

    /** 引导建书页打开整理创意并带入已填内容，不自动发送。同一份草稿接着上次的对话；别的对话清掉，免得两本书混在一起。
     * 切换完成后才打开侧栏，避免和打开侧栏的请求互相覆盖。
     */
    #[On('open-premise-assistant')]
    public function openForGuide(string $content = '', string $owner = ''): void
    {
        abort_unless(auth()->check(), 403);
        $this->switchMode('premise');
        $this->dispatch('open-modal', id: 'production-assistant');
        $this->resetErrorBag();
        $sameDraft = $owner !== '' && session(PremiseAssistant::ownerSessionKey()) === $owner;
        session([PremiseAssistant::ownerSessionKey() => $owner]);
        if ($sameDraft && $this->messages !== []) {
            return;
        }
        if ($this->messages !== []) {
            $this->clear();
            Notification::make()->info()->title('已为这本书开始新对话')->body('之前的整理创意对话已清掉。')->send();
        }
        $this->draft = mb_substr(trim($content), 0, 2000);
    }

    /** 按当前功能提问。生产问题用页面地址读这本书的状态；整理创意不读书。 */
    public function ask(string $pageUrl): void
    {
        abort_unless(auth()->check(), 403);
        $question = trim($this->draft);
        if ($question === '') {
            $this->addError('draft', $this->mode === 'premise' ? '先写一两句创意。' : '先写一下卡住的现象。');

            return;
        }
        if (mb_strlen($question) > 2000) {
            $this->addError('draft', '请写在 2000 字以内。');

            return;
        }
        if (RateLimiter::tooManyAttempts($this->rateKey(), 20)) {
            $this->messages[] = ['role' => 'assistant', 'text' => '提问太密，请稍后再试。'];
            $this->remember();

            return;
        }
        RateLimiter::hit($this->rateKey(), 60);
        $this->allowAssistantRequestTime();
        $history = $this->messages;
        if ($this->mode === 'premise' && $history === [] && str_contains($pageUrl, '/novels/guide') && preg_match('/[?&]draft=(\d+)/', $pageUrl, $match) === 1) {
            $guideDraft = NovelDraft::query()->ownedBy(auth()->id())->find((int) $match[1]);
            if ($guideDraft !== null) {
                session([PremiseAssistant::ownerSessionKey() => $guideDraft->client_key ?? 'draft-'.$guideDraft->id]);
            }
        }
        $this->messages[] = ['role' => 'user', 'text' => $question];
        $this->draft = '';
        $this->pageUrl = $pageUrl;
        try {
            $answer = $this->mode === 'premise'
                ? app(PremiseAssistant::class)->reply($question, $history, $this->model)
                : app(ProductionAssistantService::class)->reply($question, $history, $pageUrl, $this->model);
        } catch (AiGenerationException $exception) {
            $answer = $exception->getMessage();
        } catch (\Throwable) {
            $answer = '这次没有得到回答，请再试一次。';
        }
        $this->messages[] = ['role' => 'assistant', 'text' => $answer];
        $this->remember();
    }

    /** 把最新一份整理稿记下。创建页会把它填进原始创意。 */
    public function usePremise(): void
    {
        abort_unless(auth()->check(), 403);
        $this->resetErrorBag();
        $premise = $this->currentPremise();
        if ($premise === null) {
            $this->addError('draft', '问题还没确认完，还没有最终创意。');

            return;
        }
        if (mb_strlen($premise) > PremiseAssistant::DRAFT_LIMIT) {
            $this->addError('draft', '整理稿超过 8000 字，请让助手再收短一点。');

            return;
        }
        session([PremiseAssistant::draftSessionKey() => $premise]);
        $this->dispatch('premise-draft-accepted', premise: $premise);
        Notification::make()->success()->title('已写入原始创意')->body('正在创建小说的话，输入框已经换上。否则打开创建页就会带上这份整理稿。')->send();
    }

    /** 清掉当前功能的对话。整理稿仍留着，直到写入后建书成功。 */
    public function clear(): void
    {
        $this->messages = [];
        $this->draft = '';
        $this->resetErrorBag();
        session()->forget($this->sessionKey());
    }

    /** 最新一份可写入创建页的原文。生产问题没有这份稿。 */
    public function currentPremise(): ?string
    {
        if ($this->mode !== 'premise') {
            return null;
        }
        for ($index = count($this->messages) - 1; $index >= 0; $index--) {
            if ($this->messages[$index]['role'] !== 'assistant') {
                continue;
            }
            $text = PremiseAssistant::extract($this->messages[$index]['text']);
            if ($text !== '') {
                return $text;
            }
        }

        return null;
    }

    /** 侧栏里显示的当前功能。生产问题还没打开时不把空地址说成未识别。 */
    public function headline(): string
    {
        if ($this->mode === 'premise') {
            return $this->currentPremise() === null
                ? '先写一两句。不确定的地方先问清楚，全部确认后再给出一份最终创意。'
                : '这是确认后的最终创意。还要改就继续说；满意后写入创建页。';
        }
        if (trim($this->pageUrl) === '') {
            return '打开后会带上当前页面';
        }

        return app(ProductionAssistantContext::class)->headline($this->pageUrl);
    }

    /** 会话里只留下角色和文本。
     * @return list<array{role: string, text: string}>
     */
    private function storedMessages(): array
    {
        $stored = session($this->sessionKey(), []);
        if (! is_array($stored)) {
            return [];
        }
        $messages = [];
        foreach ($stored as $message) {
            if (! is_array($message) || ! in_array($message['role'] ?? null, ['user', 'assistant'], true) || ! is_string($message['text'] ?? null)) {
                continue;
            }
            $messages[] = ['role' => $message['role'], 'text' => $message['text']];
        }

        return array_slice($messages, -40);
    }

    /** 对话保存在当前账号的会话里。 */
    private function remember(): void
    {
        $this->messages = array_slice($this->messages, -40);
        session([$this->sessionKey() => $this->messages]);
    }

    /** 每个账号、每种功能各一份对话。 */
    private function sessionKey(): string
    {
        $prefix = $this->mode === 'premise' ? 'premise-assistant.' : 'production-assistant.';

        return $prefix.auth()->id();
    }

    /** 记住上次打开的是哪一种功能。 */
    private function modeKey(): string
    {
        return 'assistant-mode.'.auth()->id();
    }

    /** 每个账号一份助手模型。 */
    private function modelKey(): string
    {
        return 'assistant-model.'.auth()->id();
    }

    /** 会话里记下的模型；没有或已不可用时回到默认模型。 */
    private function storedModel(): string
    {
        $assistant = app(ProductionAssistantService::class);
        $saved = session($this->modelKey());
        if (is_string($saved) && $assistant->accepts($saved)) {
            return $saved;
        }

        return $assistant->model() ?? '';
    }

    /** 每个账号单独限流。 */
    private function rateKey(): string
    {
        return 'production-assistant:'.auth()->id();
    }

    /** 网页请求默认大约 30 秒就停。助手要等模型，把这次请求放到供应商超时之后。 */
    private function allowAssistantRequestTime(): void
    {
        $limit = (int) ini_get('max_execution_time');
        if ($limit > 0 && $limit < 120) {
            set_time_limit(120);
        }
    }
};
?>

<div x-data x-on:open-modal.window="if ($event.detail?.id === 'production-assistant' && $wire.mode !== 'premise') { $wire.set('pageUrl', window.location.pathname + window.location.search) }">
    <style>
        .nf-assistant-log { display: flex; flex-direction: column; gap: 0.75rem; max-height: min(60vh, 36rem); overflow: auto; }
        .nf-assistant-msg { border-radius: 0.75rem; padding: 0.75rem 0.9rem; white-space: pre-wrap; line-height: 1.65; font-size: 0.875rem; }
        .nf-assistant-msg-user { margin-left: 2.5rem; background: var(--primary-50, #e5f3f6); }
        .nf-assistant-msg-assistant { margin-right: 2.5rem; background: var(--gray-100, #eceff4); }
        .dark .nf-assistant-msg-user { background: color-mix(in srgb, var(--primary-400, #88c0d0) 22%, transparent); }
        .dark .nf-assistant-msg-assistant { background: var(--gray-800, #3b4252); }
        .nf-assistant-form { display: flex; flex-direction: column; gap: 0.75rem; width: 100%; }
        .nf-assistant-actions { display: flex; justify-content: space-between; gap: 0.75rem; }
        .nf-assistant-model { display: flex; flex-direction: column; gap: 0.35rem; }
        .nf-assistant-model label { font-size: 0.875rem; color: var(--gray-600, #4c566a); }
        .nf-assistant-input { width: 100%; min-height: 5.5rem; resize: vertical; }
        .nf-assistant-error { color: var(--danger-600, #bf616a); font-size: 0.875rem; }
        .nf-assistant-empty { color: var(--gray-500, #4c566a); font-size: 0.875rem; line-height: 1.6; }
    </style>

    <x-filament::modal
        id="production-assistant"
        slide-over
        width="xl"
        heading="AI助手"
        description="生产问题，或把一两句创意整理成原始创意。"
        icon="heroicon-o-sparkles"
        :click-through="true"
        sticky-footer
    >
        <div class="nf-assistant-actions">
            <x-filament::button size="sm" :color="$mode === 'production' ? 'primary' : 'gray'" type="button" wire:click="switchMode('production')">生产问题</x-filament::button>
            <x-filament::button size="sm" :color="$mode === 'premise' ? 'primary' : 'gray'" type="button" wire:click="switchMode('premise')">整理创意</x-filament::button>
        </div>

        <p class="nf-assistant-empty">{{ $this->headline() }}</p>

        @if ($messages === [])
            <p class="nf-assistant-empty">{{ $mode === 'premise' ? '一两句话就够，例如：重生回八十年代，摆摊卖卤味养活一家人。不确定的地方助手会先问，全部确认后才给出一份最终创意。' : '直接问「这一步为什么停了」，或写下页面上看到的报错。' }}</p>
        @else
            <div class="nf-assistant-log">
                @foreach ($messages as $turn)
                    <div @class(['nf-assistant-msg', 'nf-assistant-msg-user' => $turn['role'] === 'user', 'nf-assistant-msg-assistant' => $turn['role'] !== 'user'])>{{ $turn['text'] }}</div>
                @endforeach
            </div>
        @endif

        <x-slot name="footer">
            <form class="nf-assistant-form" x-data="{ failed: false }" x-on:submit.prevent="failed = false; $wire.ask(window.location.pathname + window.location.search).catch(() => failed = true)">
                <div class="nf-assistant-model">
                    <label for="nf-assistant-model">助手模型</label>
                    <x-filament::input.wrapper>
                        <x-filament::input.select id="nf-assistant-model" wire:model.live="model">
                            @foreach ($this->modelOptions() as $id => $label)
                                <option value="{{ $id }}">{{ $label }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                    <p class="nf-assistant-empty">生产问题和整理创意都用这个模型。</p>
                </div>
                <x-filament::input.wrapper>
                    <textarea wire:model="draft" rows="3" class="fi-input nf-assistant-input" placeholder="{{ $mode === 'premise' ? '例如：重生回八十年代，摆摊卖卤味。或直接回答上面的问题。' : '例如：这一步为什么停了？' }}" maxlength="2000"></textarea>
                </x-filament::input.wrapper>
                @error('draft')
                    <p class="nf-assistant-error">{{ $message }}</p>
                @enderror
                <p class="nf-assistant-error" x-show="failed" x-cloak>这次没有得到回答，请再试一次。</p>
                <div class="nf-assistant-actions">
                    <x-filament::button color="gray" type="button" wire:click="clear">新对话</x-filament::button>
                    <div class="nf-assistant-actions">
                        @if ($mode === 'premise')
                            <x-filament::button color="gray" type="button" wire:click="usePremise" wire:loading.attr="disabled" wire:target="usePremise">写入原始创意</x-filament::button>
                        @endif
                        <x-filament::button type="submit" wire:loading.attr="disabled" wire:target="ask">
                            <span wire:loading.remove wire:target="ask">发送</span>
                            <span wire:loading wire:target="ask">{{ $mode === 'premise' ? '正在整理…' : '正在看状态…' }}</span>
                        </x-filament::button>
                    </div>
                </div>
            </form>
        </x-slot>
    </x-filament::modal>
</div>
