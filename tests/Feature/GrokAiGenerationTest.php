<?php

namespace Tests\Feature;

use App\Models\CostLog;
use App\Services\Ai\AiGenerationException;
use App\Services\Ai\AiTextGenerationService;
use App\Services\Ai\ModelProfiles;
use App\Services\Ai\TextRequestOptions;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 通过 SDK 真实 HTTP 组装路径离线验证 Grok 路由、低推理与失败时不发送请求。 */
class GrokAiGenerationTest extends TestCase
{
    use DatabaseMigrations;

    /** 测试只迁移应用表，禁止触碰真实专库。
     * @return array<string, mixed>
     */
    protected function migrateFreshUsing(): array
    {
        return ['--path' => ['database/migrations', 'database/settings']];
    }

    /** 假凭据与禁止外网策略确保任何测试都不产生模型费用。 */
    protected function setUp(): void
    {
        parent::setUp();
        config(['ai.providers.xai.key' => 'xai-grok-test-secret', 'ai.providers.xai.url' => 'https://api.x.ai/v1', 'ai.providers.xai.driver' => 'xai']);
        Http::preventStrayRequests();
    }

    /** 清理确认仍在内存库。 */
    protected function tearDown(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        parent::tearDown();
    }

    /** 返回 Responses 协议样本。推理 Token 含在 output_tokens 内。
     * @return array<string, mixed>
     */
    private function response(?string $content = null): array
    {
        $content ??= json_encode(B02SettingTest::setting(), JSON_UNESCAPED_UNICODE);

        return ['id' => 'resp-grok', 'object' => 'response', 'model' => 'grok-4.7',
            'status' => 'completed',
            'output' => [['id' => 'msg-grok', 'type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => $content]]]],
            'usage' => ['input_tokens' => 40, 'output_tokens' => 12, 'output_tokens_details' => ['reasoning_tokens' => 4], 'input_tokens_details' => ['cached_tokens' => 8]]];
    }

    /** 结构化请求走 xAI Responses，推理固定 low，不保存请求。 */
    public function test_structured_request_uses_low_reasoning_and_records_usage(): void
    {
        Http::fake(['https://api.x.ai/v1/responses' => function (Request $request) {
            $this->assertSame('xai', CostLog::sole()->requested_provider);
            $this->assertSame('pending', CostLog::sole()->status);
            $this->assertSame('grok-4.7', $request['model']);
            $this->assertSame('json_schema', $request['text']['format']['type']);
            $this->assertSame(['effort' => 'low'], $request['reasoning']);
            $this->assertFalse($request['store']);
            $this->assertSame(4096, $request['max_output_tokens']);

            return Http::response($this->response(), 200, ['x-request-id' => 'grok-request']);
        }]);
        $log = app(AiTextGenerationService::class)->generate('测试JSON设定', 'real', 'grok-4.7', options: TextRequestOptions::setting(0.5));
        $this->assertSame('xai', $log->provider);
        $this->assertSame('succeeded', $log->status);
        $this->assertSame(40, $log->input_tokens);
        $this->assertSame(12, $log->output_tokens);
        $this->assertSame(4, $log->reasoning_tokens);
        $this->assertSame(8, $log->cache_read_tokens);
        $this->assertSame('responses', $log->request_parameters['protocol']);
        $this->assertSame(['effort' => 'low'], $log->request_parameters['reasoning']);
        $this->assertFalse($log->request_parameters['store']);
        $this->assertSame('json_schema', $log->request_parameters['output_format']);
        $this->assertSame('b02-xai-setting-v1', $log->route_version);
        $this->assertSame('grok-request', $log->provider_request_id);
        $this->assertSame('xai', ModelProfiles::provider('grok-4.7'));
        $this->assertSame('xai', ModelProfiles::provider('grok-unlisted-9'));
        $this->assertArrayHasKey('grok-4.7', ModelProfiles::options());
        Http::assertSentCount(1);
    }

    /** 没有密钥时不发送请求。 */
    public function test_missing_key_does_not_send(): void
    {
        config(['ai.providers.xai.key' => '']);
        $this->assertArrayNotHasKey('grok-4.7', ModelProfiles::options());
        $this->assertStringContainsString('尚未配置密钥', ModelProfiles::options('grok-4.7')['grok-4.7']);
        try {
            app(AiTextGenerationService::class)->generate('测试', 'real', 'grok-4.7');
            $this->fail('缺少密钥仍发出了请求');
        } catch (AiGenerationException $exception) {
            $this->assertSame('missing_credentials', $exception->category);
            $this->assertStringContainsString('Grok 密钥', $exception->getMessage());
        }
        Http::assertNothingSent();
    }

    /** 非官方地址不发送请求。 */
    public function test_unofficial_url_does_not_send(): void
    {
        config(['ai.providers.xai.url' => 'https://proxy.invalid/v1']);
        $this->assertArrayNotHasKey('grok-4.7', ModelProfiles::options());
        try {
            app(AiTextGenerationService::class)->generate('测试', 'real', 'grok-4.7');
            $this->fail('非官方地址仍发出了请求');
        } catch (AiGenerationException $exception) {
            $this->assertSame('invalid_endpoint', $exception->category);
        }
        Http::assertNothingSent();
    }
}
