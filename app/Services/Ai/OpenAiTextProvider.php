<?php

namespace App\Services\Ai;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\AiManager;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Throwable;

/** 使用官方 Laravel AI SDK 调用 OpenAI；不自行拼装或重发模型请求。 */
final class OpenAiTextProvider implements TextProvider
{
    /** 显式注入 SDK 管理器与事件总线，使离线测试可使用同一条程序路径。 */
    public function __construct(private AiManager $manager, private Dispatcher $events) {}

    /** 校验固定路由并执行一次请求，SDK 默认的缺失用量零值不得当作真实计量。 */
    public function generate(string $prompt, string $model, ?TextRequestOptions $options = null): TextGenerationResult
    {
        $options ??= TextRequestOptions::probe();
        $key = trim((string) config('ai.providers.openai.key'));
        if ($key === '' || in_array($key, ['sk-...', 'your-api-key', 'your_openai_api_key'], true)) {
            throw new AiGenerationException('请先在后台“模型供应商”页面填写有效的 OpenAI 密钥；尚未发送请求。', 'missing_credentials');
        }
        if (rtrim((string) config('ai.providers.openai.url'), '/') !== 'https://api.openai.com/v1') {
            throw new AiGenerationException('A03 仅允许已批准的 OpenAI 官方地址。', 'invalid_endpoint');
        }
        if (config('ai.providers.openai.driver') !== 'openai') {
            throw new AiGenerationException('A03 要求使用 SDK 的 OpenAI 驱动。', 'invalid_driver');
        }

        try {
            $this->manager->textProvider('openai')->useTextGateway(new SingleAttemptOpenAiGateway($this->events));
            $agent = match (true) {
                $options->settingRevision !== null => new SettingRevisionAgent($options),
                $options->settingDecision => new SettingDecisionAgent($options),
                $options->formalRevisionPurpose !== null => new FormalRevisionAgent($options),
                $options->submissionPurpose !== null => new SubmissionAgent($options),
                $options->chapterStep !== null => new ChapterGenerationAgent($options),
                $options->storySummary !== null => new StorySummaryAgent($options),
                $options->volumeReview !== null => new VolumeReviewAgent($options),
                $options->volumeDetail !== null => new VolumeDetailAgent($options),
                $options->masterOutline !== null => new MasterOutlineAgent($options),
                $options->outlineRange !== null => new OutlineGenerationAgent($options),
                $options->structuredSetting => new SettingGenerationAgent($options),
                $options->productionAssistant => new ProductionAssistantAgent,
                $options->premiseAssistant => new PremiseAssistantAgent,
                $options->guidedField => new GuidedFieldDraftAgent,
                $options->styleSamples => new StyleSamplesAgent,
                default => new TextGenerationAgent,
            };
            $response = $agent->prompt($prompt, provider: 'openai', model: $model, timeout: $options->timeoutSeconds);
        } catch (Throwable $exception) {
            // 不透传供应商消息或请求异常链，其中可能包含密钥和认证请求头。
            $requestException = $this->requestException($exception);
            $http = $requestException?->response;
            $status = $http?->status();
            $unknown = $exception instanceof ProviderConnectionException || $exception instanceof ConnectionException || $status === null || $status === 408 || $status >= 500;
            // 结果未知时留一条脱敏日志（异常类型与去掉密钥的消息），便于区分网络断连和本地组装请求时的异常。
            if ($unknown) {
                Log::warning('OpenAI 请求结果未知', ['exception' => $exception::class, 'status' => $status, 'model' => $model,
                    'message' => mb_substr(preg_replace(['/sk-[A-Za-z0-9_\-]{8,}/', '/Bearer\s+\S+/i'], ['sk-***', 'Bearer ***'], $exception->getMessage()), 0, 300)]);
            }
            $data = $http?->json();
            $evidence = new TextGenerationResult('', null, null, null,
                ['input_tokens' => null, 'output_tokens' => null, 'cache_read_tokens' => null, 'cache_write_tokens' => null, 'reasoning_tokens' => null],
                $http?->header('x-request-id') ?: null,
                is_array($data) ? $this->sanitize($data, $key) : null);
            throw new AiGenerationException(
                $unknown ? '供应商请求结果无法确认，已停止且不会自动重发。' : '供应商明确拒绝请求，HTTP '.$status.'；已停止且不会自动重试。',
                $status !== null ? 'http_'.$status : 'provider_connection',
                $unknown ? 'unknown' : 'failed',
                $evidence,
            );
        }

        $raw = $response->raw?->json();
        $raw = is_array($raw) ? $this->sanitize($raw, $key) : null;
        $rawUsage = is_array($raw['usage'] ?? null) ? $raw['usage'] : [];
        $usage = [];
        foreach (['input_tokens' => 'input_tokens', 'output_tokens' => 'output_tokens', 'cache_read_tokens' => 'input_tokens_details.cached_tokens', 'cache_write_tokens' => 'input_tokens_details.cache_write_tokens', 'reasoning_tokens' => 'output_tokens_details.reasoning_tokens'] as $name => $path) {
            $value = data_get($rawUsage, $path);
            $usage[$name] = is_int($value) ? $value : null;
        }
        $result = new TextGenerationResult(
            text: $this->sanitize(['text' => $response->text], $key)['text'],
            structured: $options->isStructured() ? $response->structured : null,
            provider: filled($response->meta->provider) ? $response->meta->provider : null,
            model: filled($response->meta->model) ? $response->meta->model : null,
            usage: $usage,
            providerRequestId: $response->raw?->header('x-request-id') ?: null,
            rawResponse: $raw,
        );
        // 输出达到上限被截断（含推理消耗）单独归类，调用方可复用截断前已完整写出的内容，不当作供应商失败。
        if ($raw !== null && data_get($raw, 'incomplete_details.reason') === 'max_output_tokens') {
            throw new AiGenerationException('输出达到Token上限被截断（推理占用'.($usage['reasoning_tokens'] ?? '未知').'个Token），已保留响应。', 'output_truncated', 'failed', $result);
        }
        if (trim($result->text) === '' || ($raw !== null && ($raw['status'] ?? null) !== 'completed')) {
            throw new AiGenerationException('供应商未返回完整有效文本，已保留响应。', 'invalid_response', 'failed', $result);
        }

        return $result;
    }

    /** 从 SDK 包装异常中定位 HTTP 结果，仅提取状态与安全证据。 */
    private function requestException(Throwable $exception): ?RequestException
    {
        do {
            if ($exception instanceof RequestException) {
                return $exception;
            }
            $exception = $exception->getPrevious();
        } while ($exception !== null);

        return null;
    }

    /** 递归移除响应中可能回显的密钥，不保存任何请求或响应认证头。
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function sanitize(array $data, string $key): array
    {
        foreach ($data as $name => $value) {
            if (is_array($value)) {
                $data[$name] = $this->sanitize($value, $key);
            } elseif (is_string($value)) {
                $data[$name] = preg_replace('/Bearer\s+\S+|sk-[A-Za-z0-9_.-]+/i', '[已脱敏]', str_replace($key, '[已脱敏]', $value));
            }
        }

        return $data;
    }
}
