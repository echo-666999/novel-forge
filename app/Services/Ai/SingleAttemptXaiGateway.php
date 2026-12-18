<?php

namespace App\Services\Ai;

use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Gateway\Xai\XaiGateway;
use Laravel\Ai\Providers\Provider;
use Throwable;

/** 沿用 SDK 的 xAI Responses 接口。Grok 4.7 不能关闭推理，官方默认是 high；这里固定 low，并禁止隐式重试。 */
final class SingleAttemptXaiGateway extends XaiGateway
{
    /** 共享资料前置与推理强度在 SDK 组装之后写入，审计记录使用同一套参数。
     * @param  array<string, mixed>  $body
     * @param  array<mixed>  $tools
     * @param  array<string, mixed>|null  $schema
     * @return array<string, mixed>
     */
    protected function mergeSharedResponsesRequestOptions(array $body, array $tools, ?array $schema, ?TextGenerationOptions $options, Provider $provider): array
    {
        $body = parent::mergeSharedResponsesRequestOptions($body, $tools, $schema, $options, $provider);
        $layout = SharedContextLayout::responsesInput($body['input'] ?? []);
        if ($layout !== null) {
            $body['input'] = $layout;
        }
        $body['reasoning'] = ['effort' => 'low'];
        $body['store'] = false;

        return $body;
    }

    /** 实际协议与参数入审计。推理固定 low：none 会被 Grok 4.7 拒绝，high 会把整章输出预算耗在推理上。
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    public static function modelParameters(array $parameters): array
    {
        return [...$parameters, 'protocol' => 'responses', 'reasoning' => ['effort' => 'low'], 'store' => false,
            'output_format' => isset($parameters['schema_version']) ? 'json_schema' : 'text'];
    }

    /** 收到 Retry-After 也不重发，恢复必须留下新的独立请求记录。 */
    protected function retryAfterSeconds(Throwable $exception): ?int
    {
        return null;
    }
}
