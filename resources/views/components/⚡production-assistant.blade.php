<?php

use App\Services\Ai\AiGenerationException;
use App\Services\Ai\ProductionAssistant as ProductionAssistantService;
use App\Services\Ai\ProductionAssistantContext;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Component;

new class extends Component
{
    public string $draft = '';

    public string $pageUrl = '';

    /** @var list<array{role: string, text: string}> */
    public array $messages = [];

    /** 恢复这个账号最近的对话。 */
    public function mount(): void
    {
        abort_unless(auth()->check(), 403);
        $this->messages = $this->storedMessages();
    }

    /** 按当前页面地址提问。地址只用来读取这本书的状态。 */
    public function ask(string $pageUrl): void
    {
        abort_unless(auth()->check(), 403);
        $question = trim($this->draft);
        if ($question === '') {
            $this->addError('draft', '先写一下卡住的现象。');

            return;
        }
        if (mb_strlen($question) > 2000) {
            $this->addError('draft', '问题请写在 2000 字以内。');

            return;
        }
        if (RateLimiter::tooManyAttempts($this->rateKey(), 20)) {
            $this->messages[] = ['role' => 'assistant', 'text' => '提问太密，请稍后再试。'];
            $this->remember();

            return;
        }
        RateLimiter::hit($this->rateKey(), 60);
        $history = $this->messages;
        $this->messages[] = ['role' => 'user', 'text' => $question];
        $this->draft = '';
        $this->pageUrl = $pageUrl;
        try {
            $answer = app(ProductionAssistantService::class)->reply($question, $history, $pageUrl);
        } catch (AiGenerationException $exception) {
            $answer = $exception->getMessage();
        } catch (\Throwable) {
            $answer = '这次没有得到回答，请再试一次。';
        }
        $this->messages[] = ['role' => 'assistant', 'text' => $answer];
        $this->remember();
    }

    /** 清掉当前对话。 */
    public function clear(): void
    {
        $this->messages = [];
        $this->draft = '';
        $this->resetErrorBag();
        session()->forget($this->sessionKey());
    }

    /** 侧栏里显示的当前页。还没打开时不把空地址说成未识别。 */
    public function headline(): string
    {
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

    /** 每个账号一份对话。 */
    private function sessionKey(): string
    {
        return 'production-assistant.'.auth()->id();
    }

    /** 每个账号单独限流。 */
    private function rateKey(): string
    {
        return 'production-assistant:'.auth()->id();
    }
};
?>

<div x-data x-on:open-modal.window="if ($event.detail?.id === 'production-assistant') { $wire.set('pageUrl', window.location.pathname + window.location.search) }">
    <style>
        .nf-assistant-log { display: flex; flex-direction: column; gap: 0.75rem; max-height: min(60vh, 36rem); overflow: auto; }
        .nf-assistant-msg { border-radius: 0.75rem; padding: 0.75rem 0.9rem; white-space: pre-wrap; line-height: 1.65; font-size: 0.875rem; }
        .nf-assistant-msg-user { margin-left: 2.5rem; background: var(--primary-50, #e5f3f6); }
        .nf-assistant-msg-assistant { margin-right: 2.5rem; background: var(--gray-100, #eceff4); }
        .dark .nf-assistant-msg-user { background: color-mix(in srgb, var(--primary-400, #88c0d0) 22%, transparent); }
        .dark .nf-assistant-msg-assistant { background: var(--gray-800, #3b4252); }
        .nf-assistant-form { display: flex; flex-direction: column; gap: 0.75rem; width: 100%; }
        .nf-assistant-actions { display: flex; justify-content: space-between; gap: 0.75rem; }
        .nf-assistant-input { width: 100%; min-height: 5.5rem; resize: vertical; }
        .nf-assistant-error { color: var(--danger-600, #bf616a); font-size: 0.875rem; }
        .nf-assistant-empty { color: var(--gray-500, #4c566a); font-size: 0.875rem; line-height: 1.6; }
    </style>

    <x-filament::modal
        id="production-assistant"
        slide-over
        width="xl"
        heading="AI助手"
        description="根据当前页面说明生产卡在哪里、下一步打开哪一页。不会改书，也不会重发请求。"
        icon="heroicon-o-sparkles"
        :click-through="true"
        sticky-footer
    >
        <p class="nf-assistant-empty">{{ $this->headline() }}</p>

        @if ($messages === [])
            <p class="nf-assistant-empty">直接问「这一步为什么停了」，或写下页面上看到的报错。</p>
        @else
            <div class="nf-assistant-log">
                @foreach ($messages as $turn)
                    <div @class(['nf-assistant-msg', 'nf-assistant-msg-user' => $turn['role'] === 'user', 'nf-assistant-msg-assistant' => $turn['role'] !== 'user'])>{{ $turn['text'] }}</div>
                @endforeach
            </div>
        @endif

        <x-slot name="footer">
            <form class="nf-assistant-form" x-on:submit.prevent="$wire.ask(window.location.pathname + window.location.search)">
                <x-filament::input.wrapper>
                    <textarea wire:model="draft" rows="3" class="fi-input nf-assistant-input" placeholder="例如：这一步为什么停了？" maxlength="2000"></textarea>
                </x-filament::input.wrapper>
                @error('draft')
                    <p class="nf-assistant-error">{{ $message }}</p>
                @enderror
                <div class="nf-assistant-actions">
                    <x-filament::button color="gray" type="button" wire:click="clear">新对话</x-filament::button>
                    <x-filament::button type="submit" wire:loading.attr="disabled" wire:target="ask">
                        <span wire:loading.remove wire:target="ask">发送</span>
                        <span wire:loading wire:target="ask">正在看状态…</span>
                    </x-filament::button>
                </div>
            </form>
        </x-slot>
    </x-filament::modal>
</div>
