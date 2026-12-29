<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\App;

/** 用当前页的生产状态回答操作者的问题。调用仍走统一文本入口，测试环境不访问供应商。 */
final class ProductionAssistant
{
    /** 复用已有的文本调用和页面状态。 */
    public function __construct(private AiTextGenerationService $texts, private ProductionAssistantContext $context, private ProviderCredentials $credentials) {}

    /** 组装当次提示，供调用和测试核对同一份内容。
     * @param  list<array{role: string, text: string}>  $history
     * @return array{prompt: string, novel_id: ?int}
     */
    public function compose(string $question, array $history, string $pageUrl): array
    {
        $captured = $this->context->capture($pageUrl);
        $lines = ['当前页面：'.$captured['page'], '生产状态：', $captured['snapshot'], '', '已有对话：'];
        foreach ($this->history($history) as $message) {
            $lines[] = ($message['role'] === 'user' ? '操作者：' : '助手：').$message['text'];
        }
        $lines[] = '操作者：'.trim($question);
        $lines[] = '请只回答这一次。';

        return ['prompt' => implode("\n", $lines), 'novel_id' => $captured['novel_id']];
    }

    /** 返回助手的回答。费用单独记账，不占这本书的预算，结果未知时也不挡住正文。
     * @param  list<array{role: string, text: string}>  $history
     */
    public function reply(string $question, array $history, string $pageUrl, ?string $chosen = null): string
    {
        $model = $this->resolve($chosen);
        if ($model === null) {
            throw new AiGenerationException('请先在「模型供应商」保存可用密钥。', 'missing_credentials');
        }
        $composed = $this->compose($question, $history, $pageUrl);
        $log = $this->texts->generate($composed['prompt'], App::runningUnitTests() ? 'fake' : 'real', $model, null, promptVersion: 'assistant-v1', options: TextRequestOptions::productionAssistant());
        $text = trim((string) $log->response_text);
        if ($text === '') {
            throw new AiGenerationException('助手没有返回内容。', 'empty_response');
        }

        return $text;
    }

    /** 有选定模型时必须当前可用；没选时回到默认模型。 */
    public function resolve(?string $chosen = null): ?string
    {
        $chosen = trim((string) $chosen);
        if ($chosen === '') {
            return $this->model();
        }
        if (! $this->accepts($chosen)) {
            throw new AiGenerationException('请选择可用的助手模型。', 'invalid_model');
        }

        return $chosen;
    }

    /** 已配置 Grok 时用 grok-4.7；否则用任一已配置密钥的可选模型。测试固定走离线模型。 */
    public function model(): ?string
    {
        if (App::runningUnitTests()) {
            return 'gpt-4.1-mini';
        }
        if ($this->credentials->ready('xai')) {
            return 'grok-4.7';
        }
        $model = array_key_first(ModelProfiles::options());

        return is_string($model) && $model !== '' ? $model : null;
    }

    /** 侧栏可选模型：只列出已配置密钥的模型；当前值不在其中时仍保留。
     * @return array<string, string>
     */
    public function options(?string $current = null): array
    {
        $options = ModelProfiles::options($current);
        if (App::runningUnitTests() && ! isset($options['gpt-4.1-mini'])) {
            $options = ['gpt-4.1-mini' => ModelProfiles::profile('gpt-4.1-mini')['label'].'（gpt-4.1-mini）', ...$options];
        }

        return $options;
    }

    /** 这个模型现在能不能给助手用。测试里的默认离线模型始终可用。 */
    public function accepts(string $model): bool
    {
        $model = trim($model);
        if ($model === '') {
            return false;
        }
        if (array_key_exists($model, ModelProfiles::options())) {
            return true;
        }

        return App::runningUnitTests() && $model === 'gpt-4.1-mini';
    }

    /** 只保留最近几轮，避免一次提问带上整段历史。
     * @param  list<array{role: string, text: string}>  $history
     * @return list<array{role: string, text: string}>
     */
    private function history(array $history): array
    {
        $messages = [];
        foreach (array_slice($history, -8) as $message) {
            if (! is_array($message) || ! in_array($message['role'] ?? null, ['user', 'assistant'], true) || ! is_string($message['text'] ?? null)) {
                continue;
            }
            $text = trim($message['text']);
            if ($text === '') {
                continue;
            }
            $messages[] = ['role' => $message['role'], 'text' => mb_substr($text, 0, 2000)];
        }

        return $messages;
    }
}
