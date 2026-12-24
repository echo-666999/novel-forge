<?php

namespace Tests\Feature;

use App\Enums\NovelStatus;
use App\Filament\Resources\Novels\Pages\ReadChapter;
use App\Filament\Resources\Novels\Pages\ViewChapterContent;
use App\Filament\Resources\Novels\Pages\ViewNovel;
use App\Jobs\AdvanceProductionRunJob;
use App\Jobs\FormalRevisionStepJob;
use App\Jobs\PrepareChapterSubmissionJob;
use App\Jobs\RunChapterStepJob;
use App\Models\ChapterGenerationRun;
use App\Models\ChapterProgressionCheck;
use App\Models\ChapterReadingScore;
use App\Models\ChapterVersion;
use App\Models\CostLog;
use App\Models\NovelAuthorTakeover;
use App\Models\NovelSettingConfirmation;
use App\Models\NovelStage;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\Ai\AiTextGenerationService;
use App\Services\Ai\NovelCostSummary;
use App\Services\Ai\TextRequestOptions;
use App\Services\Pipeline\BookAuthorship;
use App\Services\Pipeline\ChapterCoherence;
use App\Services\Pipeline\ChapterHandoff;
use App\Services\Pipeline\ContentExecutionContract;
use App\Services\Pipeline\ContentExecutionService;
use App\Services\Pipeline\ContentGenerationService;
use App\Services\Pipeline\ContentPromptAudit;
use App\Services\Pipeline\ContentQualityContract;
use App\Services\Pipeline\ContentSchema;
use App\Services\Pipeline\ContentStyleRules;
use App\Services\Pipeline\EmotionPalette;
use App\Services\Pipeline\NovelProgressQuery;
use App\Services\Pipeline\OpeningBrief;
use App\Services\Pipeline\PlanningJson;
use App\Services\Pipeline\ProgressionChecker;
use App\Services\Pipeline\RunControlService;
use App\Services\Pipeline\SocialOrder;
use App\Services\Pipeline\SocialOrderVersions;
use App\Services\Pipeline\StoryProfile;
use App\Services\Pipeline\StoryStructure;
use App\Services\Pipeline\VolumeMilestones;
use App\Settings\GeneralSettings;
use Filament\Facades\Filament;
use Illuminate\Foundation\DevCommands;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Livewire\Livewire;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Unit\SocialOrderTest;

/** 真实应用入口与SDK HTTP夹具覆盖当前正文协议边界，合成正文不冒充文学或真实模型验收。 */
class B04ExecutionTest extends TestCase
{
    use DatabaseMigrations;

    protected int $consumed = 0;

    protected int $checks = 0;

    protected string $scenario = 'pass';

    /** 夹具细纲obstacle中的叙述句，用于模拟正文照搬提纲。 */
    protected const COPIED_PLAN = '守塔人劝她别多管闲事并提醒旧航线的事早就没人在意';

    /** 以钟点起句的章首，用于模拟近章雷同的时间开头。 */
    protected const TIME_OPENING = '上午九点刚过，';

    /** 仅迁移隔离库及设置。 */
    protected function migrateFreshUsing(): array
    {
        return ['--path' => ['database/migrations', 'database/settings']];
    }

    /** 禁止意外网络请求，使用SDK实际载荷核对请求前费用及审计。 */
    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        config(['ai.providers.openai.key' => 'sk-b04-offline', 'ai.providers.openai.url' => 'https://api.openai.com/v1']);
        $this->actingAs(User::factory()->create());
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->fakeFlow();
    }

    /** 只清理已确认的内存库。 */
    protected function tearDown(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        B04ContentTest::clearFixtures();
        parent::tearDown();
    }

    /** 请求数据直接来自已保存快照，模型返回由测试明确控制。 */
    protected function fakeFlow(): void
    {
        Http::fake(['*' => function (Request $request) {
            $log = CostLog::latest('id')->firstOrFail();
            $this->assertSame(0, DB::transactionLevel());
            $this->assertSame('pending', $log->status);
            $audit = $log->request_parameters['prompt_audit'];
            $this->assertSame($audit['user_prompt'], self::requestPrompt($request));
            $this->assertSame($audit['system_prompt'], self::requestSystem($request));
            $this->assertSame($audit['schema_hash'], PlanningJson::hash($request['text']['format']['schema']));
            $this->assertSame(ContentExecutionContract::VERSION, $log->request_parameters['schema_version']);
            $payload = self::promptPayload($audit['user_prompt'], '冻结输入：');
            $step = $log->request_parameters['step'];
            $data = [];
            if ($this->scenario === 'unknown') {
                throw new ConnectionException('隔离超时');
            }
            if ($this->scenario === 'provider') {
                return Http::response(['error' => ['message' => 'offline rejected', 'type' => 'invalid_request_error']], 400);
            }
            if ($step === 'fine') {
                $data = B04ContentTest::fine();
                // 模拟把正文写进细纲：action超出硬上限；once场景在补发时给出节拍式细纲。
                if ($this->scenario === 'long_action' || ($this->scenario === 'long_action_once' && ! isset($payload['retry_instruction']))) {
                    $data['scenes'][1]['action'] = str_repeat('档案员拖延调阅，她逐项比对航线记录。', 20);
                }
                // 模拟章末钩子没排进最后一场：hook_once 在补发时给出合格细纲，hook_always 补发后仍漏。
                if ($this->scenario === 'hook_always' || (in_array($this->scenario, ['hook_once', 'hook_then_bad'], true) && ! isset($payload['retry_instruction']))) {
                    $data['scenes'][2]['action'] = '凭证据追查来信署名';
                }
                // 重排那一次多排了一个场景，不合格。
                if ($this->scenario === 'hook_then_bad' && isset($payload['retry_instruction'])) {
                    $data['scenes'][] = $data['scenes'][2];
                }
                if ($this->scenario === 'no_hook_transition') {
                    unset($data['hook_transition']);
                }
            } elseif ($step === 'draft') {
                $this->assertArrayNotHasKey('available_anchors', $payload);
                $this->assertArrayNotHasKey('last_attempt', $payload);
                $paragraphs = [];
                foreach ($payload['budget']['slots'] as $i => $slot) {
                    // 每个场景一段叙述加一段对白，拼接后各占一行。
                    $items = B04ContentTest::sceneParagraphs(intdiv($payload['budget']['min'] + $payload['budget']['max'], 2), mb_chr(0x4E00 + $i + 16 * NovelStage::findOrFail($log->novel_stage_id)->input['run_id']));
                    if (in_array($this->scenario, ['meta', 'meta_extra', 'meta_buried', 'meta_buried_once', 'meta_unaddressed_once'], true) && $i === 0) {
                        $items[0]['text'] = '此段约350字。'.mb_substr($items[0]['text'], 8);
                    }
                    // 模拟流程记录式正文：没有任何对白，可读性指标越线。
                    if ($this->scenario === 'flat') {
                        $items = [['kind' => 'narration', 'text' => mb_substr($items[0]['text'], 0, -1).str_repeat('甲', ContentSchema::count($items[1]['text'])).'。']];
                    }
                    if ($this->scenario === 'copy' && $i === 0) {
                        $items[0]['text'] = self::COPIED_PLAN.mb_substr($items[0]['text'], mb_strlen(self::COPIED_PLAN));
                    }
                    if ($this->scenario === 'banned' && $i === 0) {
                        $items[0]['text'] = '她指尖一颤。'.mb_substr($items[0]['text'], 6);
                    }
                    if ($this->scenario === 'time_open' && $i === 0) {
                        $items[0]['text'] = self::TIME_OPENING.mb_substr($items[0]['text'], mb_strlen(self::TIME_OPENING));
                    }
                    $paragraphs[$slot] = $items;
                }
                $data = ['title' => '隔离首章候选', 'paragraphs' => array_reverse($paragraphs, true)];
                if ($this->scenario === 'schema') {
                    $data['paragraphs'][array_key_first($paragraphs)] = [['kind' => 'narration', 'text' => '短文']];
                }
            } elseif ($step === 'revise') {
                $id = array_key_first($payload['available_anchors']);
                $text = $payload['available_anchors'][$id]['text'];
                $text = str_replace(['此段约350字。', self::COPIED_PLAN, self::TIME_OPENING], ['核对原档完成调查。', '守塔人摆摆手说那条航线早没人管', '门一推开，'], $text).'修订后取得新证据。';
                $data = ['ranges' => [['start_id' => $id, 'end_id' => $id, 'text' => [['kind' => 'narration', 'text' => $text]], 'reason' => '隔离修复待解决问题', 'addresses' => array_keys($payload['findings'])]]];
                // 模拟模型顺手改写无问题段落：该范围没有问题编号，应被丢弃留档。
                // 模拟修订把对白重新塞回叙述段：替换文本同样受分段规则约束。
                // 补发的修订带有上次格式错误；once场景在补发时给出合格范围。
                if ($this->scenario === 'meta_buried' || ($this->scenario === 'meta_buried_once' && ! isset($payload['retry_instruction']))) {
                    $data['ranges'][0]['text'] = [['kind' => 'narration', 'text' => '她拨回去说：“这不是随手锉的。”母亲问：“那是什么？”'.str_repeat('窗外的雨一直没停，楼道里的声控灯亮了又灭。', 5)]];
                }
                // 首次修订的范围都没有问题编号（被整体丢弃），补发时给出合格范围。
                if ($this->scenario === 'meta_unaddressed_once' && ! isset($payload['retry_instruction'])) {
                    $data['ranges'][0]['addresses'] = [];
                }
                if ($this->scenario === 'meta_extra') {
                    $data['ranges'][] = ['start_id' => array_key_last($payload['available_anchors']), 'end_id' => array_key_last($payload['available_anchors']), 'text' => [['kind' => 'narration', 'text' => '无关改写。']], 'reason' => '顺手润色', 'addresses' => []];
                }
            } else {
                $this->checks++;
                $id = array_key_first($payload['evidence_catalog']);
                $met = ! ($this->scenario === 'insufficient' || ($this->scenario === 'once' && $this->checks === 1));
                $data = ['points' => [['id' => 'chapter-1-point-1', 'met' => $met, 'reason' => '隔离推进判断', 'evidence_ids' => [$id]]],
                    'hook' => ['met' => $met, 'reason' => '隔离钩子判断', 'evidence_ids' => [$id]], 'setting_violations' => [], 'continuity_issues' => [], 'story_tensions' => [],
                    'finding_reviews' => array_map(fn ($finding): array => ['id' => $finding, 'disposition' => $met ? 'resolved' : 'unresolved', 'reason' => '隔离逐项复核', 'evidence_ids' => [$id]], array_keys($payload['findings']))];
                // 请求结构带兑现点检查时附上只记录的结论。
                if (isset($request['text']['format']['schema']['properties']['payoff_review'])) {
                    $data['payoff_review'] = ['delivery' => 'partial', 'reason' => '隔离兑现：写到了但一笔带过', 'evidence_ids' => [$id]];
                }
                // 章内自洽：coherence场景的首次检查报一处对白与场面矛盾，修订后不再报。
                if (isset($request['text']['format']['schema']['properties']['coherence_issues'])) {
                    $data['coherence_issues'] = $this->scenario === 'coherence' && $this->checks === 1
                        ? [['type' => 'said_vs_shown', 'reason' => '对白说她上夜班没回来，她却就在灶房', 'evidence_ids' => [$id]], ['type' => 'unknown', 'reason' => '丢掉', 'evidence_ids' => [$id]]] : [];
                }
                if (isset($request['text']['format']['schema']['properties']['milestone_review'])) {
                    $data['milestone_review'] = ['achievement' => 'partial', 'reason' => '隔离落点：只在旁白里交代了', 'evidence_ids' => [$id, 'p999'], 'extra' => 1];
                }
                // 冻结了章末交接的检查记下故事时间与留下的约定：一条章纲钩子、一条章纲外的约定。
                if (isset($request['text']['format']['schema']['properties']['opening_bridge'])) {
                    $data['opening_bridge'] = ['met' => true, 'reason' => '开头接住了上一章场面', 'evidence_ids' => [$id]];
                }
                if (isset($request['text']['format']['schema']['properties']['handoff'])) {
                    $data['handoff'] = ['story_time' => '第一天傍晚', 'location' => '灯塔', 'open_promises' => [['who' => '守塔人', 'when' => '明早', 'what' => '去档案室', 'planned' => true], ['who' => '工头', 'when' => '明天中午', 'what' => '来港口见面', 'planned' => false]],
                        ...(isset($request['text']['format']['schema']['properties']['handoff']['properties']['gestures']) ? ['gestures' => [['who' => '工头', 'gesture' => '捻茶盖刮浮沫'], ['who' => '', 'gesture' => '丢掉']]] : []),
                        ...(isset($request['text']['format']['schema']['properties']['handoff']['properties']['whereabouts']) ? ['whereabouts' => [['who' => '林澈', 'lives_at' => '灯塔宿舍', 'now_at' => '港口'], ['who' => '工头', 'lives_at' => '', 'now_at' => '丢掉']]] : [])];
                }
                if (isset($request['text']['format']['schema']['properties']['reading_quality'])) {
                    $data['reading_quality'] = ['payoff' => 2, 'emotion' => 4, 'voice' => 3, 'pacing' => 3, 'style_fit' => 4, 'ai_tone' => 9, 'top_fix' => '第3段对峙太快收场，让工头再顶一句'];
                }
                if (isset($request['text']['format']['schema']['properties']['emotions'])) {
                    $data['emotions'] = [['who' => '林澈', 'emotion' => 'anger', 'outward' => true], ['who' => '工头', 'emotion' => 'fear', 'outward' => false]];
                }
                // 前三章带开篇交代清单时逐项给出交代情况：第一项写清，其余一笔带过。
                if (isset($request['text']['format']['schema']['properties']['opening_review'])) {
                    $data['opening_review'] = array_map(fn (int $i): array => ['topic' => '隔离项'.$i, 'coverage' => $i === 0 ? 'covered' : 'brief', 'reason' => $i === 0 ? '隔离交代：前世结局写清楚了' : '只提了一句', 'evidence_ids' => [$id]],
                        range(0, $request['text']['format']['schema']['properties']['opening_review']['minItems'] - 1));
                }
                if ($this->scenario === 'misfiled' && $this->checks === 1) {
                    $data['continuity_issues'] = [
                        ['type' => 'new_hard_fact', 'reason' => '名单明天就公布，后面却还要开会商量名额', 'evidence_ids' => [$id]],
                        ['type' => 'plot_hole', 'reason' => '丢掉', 'evidence_ids' => [$id]],
                    ];
                }
                if ($this->scenario === 'blocked') {
                    $data['setting_violations'] = [['rule_id' => array_key_first($payload['rule_catalog']), 'reason' => '隔离核心冲突', 'evidence_ids' => [$id]]];
                }
                if ($this->scenario === 'evidence') {
                    $data['points'][0]['evidence_ids'] = ['p999'];
                }
                // 裸段号对上当前段就收下，重复和未知编号丢掉；还留着有效引用时检查继续。
                if ($this->scenario === 'bare_evidence') {
                    $data['points'][0]['evidence_ids'] = ['1', $id, $id, 'p999'];
                    $data['hook']['evidence_ids'] = [1];
                    foreach ($data['finding_reviews'] as &$review) {
                        $review['evidence_ids'] = ['1', $id, '14'];
                    }
                    unset($review);
                }
                if ($this->scenario === 'missing_review') {
                    $data['finding_reviews'] = [];
                }
                // 模型在约定字段之外另写阅读说明：空字符串也不能让整次检查作废。
                if ($this->scenario === 'extra_note') {
                    $data['reading_quality_note'] = '';
                }
                if ($this->scenario === 'extra_point_field') {
                    $data['points'][0]['note'] = '多余';
                }
            }
            $response = B02SettingTest::response(PlanningJson::encode($data));
            $response['model'] = $this->scenario === 'model' ? 'wrong-model' : $request['model'].'-2025-04-14';

            return Http::response($response);
        }]);
    }

    /** 固定测试消费上限只防止实现意外循环，不给生产增加预算。 */
    protected function drain(): void
    {
        for ($i = 0; $i < 12; $i++) {
            $job = Queue::pushed(RunChapterStepJob::class)->get($this->consumed);
            if ($job === null) {
                return;
            }
            $this->consumed++;
            $job->handle(app(ContentGenerationService::class), app(AiTextGenerationService::class), app(ProgressionChecker::class));
        }
        $this->fail('有限流程出现意外循环');
    }

    /** 创建独立源链及正常中文篇幅政策。 */
    protected function start(bool $fine = true, ?int $requests = null): ChapterGenerationRun
    {
        $novel = B04ContentTest::readyNovel($fine, 20);
        $novel->update(['chapter_length_policy' => ['min_characters' => 2500, 'max_characters' => 3500]]);

        return app(ContentGenerationService::class)->start($novel, User::firstOrFail(), requestLimit: $requests);
    }

    /** 首次入口直接使用新协议且关闭细纲不暗中新增请求。 */
    #[DataProvider('firstPassCases')]
    public function test_first_pass_uses_unified_contract(bool $fine, int $calls, int $cap): void
    {
        $run = $this->start($fine);
        $this->assertSame(ContentExecutionContract::VERSION, $run->config['version']);
        $this->assertSame($cap, $run->request_limit);
        $this->drain();
        $this->assertSame('awaiting_review', $run->fresh()->stop_reason);
        $version = ChapterVersion::sole();
        $this->assertGreaterThanOrEqual(2500, $version->character_count);
        $this->assertLessThanOrEqual(3500, $version->character_count);
        // 3000字目标下细纲排3个场景、关闭细纲分3节，每槽叙述与对白各占一行。
        $this->assertCount(6, explode("\n", $version->body));
        $this->assertStringContainsString("。\n“好", $version->body);
        $this->assertSame('pass', ChapterProgressionCheck::sole()->verdict);
        $this->assertSame(2 + $calls, $run->chapter->novel->fresh()->execution_count);
        $this->assertSame(0, $run->chapter->novel->fresh()->state_version);
        $this->assertSame($fine ? 1 : 0, NovelStage::where('input->run_id', $run->id)->where('stage', 'fine_outline')->count());
        foreach (CostLog::all() as $log) {
            $this->assertSame('调用前完整快照，摘要通过', app(ContentPromptAudit::class)->read($log)['status']);
        }
        Http::assertSentCount($calls);
    }

    /** 开关对应正常通过次数及最大授权次数。 */
    public static function firstPassCases(): array
    {
        return [[true, 3, 9], [false, 2, 8]];
    }

    /** 支持扩展输出的模型在细纲、正文、修订和检查上都冻结32768与300秒；从细纲或正文恢复时修订也有余量。细纲模型本身没有扩展容量时不抬高细纲上限。 */
    public function test_extended_output_margin_covers_fine_outline_and_later_revision(): void
    {
        $models = config('ai.models');
        $models['gpt-4.1-mini']['extended_output_tokens'] = 32768;
        config(['ai.models' => $models]);
        $novel = B04ContentTest::readyNovel();
        $novel->update(['generation_config' => ['model' => 'gpt-4.1-mini'], 'chapter_length_policy' => ['min_characters' => 2500, 'max_characters' => 3500]]);
        $run = app(ContentGenerationService::class)->start($novel, User::firstOrFail(), reason: '扩展输出余量');
        $this->assertSame('fine', $run->config['initial_step']);
        foreach (['fine_max_output_tokens', 'draft_max_output_tokens', 'revision_max_output_tokens', 'check_max_output_tokens', 'repair_max_output_tokens'] as $key) {
            $this->assertSame(32768, $run->config[$key], $key);
        }
        Queue::pushed(RunChapterStepJob::class)->first()->handle(app(ContentGenerationService::class), app(AiTextGenerationService::class), app(ProgressionChecker::class));
        $log = CostLog::where('novel_id', $novel->id)->latest('id')->firstOrFail();
        $this->assertSame('fine', $log->request_parameters['step']);
        $this->assertSame(32768, $log->request_parameters['max_output_tokens']);
        $this->assertSame(300, $log->request_parameters['timeout_seconds']);
        $run->refresh();
        $run->update(['status' => 'paused', 'stop_reason' => 'invalid_schema']);
        $run->chapter->novel->update(['status' => NovelStatus::Paused]);
        $child = app(ContentGenerationService::class)->recover($run->id, User::firstOrFail(), '从细纲恢复仍要给修订留余量');
        $this->assertNotSame('revise', $child->config['initial_step']);
        $this->assertSame(32768, $child->config['revision_max_output_tokens']);
        $this->assertSame(32768, $child->config['fine_max_output_tokens']);

        $limited = B04ContentTest::readyNovel();
        $limited->update(['generation_config' => ['model' => 'gpt-4.1-mini', 'stage_models' => ['fine' => 'gpt-4']], 'chapter_length_policy' => ['min_characters' => 2500, 'max_characters' => 3500]]);
        $fineRun = app(ContentGenerationService::class)->start($limited, User::firstOrFail(), reason: '细纲模型无扩展容量');
        $this->assertSame('gpt-4', $fineRun->config['fine_model']);
        $this->assertArrayNotHasKey('fine_max_output_tokens', $fineRun->config);
        $this->assertSame(32768, $fineRun->config['revision_max_output_tokens']);
    }

    /** 检查通过前最多自动修订三次；仍无进展就停下，不能自动建子运行重置额度。 */
    #[DataProvider('retryCases')]
    public function test_one_revision_and_terminal_pause(string $scenario, string $reason): void
    {
        $this->scenario = $scenario;
        $run = $this->start();
        $this->drain();
        $this->assertSame($reason, $run->fresh()->stop_reason);
        $this->assertSame(3, $run->config['max_retries']);
        if ($scenario === 'once') {
            $this->assertSame(5, $run->fresh()->requests_used);
            $this->assertSame(1, $run->fresh()->retry_count);
            $this->assertSame(2, ChapterVersion::count());
            $this->assertSame(2, ChapterProgressionCheck::count());
            Http::assertSentCount(5);
        } else {
            $this->assertSame(9, $run->fresh()->requests_used);
            $this->assertSame(3, $run->fresh()->retry_count);
            $this->assertSame(4, ChapterVersion::count());
            $this->assertSame(4, ChapterProgressionCheck::count());
            Http::assertSentCount(9);
            $detail = app(NovelProgressQuery::class)->stoppedChapterDetail($run->fresh());
            $this->assertStringContainsString('推进修订次数已用完（已修订 3/3 次）', $detail);
            $this->assertStringContainsString('检查未通过：推进点未完成：隔离推进判断', $detail);
            $this->assertStringContainsString('章末钩子不足：隔离钩子判断', $detail);
        }
        $this->assertSame(1, ChapterGenerationRun::count());
        $versions = ChapterVersion::orderBy('id')->get();
        $this->assertSame($versions[0]->id, $versions[1]->parent_version_id);
        $this->assertSame($versions[0]->body_hash, hash('sha256', $versions[0]->fresh()->body));
    }

    /** 已解决与仍不足均在固定预算结束。 */
    public static function retryCases(): array
    {
        return [['once', 'awaiting_review'], ['insufficient', 'retry_limit']];
    }

    /** 关闭自动修订和较小授权预算都不能被默认的一次修订覆盖。 */
    #[DataProvider('limitedCases')]
    public function test_explicit_limits_are_honored(bool $configured, int $requested, int $expectedCap): void
    {
        $settings = app(GeneralSettings::class);
        $settings->auto_revise_on_check_failure = $configured;
        $settings->save();
        $this->scenario = 'insufficient';
        $run = $this->start(requests: $requested);
        $this->drain();
        $this->assertSame('retry_limit', $run->fresh()->stop_reason);
        $this->assertSame($expectedCap, $run->request_limit);
        $this->assertSame(0, $run->fresh()->retry_count);
        $detail = app(NovelProgressQuery::class)->stoppedChapterDetail($run->fresh());
        $this->assertStringContainsString($configured ? '本章剩余请求 0 次，再修订并复查需要 2 次' : '推进修订次数已用完（已修订 0/0 次）', $detail);
        $this->assertStringContainsString('检查未通过：推进点未完成：隔离推进判断', $detail);
        $this->assertSame($configured, app(GeneralSettings::class)->auto_revise_on_check_failure);
        Http::assertSentCount(3);
    }

    /** 原设置不改写，较小预算主动放弃修订。 */
    public static function limitedCases(): array
    {
        return [[false, 3, 3], [true, 3, 3]];
    }

    /** 写作说明在首次默认路径即进入质量门禁，不必先走旧恢复链。 */
    public function test_meta_text_is_repaired_before_independent_check(): void
    {
        $this->scenario = 'meta';
        $run = $this->start();
        $this->drain();
        $this->assertSame('awaiting_review', $run->fresh()->stop_reason);
        $this->assertSame(1, $run->fresh()->retry_count);
        $this->assertStringContainsString('此段约350字。', ChapterVersion::oldest('id')->firstOrFail()->body);
        $this->assertStringNotContainsString('此段约350字。', ChapterVersion::latest('id')->firstOrFail()->body);
        Http::assertSentCount(4);
    }

    /** 正文逐字照搬细纲叙述句时先交修订改写，独立检查只看改写后的正文。 */
    public function test_plan_copy_is_revised_before_independent_check(): void
    {
        $this->scenario = 'copy';
        $run = $this->start();
        $this->drain();
        $draft = NovelStage::where('input->run_id', $run->id)->where('input->step', 'draft')->sole();
        $issue = $draft->output['data']['quality_issues'][0];
        $this->assertSame('plan_copy', $issue['type']);
        $this->assertSame([self::COPIED_PLAN], $issue['quotes']);
        $revise = CostLog::where('request_parameters->step', 'revise')->sole();
        $this->assertStringContainsString(self::COPIED_PLAN, $revise->request_parameters['prompt_audit']['user_prompt']);
        $this->assertSame('awaiting_review', $run->fresh()->stop_reason);
        $this->assertStringContainsString(self::COPIED_PLAN, ChapterVersion::oldest('id')->firstOrFail()->body);
        $this->assertStringNotContainsString(self::COPIED_PLAN, ChapterVersion::latest('id')->firstOrFail()->body);
    }

    /** 新运行冻结文风规则：首稿指令带本章开场方式与防火墙；章首以时间起句时先交修订改写，独立检查只看改写后的正文。 */
    public function test_time_led_opening_is_revised_for_style_runs(): void
    {
        $this->scenario = 'time_open';
        $run = $this->start();
        $this->assertSame(ContentStyleRules::VERSION, $run->config['style_rules']);
        $this->drain();
        $system = CostLog::where('request_parameters->step', 'draft')->sole()->request_parameters['prompt_audit']['system_prompt'];
        $this->assertStringContainsString('本章开场方式：'.ContentStyleRules::OPENING_MODES[ContentStyleRules::openingMode(1)], $system);
        $this->assertStringContainsString('人物并不知道这些规则', $system);
        $draft = NovelStage::where('input->run_id', $run->id)->where('input->step', 'draft')->sole();
        $this->assertSame(['time_opening'], array_column($draft->output['data']['quality_issues'], 'type'));
        $this->assertStringContainsString('人物并不知道这些规则', CostLog::where('request_parameters->step', 'revise')->sole()->request_parameters['prompt_audit']['system_prompt']);
        $this->assertSame('awaiting_review', $run->fresh()->stop_reason);
        $this->assertStringStartsWith(self::TIME_OPENING, ChapterVersion::oldest('id')->firstOrFail()->body);
        $this->assertStringStartsWith('门一推开，', ChapterVersion::latest('id')->firstOrFail()->body);
    }

    /** 首稿用了文风禁用词时，本地检查列出问题并送一次修订；修订后照常检查，不让运行停下。 */
    public function test_banned_words_are_sent_to_revision(): void
    {
        $this->scenario = 'banned';
        $novel = B04ContentTest::readyNovel(true, 20);
        $novel->update(['chapter_length_policy' => ['min_characters' => 2500, 'max_characters' => 3500], 'story_profile' => StoryProfile::freeze('era', 'colloquial')]);
        $this->assertContains('指尖', $novel->fresh()->story_profile['style']['content']['banned_words']);
        $run = app(ContentGenerationService::class)->start($novel->fresh(), User::firstOrFail());
        $this->drain();
        $draft = NovelStage::where('input->run_id', $run->id)->where('input->step', 'draft')->sole();
        $this->assertContains('banned_word', array_column($draft->output['data']['quality_issues'], 'type'));
        $this->assertStringContainsString('用了不该用的词：「指尖」', CostLog::where('request_parameters->step', 'revise')->sole()->request_parameters['prompt_audit']['user_prompt']);
        $this->assertSame('awaiting_review', $run->fresh()->stop_reason);
    }

    /** 逐场景修复的运行同样检查禁用词：首稿用了文风禁用词时送一次修订。 */
    public function test_banned_words_are_checked_for_slot_repair_runs(): void
    {
        $this->scenario = 'banned';
        $novel = B04ContentTest::readyNovel(true, 20);
        $novel->update(['chapter_length_policy' => ['min_characters' => 2500, 'max_characters' => 3500], 'story_profile' => StoryProfile::freeze('era', 'colloquial'),
            'generation_config' => [...($novel->generation_config ?? []), 'stage_models' => ['draft' => 'gpt-4.1']]]);
        $run = app(ContentGenerationService::class)->start($novel->fresh(), User::firstOrFail());
        $this->assertTrue($run->config['slot_repair']);
        $this->drain();
        $draft = NovelStage::where('input->run_id', $run->id)->where('input->step', 'draft')->sole();
        $this->assertContains('banned_word', array_column($draft->output['data']['quality_issues'], 'type'));
        $this->assertSame(1, CostLog::where('request_parameters->step', 'revise')->count());
    }

    /** 建书时选了题材包和文风：冻结进正文快照，首稿与修订带写法要求和示范段落，独立检查不带。 */
    public function test_story_profile_reaches_draft_and_revise_but_not_check(): void
    {
        $this->scenario = 'time_open';
        $novel = B04ContentTest::readyNovel(true, 20);
        $novel->update(['chapter_length_policy' => ['min_characters' => 2500, 'max_characters' => 3500], 'story_profile' => StoryProfile::freeze('era', 'colloquial')]);
        $run = app(ContentGenerationService::class)->start($novel, User::firstOrFail());
        $this->assertSame(['era', 'colloquial'], [$run->snapshot['novel']['story_profile']['genre']['key'], $run->snapshot['novel']['story_profile']['style']['key']]);
        $this->drain();
        $draft = CostLog::where('request_parameters->step', 'draft')->sole()->request_parameters['prompt_audit'];
        $this->assertStringContainsString('本书文风「生活口语 · 泼辣」', $draft['system_prompt']);
        $this->assertStringContainsString('本书题材「年代」', $draft['system_prompt']);
        $this->assertStringContainsString('瓜子壳吐得又准又脆', $draft['user_prompt']);
        $this->assertStringContainsString('本书文风「生活口语 · 泼辣」', CostLog::where('request_parameters->step', 'revise')->sole()->request_parameters['prompt_audit']['system_prompt']);
        foreach (CostLog::where('request_parameters->step', 'check')->get() as $check) {
            $this->assertStringNotContainsString('story_profile', $check->request_parameters['prompt_audit']['user_prompt']);
        }
    }

    /** 新运行冻结章末交接：细纲与首稿要求章末只按章纲钩子收束，检查记下故事时间和留下的约定，章纲外的约定在章节页标出；不影响检查结论。 */
    public function test_chapter_handoff_is_recorded(): void
    {
        $run = $this->start();
        $this->assertSame(ChapterHandoff::WHEREABOUTS_VERSION, $run->config['chapter_handoff']);
        $this->assertSame(ContentExecutionContract::SCENE_TRANSITION, $run->config['scene_transition']);
        $this->assertSame(ContentStyleRules::WORD_CHECK, $run->config['word_check']);
        $this->assertArrayNotHasKey('previous_handoff', $run->snapshot);
        $this->drain();
        foreach (['fine', 'draft'] as $step) {
            $system = CostLog::where('request_parameters->step', $step)->latest('id')->firstOrFail()->request_parameters['prompt_audit']['system_prompt'];
            $this->assertStringContainsString('章间衔接：本章结尾只按章纲hook收束', $system);
            $this->assertStringNotContainsString('上一章（第', $system);
            // 第三版交接：时间说法以本章当天为准；场景承接：细纲写transition，首稿每场开头写过渡。
            $this->assertStringContainsString('"今天""明天""昨晚"这类说法以本章正在写的这一天为准', $system);
            $this->assertStringContainsString($step === 'fine' ? '每个场景填写transition' : '场景衔接：每个场景开头按slot_plan里的transition', $system);
        }
        $this->assertSame('天刚亮，林澈守完夜班在灯塔里拆信', $run->fresh()->plan_data['scenes'][0]['transition']);
        $checkPrompt = CostLog::where('request_parameters->step', 'check')->latest('id')->firstOrFail()->request_parameters['prompt_audit']['system_prompt'];
        $this->assertStringContainsString('章末交接（只记录', $checkPrompt);
        $this->assertStringContainsString('过了一夜，前一天说的"明天"就成了"今天"', $checkPrompt);
        $this->assertStringContainsString('写入continuity_issues，type为time_order', $checkPrompt);
        $check = ChapterProgressionCheck::where('chapter_id', $run->chapter_id)->latest('id')->firstOrFail();
        $this->assertSame(['第一天傍晚', '灯塔', [true, false]], [$check->result['handoff']['story_time'], $check->result['handoff']['location'], array_column($check->result['handoff']['open_promises'], 'planned')]);
        // 第二版另记小动作：不合格的条目丢掉，不影响交接。
        $this->assertSame([['who' => '工头', 'gesture' => '捻茶盖刮浮沫']], $check->result['handoff']['gestures']);
        // 第三版另记人物住处与所在：不合格的条目丢掉。
        $this->assertSame([['who' => '林澈', 'lives_at' => '灯塔宿舍', 'now_at' => '港口']], $check->result['handoff']['whereabouts']);
        $this->assertStringContainsString('人物住处与所在（只记录）', CostLog::where('request_parameters->step', 'check')->latest('id')->firstOrFail()->request_parameters['prompt_audit']['system_prompt']);
        // 情绪调色：检查另记本章人物情绪，只记录。
        $this->assertSame(EmotionPalette::VERSION, $run->config['emotion_palette']);
        $this->assertSame(['anger', 'fear'], array_column($check->result['emotions'], 'emotion'));
        // 阅读体验只记录：越界的分数丢掉，其余保留。
        $this->assertSame(['payoff' => 2, 'emotion' => 4, 'voice' => 3, 'pacing' => 3, 'style_fit' => 4], $check->result['reading_quality']['scores']);
        $this->assertStringContainsString('人物小动作（只记录）', CostLog::where('request_parameters->step', 'check')->latest('id')->firstOrFail()->request_parameters['prompt_audit']['system_prompt']);
        // 首稿用章纲章名，不用模型自拟的“隔离首章”。
        $this->assertSame(ContentExecutionService::OUTLINE_TITLE, $run->config['chapter_title']);
        $this->assertSame($run->snapshot['source_chapter']['title'], $run->chapter->fresh()->title);
        $this->assertSame('awaiting_review', $run->fresh()->stop_reason);
        $this->actingAs(User::firstOrFail());
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        // 作者在阅读页的阅读反馈里打分，章节正文页与模型评分并列显示。
        Livewire::test(ReadChapter::class, ['record' => $run->chapter->novel_id])
            ->callAction('feedback', ['scores' => ['payoff' => 4, 'emotion' => 4, 'voice' => 3, 'pacing' => 2, 'style_fit' => 5, 'ai_tone' => 3]])->assertHasNoActionErrors();
        Livewire::test(ViewChapterContent::class, ['record' => $run->chapter->novel_id])->assertSee('章末交接：第一天傍晚 · 灯塔')->assertSee('人物情绪：林澈怒（外放）、工头惧')->assertSee('阅读体验（模型）：爽感 2 · 情绪 4')->assertSee('最该改：第3段对峙太快收场')
            ->assertActionDoesNotExist('scoreReading')
            ->assertSee('阅读体验（作者）：爽感 4')->assertSee('章纲外约定1条')->assertSee('工头·明天中午·来港口见面（章纲外）')->assertSee('人物所在：林澈住灯塔宿舍，在港口');
    }

    /** 设定带开篇交代清单时，第1章细纲与首稿写明本章要交代的背景，检查逐项记录且不影响结论；第4章起不再附加。 */
    public function test_opening_brief_reaches_first_chapter_and_check(): void
    {
        $novel = B04ContentTest::readyNovel(true, 20);
        $novel->update(['chapter_length_policy' => ['min_characters' => 2500, 'max_characters' => 3500]]);
        $confirmation = $novel->outlinePlans()->sole()->confirmation;
        $setting = [...$confirmation->setting, 'opening_brief' => ['premise_hook' => '林澈重生回到灯塔失火前一年', 'items' => [
            ['topic' => '前世的结局', 'content' => '前世灯塔失火，林澈被当成纵火者关了十年', 'technique' => '闻到煤油味触发回忆', 'chapter' => 1],
            ['topic' => '重生的时间点', 'content' => '回到失火前一年的冬至', 'technique' => '看日历时的内心独白', 'chapter' => 1],
            ['topic' => '这一世的打算', 'content' => '先找出真正的纵火者', 'technique' => '与守塔人的对话里点破', 'chapter' => 2],
        ]]];
        DB::table('novel_setting_confirmations')->where('id', $confirmation->id)->update(['setting' => PlanningJson::encode($setting),
            'content_hash' => PlanningJson::hash(['source_hash' => $confirmation->source_hash, 'setting' => $setting, 'decisions' => $confirmation->decisions])]);
        $run = app(ContentGenerationService::class)->start($novel, User::firstOrFail());
        $this->drain();
        foreach (['fine', 'draft'] as $step) {
            $system = CostLog::where('request_parameters->step', $step)->sole()->request_parameters['prompt_audit']['system_prompt'];
            $this->assertStringContainsString('本章必须交代的开篇背景：「前世的结局」前世灯塔失火，林澈被当成纵火者关了十年（写法：闻到煤油味触发回忆）；「重生的时间点」', $system);
            $this->assertStringNotContainsString('这一世的打算', $system);
        }
        $this->assertStringContainsString('开篇交代检查', CostLog::where('request_parameters->step', 'check')->oldest('id')->firstOrFail()->request_parameters['prompt_audit']['system_prompt']);
        // 检查通过但有一项一笔带过：补写一次，补写项带清单内容和写法；复查仍一笔带过时只记录，不再送修订。
        $checks = ChapterProgressionCheck::where('chapter_id', $run->chapter_id)->orderBy('id')->get();
        $this->assertCount(2, $checks);
        $this->assertSame([['前世的结局', 'covered'], ['重生的时间点', 'brief']], array_map(fn (array $item): array => [$item['topic'], $item['coverage']], $checks[0]->result['opening_review']));
        $this->assertSame(['pass', 'pass'], $checks->pluck('verdict')->all());
        $revise = CostLog::where('request_parameters->step', 'revise')->sole()->request_parameters['prompt_audit']['user_prompt'];
        $this->assertStringContainsString('开篇交代「重生的时间点」只一笔带过，要补写清楚：回到失火前一年的冬至（写法：看日历时的内心独白）', $revise);
        $this->assertSame(1, collect($run->fresh()->control_history)->where('action', 'opening_revision')->count());
        $this->assertSame('awaiting_review', $run->fresh()->stop_reason);
        $this->actingAs(User::firstOrFail());
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ViewChapterContent::class, ['record' => $run->chapter->novel_id])->assertSee('开篇交代：前世的结局')->assertSee('已交代')->assertSee('一笔带过');
        $this->assertSame([], OpeningBrief::chapterItems($setting, 4));
    }

    /** 按步骤选模型：首稿与修订用正文模型，细纲用细纲模型，检查用主模型；旧书的 draft_model 视同正文模型。费用可按步骤分开汇总。 */
    public function test_stage_models_are_used_per_step(): void
    {
        $novel = B04ContentTest::readyNovel(true, 20);
        $novel->update(['generation_config' => [...($novel->generation_config ?? []), 'draft_model' => 'gpt-4.1', 'stage_models' => ['fine' => 'gpt-4.1-nano']]]);
        $run = app(ContentGenerationService::class)->start($novel, User::firstOrFail());
        $this->assertSame('gpt-4.1', $run->config['draft_model']);
        $this->assertSame('gpt-4.1-nano', $run->config['fine_model']);
        // 逐场景修复按正文模型的能力冻结。
        $this->assertTrue($run->config['slot_repair']);
        $this->assertSame('gpt-4.1', ContentExecutionService::stepModel($run, 'draft'));
        $this->assertSame('gpt-4.1-nano', ContentExecutionService::stepModel($run, 'fine'));
        $this->assertSame($run->config['model'], ContentExecutionService::stepModel($run, 'check'));
        $this->drain();
        foreach (CostLog::whereNotNull('request_parameters->step')->get() as $log) {
            $expected = match ($log->request_parameters['step']) {
                'draft', 'revise' => 'gpt-4.1', 'fine' => 'gpt-4.1-nano', default => $run->config['model'],
            };
            $this->assertSame($expected, $log->requested_model, $log->request_parameters['step']);
        }
        $stages = app(NovelCostSummary::class)->byStage($novel->id);
        $this->assertSame(CostLog::where('prompt_version', 'like', 'b04-fine-%')->count(), $stages['fine']['real_requests']);
        $this->assertSame(CostLog::count(), array_sum(array_column($stages, 'real_requests')));
        $split = app(NovelCostSummary::class)->byStep($novel->id);
        $this->assertSame(CostLog::where('prompt_version', 'like', 'b04-draft-%')->orWhere('prompt_version', 'like', 'b04-revise-%')->count(), $split['draft']['real_requests']);
        $this->assertSame(CostLog::count(), $split['draft']['real_requests'] + $split['other']['real_requests']);
    }

    /** 本书单独指定的检查与评审模型优先于本次指定的模型，成为运行的主模型；没指定时用本次指定的模型。 */
    public function test_review_stage_model_becomes_run_model(): void
    {
        $novel = B04ContentTest::readyNovel(true, 20);
        $novel->update(['generation_config' => [...($novel->generation_config ?? []), 'model' => 'gpt-4.1-mini', 'stage_models' => ['review' => 'gpt-4.1']]]);
        $this->assertSame('gpt-4.1', app(ContentGenerationService::class)->start($novel, User::firstOrFail(), modelOverride: 'gpt-4.1-mini')->config['model']);
    }

    /** 章纲带多线编排时，细纲与首稿写明主推线索、视角人物和短切镜头；检查不附加。 */
    public function test_chapter_threads_reach_fine_and_draft(): void
    {
        $novel = B04ContentTest::readyNovel(true, 20, threads: true);
        $novel->update(['chapter_length_policy' => ['min_characters' => 2500, 'max_characters' => 3500]]);
        $run = app(ContentGenerationService::class)->start($novel, User::firstOrFail());
        $this->assertSame('工头', $run->snapshot['source_chapter']['threads']['pov']);
        $this->drain();
        foreach (['fine', 'draft'] as $step) {
            $system = CostLog::where('request_parameters->step', $step)->oldest('id')->firstOrFail()->request_parameters['prompt_audit']['system_prompt'];
            $this->assertStringContainsString('本章线索：主推「追查旧航线」，兼顾「篡改者的布局」。本章视角人物是工头', $system);
            $this->assertStringContainsString('短切镜头（「篡改者的布局」）：工头连夜改了出港记录。', $system);
        }
        // 细纲：短切镜头不能做最后一场，章末钩子那一幕排进最后一个场景。
        $fine = CostLog::where('request_parameters->step', 'fine')->oldest('id')->firstOrFail()->request_parameters['prompt_audit']['system_prompt'];
        $this->assertStringContainsString('短切镜头不能做最后一个场景', $fine);
        $this->assertStringContainsString('hook_transition的trigger那一幕排进最后一个场景的action', $fine);
        $this->assertStringNotContainsString('本章线索', CostLog::where('request_parameters->step', 'check')->oldest('id')->firstOrFail()->request_parameters['prompt_audit']['system_prompt']);
        // 提示词重排：首稿写法要求在系统指令最前面，且只出现一次；细纲仍附在后面。
        $draft = CostLog::where('request_parameters->step', 'draft')->oldest('id')->firstOrFail()->request_parameters['prompt_audit']['system_prompt'];
        $this->assertStringStartsWith('本章写法要求（最重要，优先于后面的格式说明）：', $draft);
        $this->assertSame(1, substr_count($draft, '本章线索：主推'));
        $this->assertLessThan(mb_strpos($draft, '以下是输出契约'), mb_strpos($draft, '本章线索：主推'));
        $this->assertStringNotContainsString('本章写法要求', CostLog::where('request_parameters->step', 'fine')->oldest('id')->firstOrFail()->request_parameters['prompt_audit']['system_prompt']);
    }

    /** 章内自洽：新运行冻结后面几章的章纲；细纲与首稿要求写明现场、不新加硬事实，第一章另有处境与支线限制；
     * 检查报出的章内矛盾并入连贯性问题，本章送修订，修过后通过。作者近章打分作为阅读评分的校准写进检查指令。 */
    public function test_chapter_coherence_issues_send_chapter_to_revision(): void
    {
        $this->scenario = 'coherence';
        $novel = B04ContentTest::readyNovel(true, 20);
        $run = app(ContentGenerationService::class)->start($novel, User::firstOrFail());
        $this->assertTrue(ChapterCoherence::frozen($run->config));
        $this->assertSame([2, 3, 4, 5, 6], array_column($run->snapshot['upcoming_outline'], 'chapter_number'));
        $this->drain();
        $prompt = fn (string $step, string $part = 'system_prompt'): string => CostLog::where('request_parameters->step', $step)->oldest('id')->firstOrFail()->request_parameters['prompt_audit'][$part];
        $this->assertStringContainsString('现场交代：第一个场景的time写明具体时段', $prompt('fine'));
        $this->assertStringContainsString('这是第一章：交代清楚主角现在的处境', $prompt('fine'));
        $this->assertStringContainsString('现场交代：第一场开头一两句写清时段', $prompt('draft'));
        $this->assertStringContainsString('章内自洽检查', $prompt('check'));
        $this->assertStringContainsString('upcoming_outline', $prompt('check', 'user_prompt'));
        [$first, $second] = ChapterProgressionCheck::where('chapter_id', $run->chapter_id)->orderBy('id')->get()->all();
        $this->assertSame('insufficient', $first->verdict);
        $issue = collect($first->result['continuity_issues'])->sole();
        $this->assertSame(['said_vs_shown', '对白所说与场面事实矛盾：对白说她上夜班没回来，她却就在灶房'], [$issue['type'], $issue['reason']]);
        $this->assertNotSame([], $issue['evidence']);
        $this->assertSame('pass', $second->verdict);
        $this->assertSame(1, CostLog::where('request_parameters->step', 'revise')->count());
        $this->assertSame('awaiting_review', $run->fresh()->stop_reason);
        $this->actingAs(User::firstOrFail());
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        // 作者给第1章打过分后，之后章节的检查以它校准阅读评分。
        $chapter = $run->chapter->fresh();
        ChapterReadingScore::create(['chapter_id' => $chapter->id, 'version_id' => ChapterVersion::where('chapter_id', $chapter->id)->latest('id')->value('id'), 'user_id' => User::firstOrFail()->id,
            'scores' => ['payoff' => 1, 'emotion' => 1, 'voice' => 3, 'pacing' => 3, 'style_fit' => 3, 'ai_tone' => 3]]);
        $calibration = ChapterCoherence::calibration($novel, 2);
        $this->assertSame([1, 1], [$calibration[0]['chapter_number'], $calibration[0]['author']['payoff']]);
        $this->assertStringContainsString('第1章作者打分爽感 1', ChapterCoherence::calibrationInstructions($calibration));
        $this->assertSame([], ChapterCoherence::calibration($novel, 1));
    }

    /** 连贯性栏里的章内自洽类型挪回去并送修订，不认识的类型丢掉；不能再因未知类型停住。 */
    public function test_misfiled_continuity_type_is_relocated_instead_of_stopping(): void
    {
        [$kept, $moved] = ContentQualityContract::separateContinuityIssues([
            ['type' => 'repeated_action', 'reason' => '保留', 'evidence_ids' => ['p1']],
            ['type' => 'new_hard_fact', 'reason' => '挪走', 'evidence_ids' => ['p1']],
            ['type' => 'plot_hole', 'reason' => '丢掉', 'evidence_ids' => ['p1']],
        ]);
        $this->assertSame(['repeated_action'], array_column($kept, 'type'));
        $this->assertSame(['new_hard_fact'], array_column($moved, 'type'));

        $this->scenario = 'misfiled';
        $run = $this->start();
        $this->drain();
        $this->assertSame('awaiting_review', $run->fresh()->stop_reason);
        [$first, $second] = ChapterProgressionCheck::where('chapter_id', $run->chapter_id)->orderBy('id')->get()->all();
        $this->assertSame('insufficient', $first->verdict);
        $issue = collect($first->result['continuity_issues'])->sole();
        $this->assertSame('new_hard_fact', $issue['type']);
        $this->assertStringStartsWith('新加的硬事实与设定或后续章纲冲突：', $issue['reason']);
        $this->assertNotSame([], $issue['evidence']);
        $this->assertSame('pass', $second->verdict);
        $this->assertNull(NovelStage::where('input->run_id', $run->id)->where('output->data->validation_error', '未知正文连贯性问题类型')->first());
    }

    /** 检查因引用停住后，已保存响应按当前规则可以不重发就记下结论；也可以只对当前正文再查一次。 */
    public function test_saved_check_can_be_adopted_or_rechecked_without_rewriting(): void
    {
        $this->scenario = 'evidence';
        $run = $this->start();
        $this->drain();
        $run = $run->fresh();
        $this->assertSame('invalid_schema', $run->stop_reason);
        $this->assertSame('check', $run->next_step);
        $this->assertSame(1, ChapterVersion::count());
        $detail = app(NovelProgressQuery::class)->stoppedChapterDetail($run);
        $this->assertStringContainsString('只重新推进检查', $detail);
        $page = Livewire::test(ViewChapterContent::class, ['record' => $run->chapter->novel_id])
            ->assertActionVisible('revalidateCheck')->assertActionVisible('recheckProgress')->assertSee('只重新推进检查');
        try {
            app(ContentGenerationService::class)->revalidateCheck($run->id, User::firstOrFail(), '复验');
            $this->fail('引用仍然无效的已保存检查不能采用');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('已保存的检查响应仍未通过当前校验', $exception->getMessage());
        }
        $this->assertSame('paused', $run->fresh()->status);

        $version = ChapterVersion::sole();
        $anchor = array_key_first(ContentSchema::anchors($version->body));
        $log = CostLog::where('request_parameters->step', 'check')->sole();
        $response = json_decode($log->response_text, true);
        $response['points'][0]['evidence_ids'] = [$anchor];
        $response['hook']['evidence_ids'] = [$anchor];
        foreach ($response['finding_reviews'] as &$review) {
            $review['evidence_ids'] = [$anchor];
            $review['disposition'] = 'resolved';
        }
        unset($review);
        $response['continuity_issues'] = [
            ['type' => 'new_hard_fact', 'reason' => '名单明天就公布，后面却还要开会商量名额', 'evidence_ids' => [$anchor]],
            ['type' => 'plot_hole', 'reason' => '丢掉', 'evidence_ids' => [$anchor]],
        ];
        $response['setting_violations'] = [];
        DB::table('cost_logs')->where('id', $log->id)->update(['response_text' => json_encode($response, JSON_UNESCAPED_UNICODE)]);
        $requests = CostLog::count();
        $used = $run->fresh()->requests_used;
        $this->scenario = 'pass';

        $page->callAction('revalidateCheck', ['reason' => '规则更新后采用已保存检查'])->assertHasNoActionErrors();
        $this->assertSame('pending', $run->fresh()->status);
        $this->drain();
        $run = $run->fresh();
        $this->assertSame('awaiting_review', $run->stop_reason);
        $this->assertSame($requests + 2, CostLog::count());
        $this->assertSame($used + 2, $run->requests_used);
        $checks = ChapterProgressionCheck::where('chapter_id', $run->chapter_id)->orderBy('id')->get();
        $this->assertSame('insufficient', $checks[0]->verdict);
        $this->assertSame(['new_hard_fact'], collect($checks[0]->result['continuity_issues'])->pluck('type')->all());
        $this->assertSame('pass', $checks[1]->verdict);
        $this->assertNotNull(NovelStage::where('input->run_id', $run->id)->where('input->reused_check->cost_log_id', $log->id)->first());
        $this->assertSame(2, ChapterVersion::count());
    }

    /** 检查响应多出的说明字段丢掉后照常记下结论，推进点里多出的字段同样丢掉。 */
    public function test_unknown_top_level_check_fields_are_dropped(): void
    {
        $this->scenario = 'extra_note';
        $run = $this->start();
        $this->drain();
        $this->assertSame('awaiting_review', $run->fresh()->stop_reason);
        $this->assertSame('pass', ChapterProgressionCheck::sole()->verdict);
        $this->assertSame(['payoff' => 2, 'emotion' => 4, 'voice' => 3, 'pacing' => 3, 'style_fit' => 4], ChapterProgressionCheck::sole()->result['reading_quality']['scores']);
        $this->assertArrayNotHasKey('reading_quality_note', ChapterProgressionCheck::sole()->result);

        $this->scenario = 'extra_point_field';
        $passed = $this->start();
        $this->drain();
        $this->assertSame('awaiting_review', $passed->fresh()->stop_reason);
        $this->assertSame('pass', ChapterProgressionCheck::where('chapter_id', $passed->chapter_id)->sole()->verdict);
        $this->assertArrayNotHasKey('note', ChapterProgressionCheck::where('chapter_id', $passed->chapter_id)->sole()->result['points'][0]);
    }

    /** 已保存检查只因多出顶层字段停住时，按当前规则采用该响应，不重发检查。 */
    public function test_saved_check_with_unknown_top_level_field_can_be_adopted(): void
    {
        $this->scenario = 'evidence';
        $run = $this->start();
        $this->drain();
        $this->assertSame('invalid_schema', $run->fresh()->stop_reason);
        $version = ChapterVersion::sole();
        $anchor = array_key_first(ContentSchema::anchors($version->body));
        $log = CostLog::where('request_parameters->step', 'check')->sole();
        $response = json_decode($log->response_text, true);
        $response['points'][0]['evidence_ids'] = [$anchor];
        $response['hook']['evidence_ids'] = [$anchor];
        foreach ($response['finding_reviews'] as &$review) {
            $review['evidence_ids'] = [$anchor];
            $review['disposition'] = 'resolved';
        }
        unset($review);
        $response['reading_quality_note'] = '';
        DB::table('cost_logs')->where('id', $log->id)->update(['response_text' => json_encode($response, JSON_UNESCAPED_UNICODE)]);
        $requests = CostLog::count();
        $used = $run->fresh()->requests_used;
        app(ContentGenerationService::class)->revalidateCheck($run->id, User::firstOrFail(), '丢掉多余说明字段后采用已保存检查');
        $this->drain();
        $run = $run->fresh();
        $this->assertSame('awaiting_review', $run->stop_reason);
        $this->assertSame('pass', ChapterProgressionCheck::sole()->verdict);
        $this->assertSame($requests, CostLog::count());
        $this->assertSame($used, $run->requests_used);
        $this->assertNotNull(NovelStage::where('input->run_id', $run->id)->where('input->reused_check->cost_log_id', $log->id)->first());
        $this->assertSame(1, ChapterVersion::count());
    }

    /** 只重新推进检查不新写正文。 */
    public function test_recheck_sends_only_another_check(): void
    {
        $this->scenario = 'evidence';
        $run = $this->start();
        $this->drain();
        $requests = CostLog::count();
        $this->scenario = 'pass';
        Livewire::test(ViewChapterContent::class, ['record' => $run->chapter->novel_id])
            ->callAction('recheckProgress', ['reason' => '只重新检查当前候选', 'accept_request' => true])->assertHasNoActionErrors();
        $this->assertSame('pending', $run->fresh()->status);
        $this->assertSame('check', $run->fresh()->next_step);
        $this->drain();
        $this->assertSame('awaiting_review', $run->fresh()->stop_reason);
        $this->assertSame($requests + 1, CostLog::count());
        $this->assertSame('check', CostLog::latest('id')->firstOrFail()->request_parameters['step']);
        $this->assertSame(1, ChapterVersion::count());
        $this->assertSame('pass', ChapterProgressionCheck::sole()->verdict);
    }

    /** 只重新推进检查若通过，即使开篇交代仍不足也不改当前正文。 */
    public function test_recheck_pass_does_not_start_opening_revision(): void
    {
        $novel = B04ContentTest::readyNovel(true, 20);
        $novel->update(['chapter_length_policy' => ['min_characters' => 2500, 'max_characters' => 3500]]);
        $confirmation = $novel->outlinePlans()->sole()->confirmation;
        $setting = [...$confirmation->setting, 'opening_brief' => ['premise_hook' => '林澈重生回到灯塔失火前一年', 'items' => [
            ['topic' => '前世的结局', 'content' => '前世灯塔失火，林澈被当成纵火者关了十年', 'technique' => '闻到煤油味触发回忆', 'chapter' => 1],
            ['topic' => '重生的时间点', 'content' => '回到失火前一年的冬至', 'technique' => '看日历时的内心独白', 'chapter' => 1],
        ]]];
        DB::table('novel_setting_confirmations')->where('id', $confirmation->id)->update(['setting' => PlanningJson::encode($setting),
            'content_hash' => PlanningJson::hash(['source_hash' => $confirmation->source_hash, 'setting' => $setting, 'decisions' => $confirmation->decisions])]);
        $this->scenario = 'evidence';
        $run = app(ContentGenerationService::class)->start($novel, User::firstOrFail());
        $this->drain();
        $this->assertSame('invalid_schema', $run->fresh()->stop_reason);
        $this->scenario = 'pass';
        Livewire::test(ViewChapterContent::class, ['record' => $run->chapter->novel_id])
            ->callAction('recheckProgress', ['reason' => '只重新检查当前候选', 'accept_request' => true])->assertHasNoActionErrors();
        $this->drain();
        $run = $run->fresh();
        $this->assertSame('awaiting_review', $run->stop_reason);
        $this->assertSame('pass', ChapterProgressionCheck::sole()->verdict);
        $this->assertSame(1, ChapterVersion::count());
        $this->assertSame(0, collect($run->control_history)->where('action', 'opening_revision')->count());
        $this->assertSame(0, CostLog::where('request_parameters->step', 'revise')->count());
    }

    /** 裸段号、重复编号和未知编号不再让整次检查停住。 */
    public function test_bare_and_duplicate_evidence_ids_still_pass(): void
    {
        $this->scenario = 'bare_evidence';
        $run = $this->start();
        $this->drain();
        $this->assertSame('awaiting_review', $run->fresh()->stop_reason);
        $check = ChapterProgressionCheck::sole();
        $this->assertSame('pass', $check->verdict);
        $this->assertNotSame([], $check->result['points'][0]['evidence']);
        $this->assertSame(1, ChapterVersion::count());
    }

    /** 章纲带爽点节奏时，细纲与首稿指令写明本章兑现点、情绪最高点与钩子类型。 */
    public function test_chapter_rhythm_reaches_fine_and_draft(): void
    {
        $novel = B04ContentTest::readyNovel(true, 20, rhythm: true);
        $novel->update(['chapter_length_policy' => ['min_characters' => 2500, 'max_characters' => 3500]]);
        $run = app(ContentGenerationService::class)->start($novel, User::firstOrFail());
        $this->assertSame('揭秘', $run->snapshot['source_chapter']['rhythm']['payoff']['type']);
        $this->drain();
        foreach (['fine', 'draft'] as $step) {
            $this->assertStringContainsString('本章兑现点（小兑现·揭秘）：林澈当众拿出第1份证据，篡改者的帮手脸色发白。', CostLog::where('request_parameters->step', $step)->sole()->request_parameters['prompt_audit']['system_prompt']);
        }
        // 第一章兑现要求更高：首次检查判部分兑现时送一次修订；修过仍不足只记录，检查照常通过，不让生产卡住。
        $prompt = CostLog::where('request_parameters->step', 'check')->oldest('id')->firstOrFail()->request_parameters['prompt_audit']['system_prompt'];
        $this->assertStringContainsString('兑现点检查（只记录', $prompt);
        $this->assertStringContainsString('本章的兑现要求更高', $prompt);
        $this->assertStringContainsString('章内自洽检查', $prompt);
        [$first, $check] = ChapterProgressionCheck::where('chapter_id', $run->chapter_id)->orderBy('id')->get()->all();
        $this->assertSame('insufficient', $first->verdict);
        $this->assertSame(ChapterCoherence::WEAK_PAYOFF, collect($first->result['continuity_issues'])->last()['type']);
        $this->assertStringStartsWith(ChapterCoherence::WEAK_PAYOFF_PREFIX, collect($first->result['continuity_issues'])->last()['reason']);
        $this->assertSame(['partial', '隔离兑现：写到了但一笔带过'], [$check->result['payoff_review']['delivery'], $check->result['payoff_review']['reason']]);
        $this->assertSame('pass', $check->verdict);
        $this->assertSame('awaiting_review', $run->fresh()->stop_reason);
        $this->actingAs(User::firstOrFail());
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ViewChapterContent::class, ['record' => $run->chapter->novel_id])->assertSee('兑现点：小兑现·揭秘')->assertSee('部分兑现');
    }

    /** 确认设定带社会秩序的书：职权边界与常理并入检查规则目录，细纲、首稿、检查各带对应要求；首稿另带口语称谓。 */
    public function test_social_order_reaches_rules_and_prompts(): void
    {
        $novel = B04ContentTest::readyNovel(true, 20);
        $novel->update(['chapter_length_policy' => ['min_characters' => 2500, 'max_characters' => 3500]]);
        $confirmation = $novel->outlinePlans()->sole()->confirmation;
        $setting = [...$confirmation->setting, 'social_order' => SocialOrder::parse(SocialOrderTest::order())];
        DB::table('novel_setting_confirmations')->where('id', $confirmation->id)->update(['setting' => json_encode($setting, JSON_UNESCAPED_UNICODE),
            'content_hash' => PlanningJson::hash(['source_hash' => $confirmation->source_hash, 'setting' => $setting, 'decisions' => $confirmation->decisions])]);
        $run = app(ContentGenerationService::class)->start($novel->fresh(), User::firstOrFail());
        $this->drain();
        $system = fn (string $step): string => CostLog::where('request_parameters->step', $step)->oldest('id')->firstOrFail()->request_parameters['prompt_audit']['system_prompt'];
        $this->assertStringContainsString('细纲要安排一个场景交代原因', $system('fine'));
        $this->assertStringContainsString('对白里的称谓按social_order.language.address说口语', $system('draft'));
        $this->assertStringContainsString('rule_catalog里social-开头的是各机构和身份的职权边界', $system('check'));
        $check = self::promptPayload(CostLog::where('request_parameters->step', 'check')->oldest('id')->firstOrFail()->request_parameters['prompt_audit']['user_prompt'], '冻结输入：');
        $this->assertStringStartsWith('罐头厂后勤科长——职权内', $check['rule_catalog']['social-1']);
        $this->assertArrayHasKey('norm-3', $check['rule_catalog']);
        $this->assertSame('awaiting_review', $run->fresh()->stop_reason);
    }

    /** 作者修订过社会秩序：新运行单独冻结修订版本，检查规则目录和请求资料里的社会秩序都换成修订版本，确认设定副本不改、来源核对照常通过。 */
    public function test_revised_social_order_reaches_new_runs(): void
    {
        $novel = B04ContentTest::readyNovel(true, 20);
        $novel->update(['chapter_length_policy' => ['min_characters' => 2500, 'max_characters' => 3500]]);
        $order = SocialOrderTest::order();
        $order['institutions'][0]['cannot'] = '修订后：管不了厂外任何事';
        $version = app(SocialOrderVersions::class)->save($novel, User::firstOrFail(), $order, '收紧后勤科长职权', null);
        $run = app(ContentGenerationService::class)->start($novel->fresh(), User::firstOrFail());
        $this->assertSame($version->id, $run->snapshot['social_order_revision']['version_id']);
        $this->assertArrayNotHasKey('social_order', $run->snapshot['confirmed_setting']);
        $this->drain();
        $check = self::promptPayload(CostLog::where('request_parameters->step', 'check')->oldest('id')->firstOrFail()->request_parameters['prompt_audit']['user_prompt'], '冻结输入：');
        $this->assertStringContainsString('修订后：管不了厂外任何事', $check['rule_catalog']['social-1']);
        $this->assertSame('修订后：管不了厂外任何事', $check['confirmed_setting']['social_order']['institutions'][0]['cannot']);
        $this->assertStringContainsString('对白里的称谓按social_order.language.address说口语', CostLog::where('request_parameters->step', 'draft')->oldest('id')->firstOrFail()->request_parameters['prompt_audit']['system_prompt']);
        $this->assertSame('awaiting_review', $run->fresh()->stop_reason);
    }

    /** 弧的最后一章：细纲与首稿写明要落地的结束状态，检查顺带记下写到没有，只记录、不影响检查结论；不是弧末的章节不带。 */
    public function test_arc_end_chapter_reviews_ending_state(): void
    {
        $novel = B04ContentTest::readyNovel(true, 20);
        $novel->update(['chapter_length_policy' => ['min_characters' => 2500, 'max_characters' => 3500]]);
        $node = ['title' => '灯塔来信', 'start' => 1, 'end' => 10, 'goal' => '查清来信', 'turning_point' => '签名指向工头', 'climax' => '当众揭穿', 'ending_state' => '林澈确认航线被篡改，工头开始提防她'];
        app(StoryStructure::class)->save($novel->id, User::firstOrFail(), [[...$node, 'arcs' => [[...$node, 'end' => 1], [...$node, 'title' => '追查', 'start' => 2]]]], true, '测试卷弧', null);
        $run = app(ContentGenerationService::class)->start($novel, User::firstOrFail());
        $this->assertSame(VolumeMilestones::VERSION, $run->config['volume_milestone']);
        $this->drain();
        foreach (['fine', 'draft'] as $step) {
            $this->assertStringContainsString('本章是弧「灯塔来信」的最后一章，结束时要写到的处境：林澈确认航线被篡改，工头开始提防她。', CostLog::where('request_parameters->step', $step)->sole()->request_parameters['prompt_audit']['system_prompt']);
        }
        $this->assertStringContainsString('卷弧落点检查（只记录', CostLog::where('request_parameters->step', 'check')->sole()->request_parameters['prompt_audit']['system_prompt']);
        $check = ChapterProgressionCheck::where('chapter_id', $run->chapter_id)->sole();
        $this->assertSame(['partial', '隔离落点：只在旁白里交代了', 'arc'], [$check->result['milestone_review']['achievement'], $check->result['milestone_review']['reason'], $check->result['milestone_review']['scope']]);
        $this->assertCount(1, $check->result['milestone_review']['evidence']);
        $this->assertSame('pass', $check->verdict);
        $this->actingAs(User::firstOrFail());
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ViewChapterContent::class, ['record' => $run->chapter->novel_id])->assertSee('弧「灯塔来信」结束状态')->assertSee('部分写到');
    }

    /** 细纲action写成成段叙述时，同一运行内带着实测字数补发一次细纲，合格后照常写正文。 */
    public function test_overlong_fine_action_is_retried_once_in_run(): void
    {
        $this->scenario = 'long_action_once';
        $run = $this->start();
        $this->drain();
        $this->assertSame('awaiting_review', $run->fresh()->stop_reason);
        $fines = NovelStage::where('input->run_id', $run->id)->where('input->step', 'fine')->orderBy('id')->get();
        $this->assertCount(2, $fines);
        $this->assertSame(ContentExecutionService::IN_RUN_REPAIR, $fines[0]->output['data']['outcome']);
        $this->assertStringStartsWith(ContentExecutionContract::PLAN_ACTION_ERROR.'：scene_2实际', $fines[0]->output['data']['validation_error']);
        $this->assertSame('completed', $fines[1]->status->value);
        $retry = self::promptPayload(CostLog::where('request_parameters->step', 'fine')->latest('id')->firstOrFail()->request_parameters['prompt_audit']['user_prompt'], '冻结输入：');
        $this->assertStringStartsWith(ContentExecutionContract::PLAN_ACTION_ERROR, $retry['previous_response_failure']);
        $this->assertArrayHasKey('retry_instruction', $retry);
        $this->assertEquals(B04ContentTest::fine()['scenes'], $run->fresh()->plan_data['scenes']);
    }

    /** 细纲最后一场没写到章末钩子时，同一运行内带着说明重排一次细纲；重排后合格照常写正文。 */
    public function test_fine_hook_placement_is_retried_once_in_run(): void
    {
        $this->scenario = 'hook_once';
        $run = $this->start();
        $this->drain();
        $this->assertSame('awaiting_review', $run->fresh()->stop_reason);
        $fines = NovelStage::where('input->run_id', $run->id)->where('input->step', 'fine')->orderBy('id')->get();
        $this->assertCount(2, $fines);
        $this->assertSame(ContentExecutionService::IN_RUN_REPAIR, $fines[0]->output['data']['outcome']);
        $this->assertStringStartsWith(ContentExecutionContract::PLAN_HOOK_ERROR.'：hook_transition的trigger是「发现签名指向仓库」', $fines[0]->output['data']['validation_error']);
        $retry = self::promptPayload(CostLog::where('request_parameters->step', 'fine')->latest('id')->firstOrFail()->request_parameters['prompt_audit']['user_prompt'], '冻结输入：');
        $this->assertStringContainsString('最后一个场景写出章末钩子那一幕', $retry['retry_instruction']);
        $this->assertEquals(B04ContentTest::fine()['scenes'], $run->fresh()->plan_data['scenes']);
    }

    /** 为钩子位置重排的那一次不合格时，退回采用上一份细纲往下写，不让生产停下。 */
    public function test_fine_hook_retry_failure_falls_back_to_previous_plan(): void
    {
        $this->scenario = 'hook_then_bad';
        $run = $this->start();
        $this->drain();
        $this->assertSame('awaiting_review', $run->fresh()->stop_reason);
        $this->assertSame(2, NovelStage::where('input->run_id', $run->id)->where('input->step', 'fine')->count());
        $this->assertCount(3, $run->fresh()->plan_data['scenes']);
        $this->assertSame('凭证据追查来信署名', $run->fresh()->plan_data['scenes'][2]['action']);
    }

    /** 细纲漏掉钩子转折时按章纲钩子补上，承接全部推进点。 */
    public function test_missing_hook_transition_is_filled_from_outline(): void
    {
        $this->scenario = 'no_hook_transition';
        $run = $this->start();
        $this->drain();
        $this->assertSame('awaiting_review', $run->fresh()->stop_reason);
        $transition = $run->fresh()->plan_data['hook_transition'];
        $this->assertSame($run->snapshot['source_chapter']['hook'], $transition['trigger']);
        $this->assertSame(array_column($run->snapshot['source_chapter']['progression_points'], 'id'), $transition['point_ids']);
    }

    /** 钩子位置只补发一次：重排后仍漏也照常接受细纲往下写，不让生产停下。 */
    public function test_fine_hook_placement_is_accepted_after_one_retry(): void
    {
        $this->scenario = 'hook_always';
        $run = $this->start();
        $this->drain();
        $this->assertSame('awaiting_review', $run->fresh()->stop_reason);
        $this->assertSame(2, NovelStage::where('input->run_id', $run->id)->where('input->step', 'fine')->count());
        $this->assertSame('凭证据追查来信署名', $run->fresh()->plan_data['scenes'][2]['action']);
    }

    /** 细纲补发每次运行只有一次：补发后仍超长即停下，不进入正文。 */
    public function test_overlong_fine_action_stops_after_one_retry(): void
    {
        $this->scenario = 'long_action';
        $run = $this->start();
        $this->drain();
        $this->assertSame('invalid_schema', $run->fresh()->stop_reason);
        $this->assertSame('fine', $run->fresh()->next_step);
        $this->assertSame(2, NovelStage::where('input->run_id', $run->id)->where('input->step', 'fine')->count());
        $this->assertSame(0, NovelStage::where('input->run_id', $run->id)->where('input->step', 'draft')->count());
    }

    /** 修订中没有问题编号的范围被丢弃并留档，其余授权范围照常应用，不因此作废整次修订。 */
    public function test_revise_drops_ranges_without_findings(): void
    {
        $this->scenario = 'meta_extra';
        $run = $this->start();
        $this->drain();
        $this->assertSame('awaiting_review', $run->fresh()->stop_reason);
        $revise = NovelStage::where('input->run_id', $run->id)->where('input->step', 'revise')->sole();
        $this->assertSame('completed', $revise->status->value);
        $this->assertSame([['kind' => 'narration', 'text' => '无关改写。']], $revise->output['data']['dropped_ranges'][0]['text']);
        $final = ChapterVersion::latest('id')->firstOrFail()->body;
        $this->assertStringNotContainsString('无关改写。', $final);
        $this->assertStringNotContainsString('此段约350字。', $final);
        $this->assertSame(explode("\n", ChapterVersion::oldest('id')->firstOrFail()->body)[5], explode("\n", $final)[5]);
    }

    /** 修订替换文本同样按段落列表校验：把对白塞回长叙述段的修订被拒绝，同一运行内带着错误原因补发一次（不另计修订次数），仍不合格才停下，原候选保持不变。 */
    public function test_revise_rejects_dialogue_buried_in_narration(): void
    {
        $this->scenario = 'meta_buried';
        $run = $this->start();
        $this->drain();
        $this->assertSame('invalid_schema', $run->fresh()->stop_reason);
        $revisions = NovelStage::where('input->run_id', $run->id)->where('input->step', 'revise')->orderBy('id')->get();
        $this->assertCount(2, $revisions);
        $this->assertSame(ContentExecutionService::IN_RUN_REPAIR, $revisions[0]->output['data']['outcome']);
        $this->assertStringContainsString('是叙述段却夹带人物原话', $revisions[1]->output['data']['validation_error']);
        $retry = self::promptPayload(CostLog::where('request_parameters->step', 'revise')->latest('id')->firstOrFail()->request_parameters['prompt_audit']['user_prompt'], '冻结输入：');
        $this->assertStringContainsString('是叙述段却夹带人物原话', $retry['previous_response_failure']);
        $this->assertArrayHasKey('retry_instruction', $retry);
        $this->assertSame(1, $run->fresh()->retry_count);
        $this->assertSame(1, ChapterVersion::count());
    }

    /** 修订格式补发成功后照常进入独立检查。 */
    public function test_revise_format_retry_succeeds_in_same_run(): void
    {
        $this->scenario = 'meta_buried_once';
        $run = $this->start();
        $this->drain();
        $this->assertSame('awaiting_review', $run->fresh()->stop_reason);
        $this->assertSame(2, NovelStage::where('input->run_id', $run->id)->where('input->step', 'revise')->count());
        $this->assertSame(2, ChapterVersion::count());
        $this->assertSame(1, ChapterGenerationRun::count());
    }

    /** 修订的范围、问题编号等规则未通过时同样在同一运行内补发一次，补发成功后照常进入检查。 */
    public function test_revise_rule_failure_is_retried_once_in_same_run(): void
    {
        $this->scenario = 'meta_unaddressed_once';
        $run = $this->start();
        $this->drain();
        $this->assertSame('awaiting_review', $run->fresh()->stop_reason);
        $revisions = NovelStage::where('input->run_id', $run->id)->where('input->step', 'revise')->orderBy('id')->get();
        $this->assertCount(2, $revisions);
        $this->assertStringContainsString('没有对应问题编号', $revisions[0]->output['data']['validation_error']);
        $this->assertSame(1, $run->fresh()->retry_count);
    }

    /** 恢复修订默认带上三次修订和一次格式补发；上限超过该范围被拒绝。 */
    public function test_recovery_revision_has_quota_for_one_retry(): void
    {
        $run = $this->start();
        $this->drain();
        $service = app(ContentGenerationService::class);
        $service->recordReading($run->id, User::firstOrFail(), false, ['隔离意见：第一段动作交代不清']);
        try {
            $service->recover($run->id, User::firstOrFail(), '超出补发额度', 8);
            $this->fail('修订上限8应被拒绝');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('请求上限只能是2到7', $exception->getMessage());
        }
        $this->scenario = 'meta_unaddressed_once';
        $next = $service->recover($run->id, User::firstOrFail(), '恢复修订带补发额度');
        $this->assertSame(7, $next->request_limit);
        $this->drain();
        $revisions = NovelStage::where('input->run_id', $next->id)->where('input->step', 'revise')->orderBy('id')->get();
        $this->assertCount(2, $revisions);
        $this->assertStringContainsString('没有对应问题编号', $revisions[0]->output['data']['validation_error']);
        $this->assertSame(3, $next->fresh()->requests_used);
        $this->assertSame('awaiting_review', $next->fresh()->stop_reason);
    }

    /** 对白占比过低的正文先交修订；修订后仍越线则停在质量不足，不进入独立检查。 */
    public function test_flat_body_is_sent_to_revision_by_readability_metrics(): void
    {
        $this->scenario = 'flat';
        $run = $this->start();
        $this->drain();
        $draft = NovelStage::where('input->run_id', $run->id)->where('input->step', 'draft')->sole();
        $this->assertSame(['readability_dialogue'], array_column($draft->output['data']['quality_issues'], 'type'));
        $this->assertSame(0.0, (float) $draft->output['data']['readability']['dialogue_share']);
        $this->assertSame('body_quality_insufficient', $run->fresh()->stop_reason);
        $this->assertSame(0, CostLog::where('request_parameters->step', 'check')->count());
    }

    /** 技术错误、非法响应、核心冲突及未知结果不得自动探测或重试。 */
    #[DataProvider('failureCases')]
    public function test_failures_stop_without_hidden_successor(string $scenario, string $reason, int $calls): void
    {
        $this->scenario = $scenario;
        $run = $this->start(false);
        $this->drain();
        $this->assertSame($reason, $run->fresh()->stop_reason);
        $this->assertSame('paused', $run->fresh()->status);
        $this->assertSame(1, ChapterGenerationRun::count());
        $this->assertSame(0, $run->fresh()->retry_count);
        Http::assertSentCount($scenario === 'unknown' ? 0 : $calls);
    }

    /** 各类失败均以原始请求证据保留，不自动放宽合同。 */
    public static function failureCases(): array
    {
        return [['schema', 'invalid_schema', 1], ['unknown', 'unknown', 1], ['provider', 'provider_failed', 1], ['model', 'invalid_schema', 1], ['blocked', 'blocked', 2], ['evidence', 'invalid_schema', 2], ['missing_review', 'invalid_schema', 2]];
    }

    /** 显式恢复字数失败时冻结原始输出与实测差额，并保留失败日志。 */
    public function test_draft_recovery_carries_failed_paragraphs_and_measurements(): void
    {
        $this->scenario = 'schema';
        $parent = $this->start(false);
        $this->drain();
        $failed = CostLog::sole();
        $original = $failed->response_text;
        $this->scenario = 'pass';
        $child = app(ContentGenerationService::class)->recover($parent->id, User::firstOrFail(), '按原段实测字数恢复');
        $this->assertSame($failed->id, $child->config['recovery_draft']['cost_log_id']);
        $this->assertSame($failed->structured_output, $child->config['recovery_draft']['response']);
        $this->assertStringContainsString('section_1实际2字', $child->config['recovery_validation_error']);
        $this->drain();
        $next = CostLog::where('id', '>', $failed->id)->oldest('id')->firstOrFail();
        $prompt = $next->request_parameters['prompt_audit']['user_prompt'];
        $payload = self::promptPayload($prompt, '冻结输入：');
        $this->assertSame($failed->id, $payload['previous_failed_draft']['cost_log_id']);
        $this->assertSame($original, $failed->fresh()->response_text);
        $this->assertSame('invalid_schema', $parent->fresh()->stop_reason);
        $this->assertSame('awaiting_review', $child->fresh()->stop_reason);
        Http::assertSentCount(3);
    }

    /** 最后一次调用结果未知时，恢复仍把同一步骤更早的具体校验问题交给下一次请求。 */
    public function test_recovery_keeps_the_earlier_validation_error_after_an_unknown_attempt(): void
    {
        $this->scenario = 'schema';
        $parent = $this->start(false);
        $this->drain();
        $failed = NovelStage::where('input->run_id', $parent->id)->where('status', 'failed')->sole();
        $error = $failed->output['data']['validation_error'];
        NovelStage::factory()->create(['novel_id' => $parent->chapter->novel_id, 'stage' => $failed->stage, 'status' => 'failed',
            'input' => ['run_id' => $parent->id, 'step' => $failed->input['step']], 'output' => ['data' => ['outcome' => 'unknown']], 'error_message' => 'unknown']);

        $child = app(ContentGenerationService::class)->recover($parent->id, User::firstOrFail(), '继续处理上次的结构问题');

        $this->assertSame($error, $child->config['recovery_validation_error']);
        $this->assertStringContainsString('section_1实际2字', $child->config['recovery_validation_error']);
    }

    /** 冻结版本运行升版后仍可只读核验；旧槽位或旧文本格式的失败草稿不能逐场景修复，恢复后改为按段落列表整章重写。 */
    #[DataProvider('frozenDrafts')]
    public function test_previous_protocol_run_recovers_to_scene_slots(string $version, array $paragraphs): void
    {
        $this->scenario = 'schema';
        $parent = $this->start(false);
        $this->drain();
        $failed = CostLog::sole();
        $legacy = ['title' => '旧格式草稿', 'paragraphs' => $paragraphs];
        DB::table('cost_logs')->where('id', $failed->id)->update(['structured_output' => json_encode($legacy, JSON_UNESCAPED_UNICODE)]);
        $config = [...$parent->config, 'version' => $version, 'protocol' => ContentExecutionContract::FROZEN_PROTOCOLS[$version]];
        DB::table('chapter_generation_runs')->where('id', $parent->id)->update(['config' => PlanningJson::encode($config), 'input_hash' => PlanningJson::hash([$parent->snapshot, $config])]);
        $parent->refresh();
        app(ContentGenerationService::class)->assertFrozenSources($parent);
        $this->expectsNoContinuation($parent);

        $this->scenario = 'pass';
        $child = app(ContentGenerationService::class)->recover($parent->id, User::firstOrFail(), '旧协议失败草稿按场景重写');
        $this->assertSame(ContentExecutionContract::VERSION, $child->config['version']);
        $this->assertEquals($legacy, $child->config['recovery_draft']['response']);
        // 即使模型支持逐段修复，旧槽位也只能作参考，不能触发单场景修复。
        $childConfig = [...$child->config, 'slot_repair' => true];
        DB::table('chapter_generation_runs')->where('id', $child->id)->update(['config' => PlanningJson::encode($childConfig), 'input_hash' => PlanningJson::hash([$child->snapshot, $childConfig])]);
        $this->drain();
        $next = CostLog::where('id', '>', $failed->id)->oldest('id')->firstOrFail();
        $payload = self::promptPayload($next->request_parameters['prompt_audit']['user_prompt'], '冻结输入：');
        $this->assertArrayNotHasKey('draft_repair_slot', $payload);
        $this->assertSame(['section_1', 'section_2', 'section_3'], $payload['budget']['slots']);
        $this->assertEquals($legacy, $payload['previous_failed_draft']['response']);
        $this->assertSame('awaiting_review', $child->fresh()->stop_reason);
    }

    /** 作者明确要求时整章重写丢弃旧细纲，按篇幅场景数和写戏字段重新规划；不能借定点修订重排。 */
    public function test_rewrite_can_replan_fine_outline(): void
    {
        $this->scenario = 'schema';
        $parent = $this->start();
        $this->drain();
        $this->assertNotNull($parent->fresh()->plan_data);
        $service = app(ContentGenerationService::class);
        try {
            $service->recover($parent->id, User::firstOrFail(), '只重排细纲', replan: true);
            $this->fail('非整章重写不能重新生成细纲');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('整章重写', $exception->getMessage());
        }
        $this->scenario = 'pass';
        $child = $service->recover($parent->id, User::firstOrFail(), '按新细纲契约整章重写', rewrite: true, replan: true);
        $this->assertSame('fine', $child->next_step);
        $this->assertNull($child->plan_data);
        $this->assertNull($child->fine_stage_id);
        $this->drain();
        $fine = CostLog::where('request_parameters->step', 'fine')->latest('id')->firstOrFail();
        $payload = self::promptPayload($fine->request_parameters['prompt_audit']['user_prompt'], '冻结输入：');
        // 新运行冻结文风规则：场景数可少至两个，细纲指令带上本章开场方式。
        $this->assertEquals(['min' => 2, 'max' => 3], $payload['scene_range']);
        $this->assertStringContainsString('emotional_beat', $fine->request_parameters['prompt_audit']['system_prompt']);
        $this->assertStringContainsString('本章开场方式：', $fine->request_parameters['prompt_audit']['system_prompt']);
        $child->refresh();
        $this->assertNotSame($parent->fine_stage_id, $child->fine_stage_id);
        $this->assertArrayHasKey('key_dialogue', $child->plan_data['scenes'][0]);
        $this->assertSame('awaiting_review', $child->stop_reason);
    }

    /** v14按旧槽位切分；v15槽位同名但每槽是带换行的字符串。
     * @return array<string, array{string, array<string, string>}>
     */
    public static function frozenDrafts(): array
    {
        return [
            'v14旧槽位' => ['b04-content-v14', ['paragraph_1' => '短文', 'paragraph_2' => '短文']],
            'v15字符串槽位' => ['b04-content-v15', ['section_1' => "短文。\n“好。”", 'section_2' => '短文。', 'section_3' => '短文。']],
        ];
    }

    /** 恢复运行冻结的保存草稿已整章合格时直接采用：不发正文请求、不占额度，来源留档后照常进入独立检查。 */
    public function test_recovery_reuses_saved_draft_that_is_already_valid(): void
    {
        $this->scenario = 'schema';
        $parent = $this->start(false);
        $this->drain();
        $this->scenario = 'pass';
        $child = app(ContentGenerationService::class)->recover($parent->id, User::firstOrFail(), '保存草稿已合格时直接采用');
        // 模拟规则修正后保存草稿已经合格：按当前预算构造整份合格草稿冻结进恢复运行。
        $budget = ContentExecutionContract::budget($child->snapshot['novel']['chapter_length_policy'], $child->plan_data, false);
        $draft = ['title' => '已合格草稿', 'paragraphs' => array_combine($budget['slots'], array_map(fn (string $slot): array => B04ContentTest::sceneParagraphs(intdiv($budget['min'] + $budget['max'], 2), '乙'), $budget['slots']))];
        $config = [...$child->config, 'slot_repair' => true, 'recovery_draft' => [...$child->config['recovery_draft'], 'response' => $draft]];
        DB::table('chapter_generation_runs')->where('id', $child->id)->update(['config' => PlanningJson::encode($config), 'input_hash' => PlanningJson::hash([$child->snapshot, $config])]);
        $executions = $child->chapter->novel->fresh()->execution_count;
        $this->drain();

        $draftStage = NovelStage::where('input->run_id', $child->id)->where('input->step', 'draft')->sole();
        $this->assertSame(PlanningJson::hash($draft), $draftStage->output['data']['reused_draft']['hash']);
        $this->assertNull($draftStage->output['data']['cost_log_id']);
        $this->assertSame(0, CostLog::where('novel_stage_id', $draftStage->id)->count());
        $this->assertSame(ContentExecutionContract::body($draft, $budget)['body'], ChapterVersion::where('run_id', $child->id)->sole()->body);
        $this->assertSame('awaiting_review', $child->fresh()->stop_reason);
        $this->assertSame(1, $child->fresh()->requests_used);
        $this->assertSame($executions + 1, $child->chapter->novel->fresh()->execution_count);
    }

    /** 旧协议运行只能显式恢复，不能直接继续。 */
    private function expectsNoContinuation(ChapterGenerationRun $run): void
    {
        try {
            app(ContentGenerationService::class)->continue($run->id, reason: '旧协议直接继续');
            $this->fail('v14运行不能直接继续');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('旧协议', $exception->getMessage());
        }
    }

    /** 非授权账号记录全文核对时，提示写明需要使用的账号，不误报为正文状态问题。 */
    public function test_reading_by_other_account_names_required_account(): void
    {
        $run = $this->start();
        $this->drain();
        $owner = User::firstOrFail();
        $other = User::factory()->create();
        try {
            app(ContentGenerationService::class)->recordReading($run->id, $other, true, ['他人核对']);
            $this->fail('非授权账号不能记录全文核对');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('本章由账号「'.$owner->name.'」负责，只能由该账号记录全文核对，请换用该账号登录，或在小说页接管本书', $exception->getMessage());
        }
        $this->assertSame('awaiting_review', $run->fresh()->stop_reason);
    }

    /** 作者接管后由接管人核对与提交，原账号不能再操作；进行中的生成期间不能接管，接管记录留档。 */
    public function test_author_takeover_transfers_reading_rights(): void
    {
        $run = $this->start();
        $novel = $run->chapter->novel;
        // 本书作者是确认设定的账号；接管前后都以它为“原作者”。
        $owner = User::findOrFail(NovelSettingConfirmation::where('novel_id', $novel->id)->value('confirmed_by'));
        $other = User::factory()->create();
        $authorship = app(BookAuthorship::class);
        $this->assertSame($owner->id, $authorship->currentAuthorId($novel));
        // 生成尚在进行时不能接管。
        $this->assertThrows(fn () => $authorship->takeOver($novel, $other, '接手'), InvalidArgumentException::class, '本书还有进行中的生成或提交，等它停下后再接管');
        $this->drain();
        $this->assertThrows(fn () => $authorship->takeOver($novel, $owner, '自己接管'), InvalidArgumentException::class, '你已经是本书作者');
        $this->assertThrows(fn () => $authorship->takeOver($novel, $other, ' '), InvalidArgumentException::class, '请写明接管原因');

        Livewire::actingAs($other)->test(ViewNovel::class, ['record' => $novel->id])->assertActionVisible('takeOverBook')
            ->callAction('takeOverBook', ['reason' => '换用日常账号继续本书', 'confirm' => true])->assertNotified('已接管本书');
        $takeover = NovelAuthorTakeover::sole();
        $this->assertSame([$owner->id, $other->id, '换用日常账号继续本书'], [$takeover->from_user_id, $takeover->to_user_id, $takeover->reason]);
        $this->assertSame($other->id, $authorship->currentAuthorId($novel->fresh()));
        Livewire::actingAs($other)->test(ViewNovel::class, ['record' => $novel->id])->assertActionHidden('takeOverBook');

        $this->assertThrows(fn () => app(ContentGenerationService::class)->recordReading($run->id, $owner, true, ['原账号核对']), InvalidArgumentException::class, '本章由账号「'.$other->name.'」负责');
        $accepted = app(ContentGenerationService::class)->recordReading($run->id, $other, true, ['接管人核对通过']);
        $this->assertSame('b04_accepted', $accepted->stop_reason);
        $this->assertSame($other->id, $accepted->control_history[array_key_last($accepted->control_history)]['operator_id']);
    }

    /** 全文失败只保存意见，显式继续仍使用原授权剩余两次。 */
    public function test_reading_failure_is_not_automatic_paid_continuation(): void
    {
        $run = $this->start();
        $this->drain();
        $service = app(ContentGenerationService::class);
        $service->recordReading($run->id, User::firstOrFail(), false, ['隔离全文意见：首段尚缺推进']);
        $this->assertSame('reading_failed', $run->fresh()->stop_reason);
        $this->assertSame(3, Queue::pushed(RunChapterStepJob::class)->count());
        $service->continue($run->id, reason: '在已确认的原预算内修订');
        $this->drain();
        $this->assertSame(5, $run->fresh()->requests_used);
        $accepted = $service->recordReading($run->id, User::firstOrFail(), true, ['隔离全文核对通过']);
        $this->assertSame('b04_accepted', $accepted->stop_reason);
        $this->assertFalse($accepted->control_history[array_key_last($accepted->control_history)]['author_story_approval']);
        $this->expectException(InvalidArgumentException::class);
        $service->recover($run->id, User::firstOrFail(), '已验收不能继续');
    }

    /** 耗尽修订次数后全文不通过也不能通过继续命令重置。 */
    public function test_reading_cannot_reset_exhausted_revision_budget(): void
    {
        $this->scenario = 'once';
        $run = $this->start();
        $this->drain();
        $run->update(['retry_count' => $run->config['max_retries']]);
        app(ContentGenerationService::class)->recordReading($run->id, User::firstOrFail(), false, ['隔离新意见']);
        $this->expectException(InvalidArgumentException::class);
        app(ContentGenerationService::class)->continue($run->id, reason: '仍无修订额度');
    }

    /** 重复消息和迟到失败回调不产生额外请求或覆盖已成功结果。 */
    public function test_duplicate_and_late_jobs_are_idempotent(): void
    {
        $run = $this->start();
        $job = Queue::pushed(RunChapterStepJob::class)->first();
        $this->drain();
        $before = $run->fresh()->getRawOriginal();
        $job->handle(app(ContentGenerationService::class), app(AiTextGenerationService::class), app(ProgressionChecker::class));
        $job->failed(null);
        $this->assertSame($before, $run->fresh()->getRawOriginal());
        Http::assertSentCount(3);
    }

    /** 来源被篡改必须在HTTP前拒绝，费用及领用计数不增加。 */
    #[DataProvider('tamperCases')]
    public function test_pre_http_tampering_is_rejected(string $field): void
    {
        $run = $this->start();
        if ($field === 'limit') {
            DB::table('chapter_generation_runs')->where('id', $run->id)->update(['request_limit' => 99]);
        } elseif ($field === 'config') {
            DB::table('chapter_generation_runs')->where('id', $run->id)->update(['config' => PlanningJson::encode([...$run->config, 'temperature' => 0.99])]);
        } else {
            DB::table('novel_outline_chapters')->where('id', $run->outline_chapter_id)->update(['title' => '被篡改']);
        }
        $this->drain();
        $this->assertSame('invalid_contract', $run->fresh()->stop_reason);
        $this->assertSame(0, $run->fresh()->requests_used);
        $this->assertSame(0, CostLog::count());
        Http::assertNothingSent();
    }

    /** 配置、数据库额度和规划正文都属于请求前冻结边界。 */
    public static function tamperCases(): array
    {
        return [['limit'], ['config'], ['outline']];
    }

    /** 未知结果独立授权后才可恢复，旧请求、费用和模型设置不改。 */
    public function test_unknown_recovery_requires_confirmation_and_preserves_cost(): void
    {
        $this->scenario = 'unknown';
        $run = $this->start(false);
        $this->drain();
        $before = $run->fresh()->getRawOriginal();
        $unknown = CostLog::sole();
        try {
            app(ContentGenerationService::class)->recover($run->id, User::firstOrFail(), '未确认未知结果');
            $this->fail('未知结果没有确认也恢复');
        } catch (InvalidArgumentException) {
            $this->assertSame(1, ChapterGenerationRun::count());
        }
        $settings = DB::table('settings')->get()->toJson();
        $next = app(ContentGenerationService::class)->recover($run->id, User::firstOrFail(), '已核查未知结果，本次独立授权', confirmUnknown: true, model: 'gpt-4.1');
        $this->scenario = 'pass';
        $this->drain();
        $this->assertSame('awaiting_review', $next->fresh()->stop_reason);
        $this->assertSame('gpt-4.1', $next->config['model']);
        $this->assertSame($before, $run->fresh()->getRawOriginal());
        $this->assertSame('unknown', $unknown->fresh()->status);
        $this->assertSame($settings, DB::table('settings')->get()->toJson());
        $this->assertSame(2, $next->fresh()->requests_used);
    }

    /** 普通额度不够时发送前拒绝，只有明确给出新总上限才允许启动。 */
    public function test_execution_increase_is_explicit_and_audited(): void
    {
        $novel = B04ContentTest::readyNovel(limit: 5);
        try {
            app(ContentGenerationService::class)->start($novel, User::firstOrFail());
            $this->fail('剩余额度不足却启动');
        } catch (InvalidArgumentException) {
            $this->assertSame(0, $novel->chapters()->count());
        }
        $run = app(ContentGenerationService::class)->start($novel, User::firstOrFail(), executionLimit: 11);
        $this->assertSame(11, $novel->fresh()->max_execution_count);
        $this->assertSame('execution_limit', $run->control_history[1]['action']);
        Http::assertNothingSent();
    }

    /** 旧不限次数开关、过大请求预算及未说明原因均不能发送HTTP。 */
    public function test_cli_and_retired_interfaces_cannot_expand_authorization(): void
    {
        $run = $this->start(false);
        $this->drain();
        $this->artisan('app:continue-content', ['run' => $run->id, '--continuous' => true])->expectsOutputToContain('已停用')->assertFailed();
        $this->assertFalse(method_exists(ContentGenerationService::class, 'recoverLength'));
        $this->assertFalse(method_exists(ContentGenerationService::class, 'recoverWithParagraphBudget'));
        Http::assertSentCount(2);
        $this->expectException(InvalidArgumentException::class);
        app(ContentGenerationService::class)->recover($run->id, User::firstOrFail(), '范围修订不能给八次预算', 8);
    }

    /** 模型、段落、来源和已保存检查均不可原地覆盖。 */
    public function test_saved_artifacts_are_immutable(): void
    {
        $run = $this->start();
        $this->drain();
        foreach ([[$run->fresh(), ['config' => []]], [ChapterVersion::sole(), ['body' => '覆盖']], [ChapterProgressionCheck::sole(), ['verdict' => 'blocked']]] as [$model, $data]) {
            try {
                $model->update($data);
                $this->fail('历史产物被覆盖');
            } catch (LogicException) {
                $this->assertTrue(true);
            }
        }
    }

    /** 后台首次入口和全文核对都调用统一服务；旧策略按钮不再暴露。 */
    public function test_backend_uses_unified_flow_and_bounded_controls(): void
    {
        $novel = B04ContentTest::readyNovel();
        Livewire::test(ViewNovel::class, ['record' => $novel->id])->callAction('generateFirstChapter', [
            'request_limit' => 5, 'reason' => '隔离后台启动', 'accept_request' => true])->assertHasNoActionErrors();
        $this->drain();
        $run = ChapterGenerationRun::sole();
        Livewire::test(ViewChapterContent::class, ['record' => $novel->id])->assertSee('记录全文核对')
            ->assertDontSee('持续推进B04')->assertDontSee('按段落预算恢复')->assertDontSee('修复锚点协议并继续')
            ->callAction('fullReading', ['accepted' => true, 'notes' => '隔离实现核对通过'])->assertHasNoActionErrors();
        $this->assertSame('b04_accepted', $run->fresh()->stop_reason);
    }

    /** 全文核对：通过时结论选填，留空记默认结论；不通过时必须写明待解决问题。 */
    public function test_full_reading_notes_required_only_when_not_accepted(): void
    {
        $novel = B04ContentTest::readyNovel();
        Livewire::test(ViewNovel::class, ['record' => $novel->id])->callAction('generateFirstChapter', [
            'request_limit' => 5, 'reason' => '隔离后台启动', 'accept_request' => true])->assertHasNoActionErrors();
        $this->drain();
        $run = ChapterGenerationRun::sole();
        Livewire::test(ViewChapterContent::class, ['record' => $novel->id])
            ->callAction('fullReading', ['accepted' => false, 'notes' => ''])->assertHasActionErrors(['notes' => 'required']);
        $this->assertSame('awaiting_review', $run->fresh()->stop_reason);
        Livewire::test(ViewChapterContent::class, ['record' => $novel->id])
            ->callAction('fullReading', ['accepted' => true, 'notes' => ''])->assertHasNoActionErrors();
        $run->refresh();
        $this->assertSame('b04_accepted', $run->stop_reason);
        $this->assertSame(['已阅读全文，推进、钩子与时序基本完成，未发现待解决问题'], collect($run->control_history)->last()['notes']);
    }

    /** 费用意图保存失败不能发送HTTP，更不能报作已发生的未知付费。 */
    public function test_audit_write_failure_has_no_http_or_cost(): void
    {
        $run = $this->start(false);
        CostLog::creating(fn () => throw new \RuntimeException('隔离审计写入故障'));
        try {
            $this->drain();
            $this->assertSame('audit_failed', $run->fresh()->stop_reason);
            $this->assertSame(0, CostLog::count());
            Http::assertNothingSent();
        } finally {
            CostLog::flushEventListeners();
        }
    }

    /** 真实历史配置仅作为冻结夹具恢复到隔离库，不重新执行旧生成策略。 */
    protected function legacyCandidate(): ChapterGenerationRun
    {
        $run = $this->start();
        $this->drain();
        $config = json_decode(file_get_contents(base_path('tests/Fixtures/b04-legacy-v2-config.json')), true, flags: JSON_THROW_ON_ERROR);
        DB::table('chapter_generation_runs')->where('id', $run->id)->update(['config' => PlanningJson::encode($config), 'input_hash' => PlanningJson::hash([$run->snapshot, $config])]);

        return $run->fresh();
    }

    /** 旧协议仍可校验和展示，新消息或迟到失败回调不能再执行它。 */
    public function test_legacy_artifacts_are_readable_but_not_executable(): void
    {
        $run = $this->legacyCandidate();
        app(ContentGenerationService::class)->assertFrozenSources($run);
        $before = $run->getRawOriginal();
        $job = new RunChapterStepJob($run->id, $run->invocation_id);
        $job->handle(app(ContentGenerationService::class), app(AiTextGenerationService::class), app(ProgressionChecker::class));
        $job->failed(null);
        $this->assertSame($before, $run->fresh()->getRawOriginal());
        $this->assertSame('awaiting_review', $run->stop_reason);
        Http::assertSentCount(3);
    }

    /** 旧候选通过唯一恢复入口转为新协议，重复操作不重复投递或改写父运行。 */
    public function test_legacy_recovery_reuses_fine_and_preserves_all_artifacts(): void
    {
        $parent = $this->legacyCandidate();
        $before = $parent->getRawOriginal();
        $version = ChapterVersion::sole()->getRawOriginal();
        $check = ChapterProgressionCheck::sole()->getRawOriginal();
        $service = app(ContentGenerationService::class);
        $next = $service->recover($parent->id, User::firstOrFail(), '明确授权旧候选的有限修订');
        $this->assertSame($next->id, $service->recover($parent->id, User::firstOrFail(), '重复点击')->id);
        $this->assertSame(4, Queue::pushed(RunChapterStepJob::class)->count());
        $this->assertSame(ContentExecutionContract::VERSION, $next->config['version']);
        $this->assertSame(7, $next->request_limit);
        $this->assertSame($parent->fine_stage_id, $next->fine_stage_id);
        $this->drain();
        $this->assertSame('awaiting_review', $next->fresh()->stop_reason);
        $this->assertSame(1, $next->fresh()->retry_count);
        $this->assertSame($before, $parent->fresh()->getRawOriginal());
        $this->assertSame($version, ChapterVersion::findOrFail($version['id'])->getRawOriginal());
        $this->assertSame($check, ChapterProgressionCheck::findOrFail($check['id'])->getRawOriginal());
        $this->assertSame(1, NovelStage::where('stage', 'fine_outline')->count());
        Http::assertSentCount(5);
    }

    /** CLI恢复和后台恢复共用服务，模型覆盖不改变全局设置。 */
    public function test_cli_recovery_and_rewrite_use_explicit_bounded_authorization(): void
    {
        $parent = $this->legacyCandidate();
        $settings = DB::table('settings')->get()->toJson();
        $this->artisan('app:continue-content', ['run' => $parent->id, '--recover' => true, '--rewrite' => true,
            '--model' => 'gpt-4.1', '--max-requests' => 4, '--reason' => '明确授权独立整章候选'])->assertSuccessful();
        $next = ChapterGenerationRun::latest('id')->firstOrFail();
        $this->assertSame('draft', $next->next_step);
        $this->assertSame(4, $next->request_limit);
        $this->drain();
        $this->assertSame('awaiting_review', $next->fresh()->stop_reason);
        $this->assertSame(2, $next->fresh()->requests_used);
        $this->assertSame($settings, DB::table('settings')->get()->toJson());
        $this->assertSame('gpt-4.1', $next->config['model']);
        Http::assertSentCount(5);
    }

    /** 合法恢复之后篡改祖先正文，必须在付费前停止。 */
    public function test_recovery_source_tampering_is_rejected_before_http(): void
    {
        $parent = $this->legacyCandidate();
        $next = app(ContentGenerationService::class)->recover($parent->id, User::firstOrFail(), '隔离来源保护');
        DB::table('chapter_versions')->where('id', $next->source_version_id)->update(['body' => '篡改来源']);
        $this->drain();
        $this->assertSame('invalid_contract', $next->fresh()->stop_reason);
        $this->assertSame(0, $next->fresh()->requests_used);
        Http::assertSentCount(3);
    }

    /** 绑定检查或受检版本被改动时，全文核对不能签出验收回执。 */
    public function test_reading_rejects_mismatched_check(): void
    {
        $run = $this->start();
        $this->drain();
        DB::table('chapter_progression_checks')->update(['body_hash' => str_repeat('0', 64)]);
        $this->expectException(InvalidArgumentException::class);
        app(ContentGenerationService::class)->recordReading($run->id, User::firstOrFail(), true, ['不能接受错误摘要']);
    }

    /** 新长文任务只消费专用连接，普通队列的原超时边界保持。 */
    public function test_queue_timeout_order_is_explicit(): void
    {
        $this->start();
        $job = Queue::pushed(RunChapterStepJob::class)->first();
        $this->assertSame('redis_content_acceptance', $job->connection);
        $this->assertSame('content-acceptance', $job->queue);
        $this->assertSame(330, $job->timeout);
        $this->assertSame(360, config('queue.connections.redis_content_acceptance.retry_after'));
        $this->assertSame(75, (new RunChapterStepJob(1, 'old'))->timeout);
        // 最长扩展请求必须先于任务超时结束，任务超时又必须先于消息重新可见。
        $retryAfter = config('queue.connections.redis_content_acceptance.retry_after');
        foreach ([new AdvanceProductionRunJob(1), new PrepareChapterSubmissionJob(1, 'submission'), new FormalRevisionStepJob(1, 'suggest'), new RunChapterStepJob(1, 'new', true)] as $longJob) {
            $this->assertSame('redis_content_acceptance', $longJob->connection);
            $this->assertGreaterThan(TextRequestOptions::EXTENDED_TIMEOUT_SECONDS, $longJob->timeout);
            $this->assertLessThan($retryAfter, $longJob->timeout);
        }
    }

    /** 投递失败保持零调用，可在原授权内明确继续，不伪造未知费用。 */
    public function test_dispatch_failure_is_not_a_paid_unknown_request(): void
    {
        $run = $this->start(false);
        Queue::pushed(RunChapterStepJob::class)->first()->failed(null);
        $this->assertSame('dispatch_failed', $run->fresh()->stop_reason);
        $this->assertSame(0, CostLog::count());
        $this->assertSame(0, $run->fresh()->requests_used);
        app(ContentGenerationService::class)->continue($run->id, reason: '恢复未发送的投递');
        $this->drain();
        $this->assertSame('awaiting_review', $run->fresh()->stop_reason);
        Http::assertSentCount(2);
    }

    /** 额度暂停后明确加额，已完成细纲不得重新请求。 */
    public function test_resume_reuses_completed_fine_without_resetting_budget(): void
    {
        $run = $this->start();
        Queue::pushed(RunChapterStepJob::class)->first()->handle(app(ContentGenerationService::class), app(AiTextGenerationService::class), app(ProgressionChecker::class));
        $this->consumed = 1;
        $fine = $run->fresh()->fine_stage_id;
        $novel = $run->chapter->novel;
        $novel->update(['max_execution_count' => $novel->fresh()->execution_count]);
        $this->drain();
        $this->assertSame('execution_limit', $run->fresh()->stop_reason);
        app(ContentGenerationService::class)->continue($run->id, executionLimit: 11, reason: '明确补足原授权剩余总额度');
        $this->drain();
        $this->assertSame('awaiting_review', $run->fresh()->stop_reason);
        $this->assertSame($fine, $run->fresh()->fine_stage_id);
        $this->assertSame(3, $run->fresh()->requests_used);
        $this->assertSame(9, $run->fresh()->request_limit);
        Http::assertSentCount(3);
    }

    /** 全局设置变化不影响已启动运行冻结的模型和温度。 */
    public function test_started_model_and_temperature_are_frozen(): void
    {
        $run = $this->start();
        $settings = app(GeneralSettings::class);
        $settings->default_model = 'different-model';
        $settings->temperature = 0.1;
        $settings->save();
        $this->drain();
        $this->assertSame('awaiting_review', $run->fresh()->stop_reason);
        $this->assertSame([$run->config['model']], CostLog::distinct()->pluck('requested_model')->all());
        $this->assertSame('different-model', app(GeneralSettings::class)->default_model);
        Http::assertSentCount(3);
    }

    /** 开发入口不启动调度器与队列消费者，它们由本机常驻服务运行，避免两套进程重复领取任务。 */
    public function test_local_development_does_not_duplicate_resident_workers(): void
    {
        $previous = app()['env'];
        app()->instance('env', 'local');
        try {
            (new AppServiceProvider(app()))->boot();
            $commands = collect(DevCommands::commands());
            $this->assertSame([], $commands->whereIn('name', ['queue', 'content', 'exports', 'schedule'])->pluck('name')->all());
            $this->assertEmpty($commands->filter(fn (array $command): bool => str_contains($command['command'], 'queue:') || str_contains($command['command'], 'schedule:'))->all());
            Http::assertNothingSent();
        } finally {
            app()->instance('env', $previous);
        }
    }

    /** 通用指令不能携带验收样本的角色、地点和事件假设。 */
    public function test_v14_instructions_have_no_acceptance_story_assumptions(): void
    {
        foreach (['fine', 'draft', 'revise', 'check'] as $step) {
            foreach (['守灯人', '海鸥', '灯塔', '访客'] as $word) {
                $this->assertStringNotContainsString($word, ContentExecutionContract::instructions($step));
            }
        }
        $this->assertFalse(method_exists(TextRequestOptions::class, 'continuationChapter'));
        $this->assertFalse(method_exists(TextRequestOptions::class, 'chapter'));
    }

    /** 业务拒绝有明确页面通知，不创建章节或发送请求。 */
    public function test_backend_source_rejection_has_clear_notification(): void
    {
        $novel = B04ContentTest::readyNovel();
        DB::table('novel_outline_chapters')->where('chapter_number', 1)->update(['title' => '隔离篡改来源']);
        Livewire::test(ViewNovel::class, ['record' => $novel->id])->callAction('generateFirstChapter', [
            'request_limit' => 5, 'reason' => '来源无效应拒绝', 'accept_request' => true])->assertNotified('首章操作未执行');
        $this->assertSame(0, $novel->chapters()->count());
        Http::assertNothingSent();
    }

    /** B08在正文HTTP返回前请求暂停，保留该步结果并在原额度内继续。 */
    public function test_b08_pause_after_fine_result_and_resume_remaining_steps(): void
    {
        $run = $this->start();
        Http::fake(['*' => function (Request $request) use ($run) {
            app(RunControlService::class)->pause($run->chapter->novel_id, auth()->user(), 'B08在途暂停');

            return Http::response(B04ContentTest::validResponse($request));
        }]);
        app(ContentExecutionService::class)->runStep($run->id, $run->invocation_id, app(AiTextGenerationService::class));
        $run->refresh();
        $this->assertSame('paused', $run->status);
        $this->assertSame('user_paused', $run->stop_reason);
        $this->assertSame(1, $run->requests_used);
        $this->assertNotNull($run->plan_data);
        $this->assertSame('completed', NovelStage::findOrFail($run->fine_stage_id)->status->value);
        app(ContentGenerationService::class)->continue($run->id, reason: 'B08继续', authorId: auth()->id());
        $this->assertSame('pending', $run->fresh()->status);
        $this->assertFalse($run->chapter->novel->fresh()->pause_requested);
        $this->assertSame(1, $run->fresh()->requests_used);
    }
}
