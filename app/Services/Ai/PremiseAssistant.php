<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\App;

/** 把一两句创意整理成可写入建书页的原始创意。费用不挂在小说上。 */
final class PremiseAssistant
{
    public const OPEN = '【原始创意】';

    public const CLOSE = '【原始创意结束】';

    /** 写入创建页的整理稿最长字数。 */
    public const DRAFT_LIMIT = 8000;

    /** 复用文本调用，模型选择与生产助手相同。 */
    public function __construct(private AiTextGenerationService $texts, private ProductionAssistant $assistant) {}

    /** 当前账号记下的整理稿。没有或是空白时为空。 */
    public static function storedDraft(): ?string
    {
        $draft = session(self::draftSessionKey());
        if (! is_string($draft)) {
            return null;
        }
        $draft = trim($draft);

        return $draft === '' ? null : $draft;
    }

    /** 每个账号一份待写入的整理稿。 */
    public static function draftSessionKey(): string
    {
        return 'premise-draft.'.auth()->id();
    }

    /** 记下整理创意的对话是为哪一份引导建书草稿开的。 */
    public static function ownerSessionKey(): string
    {
        return 'premise-assistant-owner.'.auth()->id();
    }

    /** 从助手回复里取出标记之间的最终稿。问答轮没有标记，不当成整理稿。 */
    public static function extract(string $message): string
    {
        $pattern = '/'.preg_quote(self::OPEN, '/').'\s*(.*?)\s*'.preg_quote(self::CLOSE, '/').'/su';
        if (preg_match_all($pattern, $message, $matches) === false || ($matches[1] ?? []) === []) {
            return '';
        }

        return trim((string) $matches[1][array_key_last($matches[1])]);
    }

    /** 组装当次提示，供调用和测试核对同一份内容。
     * @param  list<array{role: string, text: string}>  $history
     */
    public function compose(string $idea, array $history): string
    {
        $lines = ['已有对话：'];
        foreach ($this->history($history) as $message) {
            $lines[] = ($message['role'] === 'user' ? '作者：' : '助手：').$message['text'];
        }
        $lines[] = '作者：'.trim($idea);
        $lines[] = '若还有没确认的问题，只列出这些问题，不要输出原始创意全文。全部确认后，才给出带标记的最终稿。';

        return implode("\n", $lines);
    }

    /** 返回这一轮的完整回复。费用单独记账，不占任何一本书的预算。
     * @param  list<array{role: string, text: string}>  $history
     */
    public function reply(string $idea, array $history, ?string $chosen = null): string
    {
        $model = $this->assistant->resolve($chosen);
        if ($model === null) {
            throw new AiGenerationException('请先在「模型供应商」保存可用密钥。', 'missing_credentials');
        }
        $log = $this->texts->generate($this->compose($idea, $history), App::runningUnitTests() ? 'fake' : 'real', $model, null, promptVersion: 'premise-assistant-v2', options: TextRequestOptions::premiseAssistant());
        $text = trim((string) $log->response_text);
        if ($text === '') {
            throw new AiGenerationException('助手没有返回内容。', 'empty_response');
        }

        return $text;
    }

    /** 问答要留住前面的问题和回答。助手上一份最终稿可以比作者的短句长。
     * @param  list<array{role: string, text: string}>  $history
     * @return list<array{role: string, text: string}>
     */
    private function history(array $history): array
    {
        $messages = [];
        foreach (array_slice($history, -24) as $message) {
            if (! is_array($message) || ! in_array($message['role'] ?? null, ['user', 'assistant'], true) || ! is_string($message['text'] ?? null)) {
                continue;
            }
            $text = trim($message['text']);
            if ($text === '') {
                continue;
            }
            $messages[] = ['role' => $message['role'], 'text' => mb_substr($text, 0, $message['role'] === 'assistant' ? 4000 : 2000)];
        }

        return $messages;
    }
}
