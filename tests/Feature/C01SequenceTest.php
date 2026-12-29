<?php

namespace Tests\Feature;

use App\Enums\NovelStatus;
use App\Enums\Stage;
use App\Filament\Resources\Novels\Pages\ConfirmSettingVersion;
use App\Filament\Resources\Novels\Pages\CreateNovel;
use App\Filament\Resources\Novels\Pages\EditChapterDraft;
use App\Filament\Resources\Novels\Pages\FormalRevisions;
use App\Filament\Resources\Novels\Pages\ManageBaselines;
use App\Filament\Resources\Novels\Pages\StorySummaryPlan;
use App\Filament\Resources\Novels\Pages\ViewChapterContent;
use App\Filament\Resources\Novels\Pages\ViewForeshadows;
use App\Filament\Resources\Novels\Pages\ViewNovel;
use App\Filament\Resources\Novels\Pages\ViewOutlinePlan;
use App\Jobs\AdvanceProductionRunJob;
use App\Jobs\FormalRevisionStepJob;
use App\Jobs\GenerateStorySummariesJob;
use App\Models\CanonicalBaseline;
use App\Models\CanonicalCommit;
use App\Models\Chapter;
use App\Models\ChapterEventExtraction;
use App\Models\ChapterGenerationRun;
use App\Models\ChapterProgressionCheck;
use App\Models\ChapterSubmissionRun;
use App\Models\ChapterSubmissionValidation;
use App\Models\ChapterVersion;
use App\Models\ContextManifest;
use App\Models\CostLog;
use App\Models\Foreshadow;
use App\Models\ForeshadowEvidence;
use App\Models\FormalRevision;
use App\Models\ModelPrice;
use App\Models\Novel;
use App\Models\NovelStage;
use App\Models\OutlineChapterRevision;
use App\Models\ProductionRun;
use App\Models\StoryEvent;
use App\Models\StoryStructureVersion;
use App\Models\StorySummary;
use App\Models\User;
use App\Services\Ai\AiTextGenerationService;
use App\Services\Pipeline\CanonicalBaselines;
use App\Services\Pipeline\CanonicalChapterContext;
use App\Services\Pipeline\ChapterHandoff;
use App\Services\Pipeline\ChapterSubmissionService;
use App\Services\Pipeline\ContentExecutionService;
use App\Services\Pipeline\ContentGenerationService;
use App\Services\Pipeline\ContextBuilder;
use App\Services\Pipeline\ForeshadowLedger;
use App\Services\Pipeline\FormalBodyEdit;
use App\Services\Pipeline\FormalChapterExport;
use App\Services\Pipeline\FormalRevisionContract;
use App\Services\Pipeline\FormalRevisionService;
use App\Services\Pipeline\LegacyContentSources;
use App\Services\Pipeline\ManualContentDrafts;
use App\Services\Pipeline\MasterOutline;
use App\Services\Pipeline\NovelBudget;
use App\Services\Pipeline\NovelProgressQuery;
use App\Services\Pipeline\OpenItemLedger;
use App\Services\Pipeline\OutlineGenerationService;
use App\Services\Pipeline\OutlineRevisions;
use App\Services\Pipeline\PlanningJson;
use App\Services\Pipeline\ProductionRunService;
use App\Services\Pipeline\StoryProfile;
use App\Services\Pipeline\StoryStateReplay;
use App\Services\Pipeline\StorySummaries;
use App\Services\Pipeline\StyleSignals;
use App\Settings\GeneralSettings;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

/** 连续十章通过真实服务编排，隔离供应商响应不代表文学质量验收。 */
class C01SequenceTest extends TestCase
{
    use DatabaseMigrations;

    /** 专项验证供应商实际收到的到期伏笔，默认不改变其他场景。 */
    private bool $assertForeshadows = false;

    /** 第三章事件提取持续返回供应商错误，验证提交失败后的整章重写入口。 */
    private bool $failThirdExtraction = false;

    /** 在第五章模拟独立评审拒绝，验证提交边界。 */
    private bool $rejectFifthReview = false;

    /** 第四章推进检查持续不通过，验证正文停下后重新规划细纲的恢复入口。 */
    private bool $failFourthCheck = false;

    /** 第九章首次提取制造硬校验失败，验证恢复保持既有总额度。 */
    private bool $rejectNinthExtraction = false;

    /** D01 伏笔故障注入：omit_payoff 不报告回收，early_payoff 在窗口前一章报告回收。 */
    private ?string $foreshadowFault = null;

    /** 模拟旧60秒规划请求失败，验证新尝试等待时间独立冻结。 */
    private bool $rejectFirstOutline = false;

    /** 仅首次规划模拟结果未知，后续请求使用正常隔离响应。 */
    private bool $unknownFirstOutline = false;

    private int $unknownOutlineAttempts = 0;

    /** 第一次摘要请求结果未知。 */
    private bool $unknownFirstSummary = false;

    private int $unknownSummaryAttempts = 0;

    /** 正式稿修订核对的假结果：equivalent、not_equivalent，或 new_facts（声称等价但列出新增事实）。 */
    private string $formalVerdict = 'equivalent';

    /** 下一次生成建议应带上上次核对失败结论。 */
    private bool $expectRejectedCheck = false;

    /** 仅迁移项目业务表。 */
    protected function migrateFreshUsing(): array
    {
        return ['--path' => ['database/migrations', 'database/settings']];
    }

    /** 每个测试禁止外网；所有请求依然经过统一记账入口。 */
    protected function setUp(): void
    {
        parent::setUp();
        // 此组验证Terra协议，显式设置测试默认模型，不依赖生产十章硬编码。
        $settings = app(GeneralSettings::class);
        $settings->default_model = 'gpt-6.1-terra';
        $settings->save();
        Queue::fake();
        Http::preventStrayRequests();
        config(['ai.providers.openai.key' => 'sk-b10-isolated', 'ai.providers.openai.url' => 'https://api.openai.com/v1']);
        Http::fake(['*' => function (Request $request) {
            $this->assertSame(0, DB::transactionLevel());
            $this->assertSame('gpt-6.1-terra', $request['model']);
            $this->assertArrayNotHasKey('temperature', $request->data());
            $this->assertSame(['effort' => 'low'], $request['reasoning']);
            $this->assertSame(['effort' => 'low'], CostLog::latest('id')->firstOrFail()->request_parameters['reasoning']);
            $log = CostLog::latest('id')->firstOrFail();
            // C04清单与供应商实际载荷逐字一致，生成和提交准备均走统一入口。
            if (isset($log->request_parameters['context_manifest_id'])) {
                $manifest = ContextManifest::findOrFail($log->request_parameters['context_manifest_id']);
                $this->assertSame($manifest->document['user_prompt'], self::requestPrompt($request));
                $this->assertSame($manifest->document_hash, PlanningJson::hash($manifest->document));
                $this->assertSame($manifest->document['system_prompt'], self::requestSystem($request));
                $this->assertSame(PlanningJson::hash($manifest->document['response_schema']), PlanningJson::hash($request['text']['format']['schema']));
            }
            $version = $log->request_parameters['schema_version'];
            if ($version === 'b02-setting-v1') {
                $data = B02SettingTest::setting();
            } elseif ($version === 'b10-setting-decision-v1') {
                $data = ['setting' => [...B02SettingTest::setting(), 'open_questions' => []], 'answers' => ['来信不能改变已经发生的过去。']];
            } elseif ($version === MasterOutline::VERSION) {
                $data = B03OutlineTest::masterOutline($log->request_parameters['total']);
            } elseif ($version === StorySummaries::VERSION) {
                if ($this->unknownFirstSummary) {
                    $this->unknownSummaryAttempts++;
                    if ($this->unknownSummaryAttempts >= 2) {
                        $this->unknownFirstSummary = false;
                    }
                    throw new ConnectionException('隔离摘要结果未知');
                }
                $data = ['summary' => '第'.$log->request_parameters['summary']['start'].'至'.$log->request_parameters['summary']['end'].'章：主角找到原档，当众对质。', 'ending_state' => '拿到新线索', 'carry_over' => ['篡改者还没露面']];
            } elseif ($version === MasterOutline::DETAIL_VERSION) {
                $data = B03OutlineTest::volumeDetail($log->request_parameters['volume']['start'], $log->request_parameters['volume']['end']);
            } elseif ($version === 'b03-outline-v1') {
                if ($this->unknownFirstOutline) {
                    $this->unknownOutlineAttempts++;
                    if ($this->unknownOutlineAttempts >= 2) {
                        $this->unknownFirstOutline = false;
                    }
                    throw new ConnectionException('隔离规划结果未知');
                }
                if ($this->rejectFirstOutline) {
                    $this->rejectFirstOutline = false;

                    return Http::response(['error' => ['message' => '隔离规划失败']], 400);
                }
                // 按请求范围返回批次，支持超过十章的目标；原十章场景仍是1至10章。
                $range = $log->request_parameters['range'];
                $data = B03OutlineTest::batch($range['start'], $range['end'], $range['total']);
            } elseif ($version === FormalRevisionContract::VERSION) {
                $data = $this->formalRevisionResponse($request, $log);
            } elseif (isset($log->request_parameters['purpose'])) {
                if ($this->assertForeshadows) {
                    $payload = self::requestPayload($request, '冻结提交输入：');
                    $this->assertCount(3, $payload['foreshadow_context']['items']);
                    $this->assertSame([true, true, true], array_column($payload['foreshadow_context']['items'], 'must_address'));
                }
                if ($log->request_parameters['purpose'] === 'ledger') {
                    // 待核台账：首章新开一项，第2章以证据确认；台账请求共享资料前置，带台账Schema与专用指令。
                    $submitted = self::requestPayload($request, '冻结提交输入：');
                    $audit = $log->request_parameters['prompt_audit'];
                    $this->assertSame(['open_items'], array_keys($audit['response_schema']['properties']));
                    $this->assertStringContainsString('顶层只含open_items', $audit['system_prompt']);
                    $this->assertStringContainsString('"open_items"', ContextBuilder::splitShared(self::requestPrompt($request))[0]);
                    $submission = ChapterSubmissionRun::findOrFail($log->request_parameters['submission_run_id']);
                    $data = ['open_items' => match ($submission->chapter->number) {
                        1 => [['action' => 'open', 'item_id' => '', 'claim' => '隔离待核：来信笔迹是否为师父所写', 'evidence_ids' => ['p1']]],
                        2 => [['action' => 'confirm', 'item_id' => $submitted['open_items']['pending'][0]['id'], 'claim' => '隔离核实：笔迹确为师父所写', 'evidence_ids' => ['p1']]],
                        // 第3章揭示一条关键事实，第6章换个说法再揭示：重放时并入第3章的揭示。
                        3 => [['action' => 'reveal', 'item_id' => '', 'claim' => '林澈在航海图夹层里取出师父手写的旧航线草图，日期是沉船前三天。', 'evidence_ids' => ['p1']]],
                        6 => [['action' => 'reveal', 'item_id' => '', 'claim' => '航海图夹层里取出的师父手写旧航线草图，日期在沉船前三天。', 'evidence_ids' => ['p1']]],
                        // 第5章换个说法再报同一问题：程序重放时并入第4章的事项并留痕。
                        4 => [['action' => 'open', 'item_id' => '', 'claim' => '旧灯塔那把铜钥匙当年交给了谁保管，尚待核实。', 'evidence_ids' => ['p1']]],
                        5 => [['action' => 'open', 'item_id' => '', 'claim' => '那把旧灯塔铜钥匙当年到底交给谁保管，仍待查证。', 'evidence_ids' => ['p1']]],
                        default => [],
                    }];
                } elseif ($log->request_parameters['purpose'] === 'review') {
                    // 冻结了台账的评审必须把“待核写成已确认”列为阻断规则。
                    if (array_key_exists('open_items', self::requestPayload($request, '冻结提交输入：'))) {
                        $this->assertStringContainsString('待核事项：open_items.pending', $log->request_parameters['prompt_audit']['system_prompt']);
                    }
                    $submission = ChapterSubmissionRun::findOrFail($log->request_parameters['submission_run_id']);
                    $reject = $this->rejectFifthReview && $submission->chapter->number === 5;
                    $data = ['review' => ['verdict' => $reject ? 'needs_revision' : 'pass', 'summary' => '隔离评审通过', 'evidence_ids' => ['p1'], 'findings' => $reject ? [ChapterSubmissionTest::hardDefectFinding($submission)] : []]];
                } else {
                    $submission = ChapterSubmissionRun::findOrFail($log->request_parameters['submission_run_id']);
                    if ($this->failThirdExtraction && $submission->chapter->number === 3) {
                        return Http::response(['error' => ['message' => '隔离提取失败']], 400);
                    }
                    $data = ['events' => [['key' => 'event-1', 'event_type' => 'observation', 'narrative_order' => 1,
                        'actor_ref' => array_key_first($submission->snapshot['entity_catalog']), 'target_refs' => [], 'time_scope' => 'present',
                        'fact_category' => 'objective_confirmed', 'summary' => '隔离观察', 'evidence_ids' => ['p1'], 'state_changes' => []]]];
                    if ($this->rejectNinthExtraction && $submission->chapter->number === 9) {
                        // 作者隐藏真相写成已发生事实：任何严格度都由确定性验证阻断（人物陈述标成客观确认在宽松书会被改记，不再适合作为阻断样例）。
                        $data['events'][0]['fact_category'] = 'author_hidden_truth';
                        $this->rejectNinthExtraction = false;
                    }
                    // 长程伏笔：按冻结上下文的义务报告埋设、强化与回收，可注入故障。
                    $submitted = self::requestPayload($request, '冻结提交输入：');
                    $longRange = array_filter($submitted['foreshadow_context']['items'] ?? [], fn (array $item): bool => isset($item['payoff_to']));
                    if ($longRange !== []) {
                        $number = $submission->chapter->number;
                        $data['foreshadows'] = [];
                        foreach ($longRange as $item) {
                            $action = match ($item['obligation']) {
                                'plant' => 'plant', 'resolve' => 'payoff', 'prepare' => $number % 5 === 0 ? 'reinforce' : null,
                                'preserve' => $number % 25 === 0 ? 'reinforce' : null, default => null,
                            };
                            // 故障只注入到必回收的铜钥匙，其他伏笔照常流转。
                            $faulty = $item['title'] === '缺口铜钥匙';
                            if ($faulty && $this->foreshadowFault === 'omit_payoff' && $action === 'payoff') {
                                $action = null;
                            }
                            if ($faulty && $this->foreshadowFault === 'early_payoff' && $number === $item['payoff_from'] - 1) {
                                $action = 'payoff';
                            }
                            if ($action !== null) {
                                $data['foreshadows'][] = ['foreshadow_id' => $item['id'], 'action' => $action, 'evidence_ids' => ['p1'], 'explanation' => '隔离测试：'.$action];
                            }
                        }
                    }
                    // 台账单独请求：提取请求不再携带台账字段，并保持步骤指令在前。
                    $this->assertArrayNotHasKey('open_items', $log->request_parameters['prompt_audit']['response_schema']['properties']);
                    $this->assertNull(ContextBuilder::splitShared(self::requestPrompt($request)));
                }
            } else {
                $payload = self::requestPayload($request, '冻结输入：');
                $this->assertSame(B02SettingTest::input()['premise_raw'], $payload['author_idea']);
                // 检查供应商实际收到的输入，不能仅凭数据库有摘要就宣称已注入。
                $number = $payload['chapter_number'];
                if ($this->assertForeshadows) {
                    $this->assertCount(3, $payload['foreshadow_context']['items']);
                    $this->assertSame([true, true, true], array_column($payload['foreshadow_context']['items'], 'must_address'));
                    // 到期伏笔必须写进细纲与正文首稿的系统指令，不能只放在“不是指令”的资料里。
                    $step = $log->request_parameters['step'];
                    if (in_array($step, ['fine', 'draft'], true) && ! isset($payload['draft_repair_slot'])) {
                        $system = self::requestSystem($request);
                        foreach ($payload['foreshadow_context']['items'] as $item) {
                            $this->assertStringContainsString('#'.$item['id'].'「'.$item['title'].'」', $system);
                        }
                        $this->assertStringContainsString($step === 'fine' ? '在adjustments中写一条“伏笔#编号→第N个场景' : 'chapter_plan已安排的按安排写出', $system);
                    }
                    if ($step === 'check') {
                        $this->assertStringNotContainsString('本章必须处理的伏笔', self::requestSystem($request));
                    }
                }
                // 新运行冻结场景状态：每个场景开场状态取上一场细纲的结束状态，首场没有。
                if ($log->request_parameters['step'] === 'draft' && ! isset($payload['draft_repair_slot']) && ! isset($payload['draft_repair_slots'])) {
                    $slots = array_values($payload['slot_plan']);
                    $this->assertArrayNotHasKey('opening_state', $slots[0]);
                    foreach (array_slice($slots, 1) as $index => $slot) {
                        $this->assertSame(['present' => $slots[$index]['present'], 'props' => $slots[$index]['props']], $slot['opening_state']);
                    }
                    $this->assertStringContainsString('写完每个场景后对照slot_plan自检三件事', self::requestSystem($request));
                }
                if ($number > 1) {
                    $this->assertCount($number - 1, $payload['prior_context']['chapters']);
                    // 前文状态序号来自活动基线上一章提交；基线切换后不再等于章号减一。
                    $this->assertSame(app(CanonicalBaselines::class)->activeStateBefore(Novel::findOrFail($log->novel_id), $number), $payload['prior_context']['prior_state_version']);
                }
                $response = B04ContentTest::validResponse($request);
                if (($log->request_parameters['step'] ?? null) === 'fine') {
                    $data = B04ContentTest::fine();
                    $data['scenes'][0]['action'] = '读取来信并当场核对可验证信息，确认守夜没有外人闯入';
                    $ids = array_column($payload['progression_points'], 'id');
                    foreach ($data['scenes'] as &$scene) {
                        $scene['point_ids'] = $ids;
                    }
                    unset($scene);
                    $data['hook_transition']['point_ids'] = $ids;
                    $response['output'][0]['content'][0]['text'] = PlanningJson::encode($data);
                }
                if ($this->failFourthCheck && $number === 4 && ($log->request_parameters['step'] ?? null) === 'check') {
                    $data = json_decode($response['output'][0]['content'][0]['text'], true);
                    $data['hook'] = [...$data['hook'], 'met' => false, 'reason' => '隔离：章末钩子没有写到'];
                    $data['points'] = array_map(fn (array $point): array => [...$point, 'met' => false], $data['points']);
                    $response['output'][0]['content'][0]['text'] = PlanningJson::encode($data);
                }

                return Http::response($response);
            }

            $response = B02SettingTest::response(PlanningJson::encode($data));
            $response['model'] = $request['model'].'-2025-04-14';

            return Http::response($response);
        }]);
    }

    /** 仅在已确认的内存库清理不可变夹具。 */
    protected function tearDown(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        // 预算与单价只在内存库清理，迁移回滚保护保持开启。
        DB::table('cost_logs')->update(['reserved_cost' => null, 'reserved_currency' => null]);
        DB::table('novels')->update(['budget_amount' => null, 'budget_currency' => null, 'creative_brief' => null]);
        DB::table('model_prices')->delete();
        // 续写运行引用前序运行，先解除引用再清理内存夹具。
        DB::table('production_runs')->update(['predecessor_id' => null]);
        DB::table('production_runs')->delete();
        B04ContentTest::clearFixtures();
        parent::tearDown();
    }

    /** 十章顺序提交，每次后文只冻结此前正式事件；重复消息不重复请求。 */
    public function test_ten_chapters_commit_in_order_with_frozen_prior_context(): void
    {
        $this->assertForeshadows = true;
        $service = app(ProductionRunService::class);
        $run = $service->start([...B02SettingTest::input(), 'chapter_length_policy' => ['min_characters' => 20, 'max_characters' => 300]], User::factory()->create(), true, false, chapterLimit: 10);
        // 在生成首章前登记三条计划，验证所有十章的真实请求路径持续携带未完成义务。
        foreach (range(1, 3) as $index) {
            app(ForeshadowLedger::class)->plan(Novel::findOrFail($run->novel_id), User::firstOrFail(), '隔离伏笔'.$index, '后续回收线索', 1, 5, (string) Str::uuid7());
        }
        for ($i = 0; $i < 100 && $run->status === 'pending'; $i++) {
            $run = $service->advance($run->id);
        }
        $this->assertSame('completed', $run->status, $run->error ?? '');
        $this->assertSame(10, Novel::findOrFail($run->novel_id)->chapters_done);
        $this->assertSame(range(1, 10), Chapter::orderBy('number')->pluck('number')->all());
        $this->assertSame(range(1, 10), CanonicalCommit::orderBy('state_version')->pluck('state_version')->all());
        $this->assertSame(10, CanonicalCommit::distinct()->count('idempotency_key'));
        $this->assertCount(10, $run->artifacts['chapters']);
        foreach (ChapterGenerationRun::orderBy('id')->get() as $body) {
            $number = $body->chapter->number;
            if ($number > 1) {
                $context = $body->snapshot['prior_context'];
                $this->assertCount($number - 1, $context['chapters']);
                $this->assertSame(range(1, $number - 1), array_column($context['chapters'], 'number'));
                $this->assertSame(PlanningJson::hash($context), PlanningJson::hash(app(CanonicalChapterContext::class)->build(Novel::findOrFail($run->novel_id), $number)));
                $this->assertSame('objective_confirmed', $context['chapters'][0]['events'][0]['fact_category']);
            }
        }
        // 台账沿正式提交链重放：第2章看到首章新开的待核项，第3章起它转为已核结论；各章冻结值与重放结果一致。
        $novel = Novel::findOrFail($run->novel_id);
        $snapshots = ChapterGenerationRun::orderBy('id')->get()->mapWithKeys(fn (ChapterGenerationRun $body): array => [$body->chapter->number => $body->snapshot['open_items']]);
        $first = CanonicalCommit::where('chapter_number', 1)->sole();
        $this->assertSame([], $snapshots[1]['pending']);
        $this->assertSame([['id' => 'open-'.$first->id.'-1', 'claim' => '隔离待核：来信笔迹是否为师父所写', 'opened_chapter' => 1, 'status' => 'pending', 'quote' => $snapshots[2]['pending'][0]['quote']]], $snapshots[2]['pending']);
        $this->assertNotNull($snapshots[2]['pending'][0]['quote']);
        $this->assertSame([], $snapshots[3]['pending']);
        $fourth = CanonicalCommit::where('chapter_number', 4)->sole();
        $this->assertSame(['open-'.$fourth->id.'-1'], array_column($snapshots[6]['pending'], 'id'));
        $this->assertSame([5], $snapshots[6]['pending'][0]['repeated_in']);
        $this->assertArrayNotHasKey('repeated_in', $snapshots[5]['pending'][0]);
        // 已揭示事实从下一章起进入共享资料，后续重复揭示并入原条目。
        $third = CanonicalCommit::where('chapter_number', 3)->sole();
        $this->assertSame([], $snapshots[3]['revealed']);
        $this->assertSame([['id' => 'reveal-'.$third->id.'-1', 'fact' => '林澈在航海图夹层里取出师父手写的旧航线草图，日期是沉船前三天。', 'chapter' => 3, 'quote' => $snapshots[4]['revealed'][0]['quote']]], $snapshots[4]['revealed']);
        $this->assertSame([6], $snapshots[7]['revealed'][0]['repeated_in']);
        $this->assertCount(1, $snapshots[7]['revealed']);
        $this->assertSame(['confirmed', '隔离核实：笔迹确为师父所写', 2], [$snapshots[3]['resolved'][0]['status'], $snapshots[3]['resolved'][0]['conclusion'], $snapshots[3]['resolved'][0]['resolved_chapter']]);
        foreach ($snapshots as $number => $ledger) {
            $this->assertSame(PlanningJson::hash($ledger), PlanningJson::hash(app(OpenItemLedger::class)->context($novel, $number)));
        }
        // 新书多一次全书大纲请求和一次第一卷细卷纲请求。
        $this->assertSame(65, $service->requestCount($run));
        $service->advance($run->id);
        // 新书多一次全书大纲请求。
        $this->assertSame(65, $service->requestCount($run));
        $this->assertSame(10, CanonicalCommit::count());
        // C02从真实提交服务产物回放第五章，不能包含后五章事件。
        $replay = app(StoryStateReplay::class)->atChapter(Novel::findOrFail($run->novel_id), 5);
        $this->assertSame(5, $replay['state_version']);
        $this->assertSame(5, max(array_column($replay['events'], 'chapter')));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::findOrFail($run->author_id));
        $page = Livewire::test(ViewChapterContent::class, ['record' => $run->novel_id]);
        $page->callAction('selectChapter', data: ['number' => 5])->assertSet('chapterNumber', 5);
        $this->assertSame(5, $page->instance()->run()->chapter->number);
        $this->assertSame(5, $page->instance()->submission()->chapter->number);
        $page->callAction('selectChapter', data: ['number' => 10])->assertSet('chapterNumber', 10);
        $this->assertSame(10, $page->instance()->submission()->chapter->number);

        // 仅修改内存副本模拟伪造前文，正式历史保持不变且来源校验必须拒绝。
        $body = ChapterGenerationRun::whereHas('chapter', fn ($query) => $query->where('number', 5))->firstOrFail();
        $snapshot = $body->snapshot;
        $snapshot['prior_context']['chapters'][0]['events'][0]['summary'] = '伪造前文';
        $body->snapshot = $snapshot;
        $this->expectException(InvalidArgumentException::class);
        app(LegacyContentSources::class)->assertPlanningSources($body);

    }

    /** 推进自动运行直至停止，返回最终状态。 */
    private function drain(ProductionRun $run): ProductionRun
    {
        $service = app(ProductionRunService::class);
        for ($i = 0; $i < 200 && $run->status === 'pending'; $i++) {
            $run = $service->advance($run->id);
        }

        return $run;
    }

    /** O2：前十章完成后授权第11～20章，同一本书两次运行顺序提交，旧提交键与回放不受影响。 */
    public function test_completed_ten_chapter_run_extends_to_chapters_eleven_to_twenty(): void
    {
        $service = app(ProductionRunService::class);
        $author = User::factory()->create();
        $first = $this->drain($service->start([...B02SettingTest::input(), 'target_chapters' => 20, 'chapter_length_policy' => ['min_characters' => 20, 'max_characters' => 300]], $author, true, false, chapterLimit: 10));
        $this->assertSame('completed', $first->status, $first->error ?? '');
        $keys = CanonicalCommit::orderBy('state_version')->pluck('idempotency_key')->all();
        $replayTen = PlanningJson::hash(app(StoryStateReplay::class)->atChapter(Novel::findOrFail($first->novel_id), 10)['state']);
        $baseline = CostLog::count();

        $second = $service->extend($first->novel_id, $author, 10, null, '隔离续写第11至20章', false);
        $this->assertSame([11, 20, $first->id, 'content'], [$second->start_chapter, $second->chapter_limit, $second->predecessor_id, $second->step]);
        $this->assertSame(11, $second->artifacts['chapter_number']);
        $second = $this->drain($second);
        $this->assertSame('completed', $second->status, $second->error ?? '');
        $novel = Novel::findOrFail($first->novel_id);
        $this->assertSame([20, 20], [$novel->chapters_done, $novel->state_version]);
        $this->assertSame(range(1, 20), CanonicalCommit::orderBy('state_version')->pluck('state_version')->all());
        $this->assertSame($keys, CanonicalCommit::orderBy('state_version')->limit(10)->pluck('idempotency_key')->all());
        $this->assertSame($replayTen, PlanningJson::hash(app(StoryStateReplay::class)->atChapter($novel, 10)['state']));
        $this->assertSame(CostLog::count() - $baseline, $service->requestCount($second));
        // 第11章起的正文冻结了全部正式前文，提交键只来自第二次授权。
        $eleven = ChapterGenerationRun::whereHas('chapter', fn ($query) => $query->where('number', 11))->firstOrFail();
        $this->assertCount(10, $eleven->snapshot['prior_context']['chapters']);
        $this->assertSame($second->chapterCommitKey(11), CanonicalCommit::where('state_version', 11)->value('idempotency_key'));
        $this->assertSame(2, ProductionRun::where('novel_id', $novel->id)->count());
    }

    /** O2：续写授权的范围、目标章数、在途运行与单次上限均被拒绝；授权冻结后范围外章号不能派生提交键。 */
    public function test_extension_guards(): void
    {
        $service = app(ProductionRunService::class);
        $author = User::factory()->create();
        $run = $this->drain($service->start([...B02SettingTest::input(), 'target_chapters' => 12, 'chapter_length_policy' => ['min_characters' => 20, 'max_characters' => 300]], $author, true, false, chapterLimit: 10));
        $this->assertSame('completed', $run->status, $run->error ?? '');
        foreach ([[11, null], [3, null], [0, null], [2, 'not-a-model']] as [$count, $model]) {
            try {
                $service->extend($run->novel_id, $author, $count, $model, '越界测试', false);
                $this->fail('续写范围'.$count.'应被拒绝');
            } catch (InvalidArgumentException) {
                $this->assertSame(1, ProductionRun::where('novel_id', $run->novel_id)->count());
            }
        }
        // 单次章数上限与每章预留执行次数来自通用设置。
        $settings = app(GeneralSettings::class);
        $settings->continuation_max_chapters = 1;
        $settings->save();
        try {
            $service->extend($run->novel_id, $author, 2, null, '超过设置的单次上限', false);
            $this->fail('超过设置的单次章数应被拒绝');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('单次续写授权为1至1章', $exception->getMessage());
        }
        $settings->continuation_max_chapters = 10;
        $settings->continuation_executions_per_chapter = 50;
        $settings->save();
        $used = Novel::findOrFail($run->novel_id)->execution_count;
        $next = $service->extend($run->novel_id, $author, 2, 'gpt-6.1-terra', '续写最后两章', false);
        $this->assertSame('gpt-6.1-terra', $next->frozenModel());
        $this->assertGreaterThanOrEqual($used + 100, Novel::findOrFail($run->novel_id)->max_execution_count);
        $this->expectException(InvalidArgumentException::class);
        $service->extend($run->novel_id, $author, 1, null, '在途运行不能重复授权', false);
    }

    /** O2：续写授权冻结起止章，范围外章号不能派生提交键，篡改范围会使授权校验失败。 */
    public function test_range_policy_is_frozen(): void
    {
        $service = app(ProductionRunService::class);
        $author = User::factory()->create();
        $run = $this->drain($service->start([...B02SettingTest::input(), 'target_chapters' => 20, 'chapter_length_policy' => ['min_characters' => 20, 'max_characters' => 300]], $author, true, false, chapterLimit: 10));
        $next = $service->extend($run->novel_id, $author, 3, null, '冻结范围', false);
        $next->assertDelegation($run->novel_id, $author->id);
        foreach ([10, 14] as $number) {
            try {
                $next->chapterCommitKey($number);
                $this->fail('第'.$number.'章不在授权范围');
            } catch (\LogicException) {
                $this->assertTrue(true);
            }
        }
        DB::table('production_runs')->where('id', $next->id)->update(['chapter_limit' => 20]);
        $this->expectException(\LogicException::class);
        $next->fresh()->assertDelegation($run->novel_id, $author->id);
    }

    /** O2：自动首章完成后，作者无需新授权即可手动逐章写到第3章，每章经过检查、评审、提取并由作者批准提交。 */
    public function test_manual_chapters_continue_after_completed_run(): void
    {
        $author = User::factory()->create();
        $run = $this->drain(app(ProductionRunService::class)->start([...B02SettingTest::input(), 'chapter_length_policy' => ['min_characters' => 20, 'max_characters' => 300]], $author, true, false));
        $this->assertSame('completed', $run->status, $run->error ?? '');
        foreach ([2, 3] as $number) {
            $novel = Novel::findOrFail($run->novel_id);
            $body = app(ContentGenerationService::class)->start($novel, $author, reason: '手动第'.$number.'章', chapterNumber: $number);
            for ($i = 0; $i < 10 && $body->status === 'pending'; $i++) {
                app(ContentExecutionService::class)->runStep($body->id, $body->invocation_id, app(AiTextGenerationService::class));
                $body->refresh();
            }
            $this->assertSame('awaiting_review', $body->stop_reason);
            $body = app(ContentExecutionService::class)->recordReading($body->id, $author, true, ['作者全文核对通过']);
            $submission = app(ChapterSubmissionService::class)->prepare($body->chapter->current_candidate_version_id, $author, $number - 1, '手动提交准备', dispatch: false);
            for ($i = 0; $i < 5 && $submission->status === 'pending'; $i++) {
                app(ChapterSubmissionService::class)->execute($submission->id, $submission->invocation_id, false);
                $submission->refresh();
            }
            $this->assertContains($submission->status, ['ready', 'awaiting_approval']);
            ChapterSubmissionTest::commit($submission, $author, array_column(ChapterEventExtraction::where('submission_run_id', $submission->id)->sole()->result['proposed_entities'], 'key'));
        }
        $novel = Novel::findOrFail($run->novel_id);
        $this->assertSame([3, 3], [$novel->chapters_done, $novel->state_version]);
        $this->assertSame(1, ProductionRun::where('novel_id', $novel->id)->count());
        $this->assertNull(ProductionRun::coveringChapter($novel->id, 2));
        $this->assertSame([1, 2, 3], CanonicalCommit::orderBy('state_version')->pluck('state_version')->all());
    }

    /** O2：工作台在运行完成后显示“生成下一章”和“继续自动生成”，续写动作建立冻结范围的新运行；运行在途时两者隐藏。 */
    public function test_novel_page_offers_next_chapter_and_extension(): void
    {
        $author = User::factory()->create();
        $run = $this->drain(app(ProductionRunService::class)->start([...B02SettingTest::input(), 'target_chapters' => 20, 'chapter_length_policy' => ['min_characters' => 20, 'max_characters' => 300]], $author, true, false, chapterLimit: 10));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($author);
        $page = Livewire::test(ViewNovel::class, ['record' => $run->novel_id])
            ->assertActionVisible('generateNextChapter')->assertActionVisible('extendProduction')
            ->callAction('extendProduction', ['count' => 3, 'model' => null, 'reason' => '后台续写验收', 'accept_request' => true])
            ->assertHasNoActionErrors();
        $next = ProductionRun::latestFor($run->novel_id);
        $this->assertSame([11, 13, 'pending'], [$next->start_chapter, $next->chapter_limit, $next->status]);
        Livewire::test(ViewNovel::class, ['record' => $run->novel_id])->assertActionDoesNotExist('generateNextChapter')->assertActionDoesNotExist('extendProduction');
    }

    /** 已执行过的假队列任务，避免重复处理同一消息。
     * @var list<object>
     */
    private array $handledJobs = [];

    /** 依次执行假队列中尚未处理的任务，任务内新投递的消息继续执行，直到队列为空。 */
    private function runQueuedJobs(): void
    {
        for ($round = 0; $round < 60; $round++) {
            $ran = false;
            foreach (Queue::pushedJobs() as $entries) {
                foreach ($entries as $entry) {
                    if (in_array($entry['job'], $this->handledJobs, true)) {
                        continue;
                    }
                    $this->handledJobs[] = $entry['job'];
                    app()->call([$entry['job'], 'handle']);
                    $ran = true;
                }
            }
            if (! $ran) {
                return;
            }
        }
    }

    /** 工作台进度卡片的当前标题。 */
    private function progressHeadline(Novel $novel): string
    {
        return app(NovelProgressQuery::class)->for($novel->fresh())['headline'];
    }

    /** O3 退出标准：新用户只按工作台提示和页面按钮，就能从建书走到第1章正式提交。 */
    public function test_new_user_reaches_first_formal_chapter_through_workbench(): void
    {
        $author = User::factory()->create();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($author);
        Livewire::test(CreateNovel::class)->fillForm([...B02SettingTest::input(), 'chapter_length_policy' => ['min_characters' => 20, 'max_characters' => 300], 'production_mode' => 'manual'])
            ->call('create')->assertHasNoFormErrors();
        $novel = Novel::sole();
        $this->runQueuedJobs();
        $this->assertSame('等你确认设定', $this->progressHeadline($novel));
        Livewire::test(ViewNovel::class, ['record' => $novel->id])->assertSee('● 设定确认')
            ->assertActionHasUrl('confirmSetting', ConfirmSettingVersion::getUrl(['record' => $novel->id]));
        Livewire::test(ConfirmSettingVersion::class, ['record' => $novel->id])
            ->fillForm(['answers' => [['answer' => '来信不能改变已经发生的过去。']], 'acknowledged' => true])->call('save')->assertHasNoFormErrors();
        $this->assertSame('可以生成大纲', $this->progressHeadline($novel));
        Livewire::test(ViewNovel::class, ['record' => $novel->id])
            ->callAction('generateOutline', ['confirmation_id' => $novel->settingConfirmations()->max('id'), 'accept_request' => true])->assertHasNoActionErrors();
        $this->runQueuedJobs();
        // 手动模式：全书大纲与分卷生成后暂停，作者审阅后继续生成章节大纲。
        $this->assertSame('全书大纲与分卷已生成', $this->progressHeadline($novel));
        Livewire::test(ViewNovel::class, ['record' => $novel->id])->callAction('continueOutline')->assertHasNoActionErrors();
        $this->runQueuedJobs();
        $this->assertSame('可以开始写作', $this->progressHeadline($novel));
        Livewire::test(ViewNovel::class, ['record' => $novel->id])->callAction('generateFirstChapter', ['accept_request' => true])->assertHasNoActionErrors();
        $this->runQueuedJobs();
        $this->assertSame('第1章：等你核对全文', $this->progressHeadline($novel));
        Livewire::test(ViewChapterContent::class, ['record' => $novel->id])->assertSee('等你核对全文')->assertDontSee('第1章：等你核对全文')->assertSee('读完正文后点右上角「记录全文核对」')
            ->callAction('fullReading', ['accepted' => true, 'notes' => '全文核对通过'])->assertHasNoActionErrors();
        $this->assertSame('第1章：可以一键正式提交', $this->progressHeadline($novel));
        // 不勾选自动提交时只做评审与提取，之后手动正式提交。
        Livewire::test(ViewChapterContent::class, ['record' => $novel->id])->assertActionDoesNotExist('prepareSubmission')
            ->callAction('submitInOneStep', ['auto_commit' => false, 'acknowledge' => true])->assertHasNoActionErrors();
        $this->runQueuedJobs();
        $this->assertContains($this->progressHeadline($novel), ['第1章：可以正式提交', '第1章：等你批准新实体并正式提交']);
        Livewire::test(ViewChapterContent::class, ['record' => $novel->id])->callAction('commitChapter', ['approved_entities' => [], 'acknowledge' => true])->assertHasNoActionErrors();
        $this->assertSame(1, $novel->fresh()->chapters_done);
        // 已用次数达到旧记录上限时，标题仍提示可以继续写。
        $novel->update(['max_execution_count' => $novel->fresh()->execution_count]);
        $this->assertSame('已正式提交1/10章，可以继续写', $this->progressHeadline($novel));
        $this->assertStringNotContainsString('先调高本书执行总上限', app(NovelProgressQuery::class)->for($novel->fresh())['detail']);
        Livewire::test(ViewNovel::class, ['record' => $novel->id])->assertActionVisible('generateNextChapter')->assertActionVisible('extendProduction')
            ->assertSee('原始要求与覆盖')->assertSee('成品验收')->assertDontSee('B04');
    }

    /** 金额预算只记录：续写余额不足仍发送请求并完成两章，新费用都留下预留金额。 */
    public function test_extension_records_an_insufficient_budget_and_still_completes(): void
    {
        $service = app(ProductionRunService::class);
        $author = User::factory()->create();
        $first = $this->drain($service->start([...B02SettingTest::input(), 'target_chapters' => 20, 'chapter_length_policy' => ['min_characters' => 20, 'max_characters' => 300]], $author, true, false, chapterLimit: 10));
        ModelPrice::factory()->create(['model' => 'gpt-6.1-terra', 'currency' => 'CNY']);
        app(NovelBudget::class)->set($first->novel_id, $author, '0.000001', 'CNY', '隔离验证预算只记录');
        $logs = CostLog::count();
        $run = $this->drain($service->extend($first->novel_id, $author, 2, null, '余额不足仍继续', false));
        $this->assertSame('completed', $run->status, $run->error ?? '');
        $this->assertSame(12, Novel::findOrFail($first->novel_id)->chapters_done);
        $this->assertGreaterThan($logs, CostLog::count());
        $this->assertSame(0, CostLog::where('id', '>', $logs)->whereNull('reserved_cost')->count());
    }

    /** 推进生产运行；运行完成且未达目标时按十章一段续写，直到目标章数或运行停止。 */
    private function produceAll(ProductionRun $run, User $author): ProductionRun
    {
        $service = app(ProductionRunService::class);
        $run = $this->drain($run);
        while ($run->status === 'completed' && ($novel = Novel::findOrFail($run->novel_id))->chapters_done < $novel->target_chapters) {
            $run = $this->drain($service->extend($novel->id, $author, min(10, $novel->target_chapters - $novel->chapters_done), null, '隔离续写', false));
        }

        return $run;
    }

    /** 登记 PRD 11.3 样例的三条长程伏笔：必回收的铜钥匙（第3章埋设、第100章回收）及两条中期伏笔。
     * @return array{0: Foreshadow, 1: Foreshadow, 2: Foreshadow}
     */
    private function longRangePlans(ProductionRun $run, User $author, int $target): array
    {
        $ledger = app(ForeshadowLedger::class);
        $novel = Novel::findOrFail($run->novel_id);
        $key = $ledger->plan($novel, $author, '缺口铜钥匙', '前3章出现缺口铜钥匙，第'.$target.'章揭示其证明旧案证据被替换', 3, $target, (string) Str::uuid7(),
            ['surface_clue' => '一枚有异常缺口的铜钥匙', 'hidden_meaning' => '缺口与原始档案封记对应，证明证据被替换', 'payoff_effect' => '主角据此识破替换并改变调查方向',
                'knowledge_constraint' => '回收前任何人物都不知道缺口的用途', 'payoff_from' => $target, 'payoff_to' => $target, 'must_payoff' => true]);
        $letter = $ledger->plan($novel, $author, '褪色来信', '第2章出现褪色来信，中期揭示寄信人', 2, (int) ceil($target * 0.4), (string) Str::uuid7(),
            ['surface_clue' => '一封褪色的来信', 'hidden_meaning' => '寄信人是失踪的师父', 'payoff_from' => (int) ceil($target * 0.3), 'payoff_to' => (int) ceil($target * 0.4), 'must_payoff' => true]);
        $lamp = $ledger->plan($novel, $author, '熄灭的灯', '第5章灯塔异常熄灭，中期解释原因', 5, (int) ceil($target * 0.6), (string) Str::uuid7(),
            ['surface_clue' => '灯塔无故熄灭', 'hidden_meaning' => '有人借熄灯掩护走私', 'payoff_from' => (int) ceil($target * 0.6), 'payoff_to' => (int) ceil($target * 0.6)]);

        return [$key, $letter, $lamp];
    }

    /** D01：生成前冻结三条长程伏笔，逐段续写到第100章；必回收伏笔在第3章埋设、中途强化、第100章由正式正文自动回收，证据链可从回收反查埋设。 */
    public function test_hundred_chapter_foreshadow_payoff_through_real_pipeline(): void
    {
        $service = app(ProductionRunService::class);
        $author = User::factory()->create();
        $run = $service->start([...B02SettingTest::input(), 'target_chapters' => 100, 'chapter_length_policy' => ['min_characters' => 20, 'max_characters' => 300]], $author, true, false, chapterLimit: 10);
        [$key, $letter, $lamp] = $this->longRangePlans($run, $author, 100);
        $this->assertTrue($key->planned_before_generation);
        $novel = Novel::findOrFail($run->novel_id);
        // 第95章前确定性取得待回收伏笔及来源，不依赖检索召回。
        $run = $this->drain($run);
        $run = $this->produceAll($run, $author);
        $this->assertSame('completed', $run->status, $run->error ?? '');
        $novel->refresh();
        $this->assertSame([100, 100], [$novel->chapters_done, $novel->state_version]);
        $key->refresh();
        $this->assertSame('resolved', $key->status);
        $chain = $key->evidence;
        $this->assertSame(['planted', 3], [$chain->first()->to_status, $chain->first()->chapter_number]);
        $this->assertSame(['resolved', 100, 'commit_extraction'], [$chain->last()->to_status, $chain->last()->chapter_number, $chain->last()->source]);
        $this->assertGreaterThan(0, $chain->where('to_status', 'reinforced')->whereBetween('chapter_number', [80, 99])->count());
        $finalCommit = CanonicalCommit::where('novel_id', $novel->id)->where('state_version', 100)->sole();
        $this->assertSame([$finalCommit->id, $finalCommit->version_id], [$chain->last()->commit_id, $chain->last()->version_id]);
        $this->assertSame('resolved', $letter->fresh()->status);
        // 中期伏笔在回收窗口首章（第30章）回收。
        $this->assertSame(30, $letter->fresh()->evidence->last()->chapter_number);
        $this->assertSame('resolved', $lamp->fresh()->status);
        // 第95章的冻结上下文必须带有铜钥匙及其埋设来源，义务为回收准备。
        $ninetyFive = ChapterGenerationRun::whereHas('chapter', fn ($query) => $query->where('novel_id', $novel->id)->where('number', 95))->firstOrFail();
        $item = collect($ninetyFive->snapshot['foreshadow_context']['items'])->firstWhere('id', $key->id);
        $this->assertSame(['prepare', 3], [$item['obligation'], $item['sources'][0]['chapter_number']]);
        $hundred = ChapterGenerationRun::whereHas('chapter', fn ($query) => $query->where('novel_id', $novel->id)->where('number', 100))->firstOrFail();
        $this->assertSame(['resolve', true], [collect($hundred->snapshot['foreshadow_context']['items'])->firstWhere('id', $key->id)['obligation'], collect($hundred->snapshot['foreshadow_context']['items'])->firstWhere('id', $key->id)['must_address']]);
        // 已回收后不再出现在后续上下文中；准备检查显示无提醒。
        $this->assertSame([], collect(app(ForeshadowLedger::class)->readiness($novel))->firstWhere('id', $key->id)['warnings']);
        // 单元与卷摘要：写完的每个单元和卷都有摘要（最后一个单元写完后没有下一章，不再补）。
        $this->assertTrue(StorySummaries::frozen($novel->generation_config));
        $structure = StoryStructureVersion::where('novel_id', $novel->id)->where('status', 'frozen')->latest('id')->firstOrFail()->structure;
        $units = collect($structure)->flatMap(fn (array $volume): array => $volume['arcs'])->filter(fn (array $unit): bool => $unit['end'] < 100);
        $this->assertSame($units->count(), StorySummary::where('novel_id', $novel->id)->where('scope', 'unit')->count());
        $this->assertSame(collect($structure)->filter(fn (array $volume): bool => $volume['end'] < 100)->count(), StorySummary::where('novel_id', $novel->id)->where('scope', 'volume')->count());
        $this->assertSame(0, CostLog::where('prompt_version', StorySummaries::VERSION)->where('status', '!=', 'succeeded')->count());
        // 第95章冻结了摘要层：更早的卷用卷摘要，本卷更早的单元用单元摘要；被覆盖、且不在上一个单元里的章节，请求里只留章名。
        $layers = $ninetyFive->snapshot['story_summaries'];
        $current = collect($structure)->first(fn (array $volume): bool => $volume['start'] <= 95 && $volume['end'] >= 95);
        $this->assertSame(collect($structure)->filter(fn (array $volume): bool => $volume['end'] < 95)->count(), collect($layers['summaries'])->where('scope', 'volume')->count());
        $this->assertSame(collect($current['arcs'])->filter(fn (array $unit): bool => $unit['end'] < 95)->count(), collect($layers['summaries'])->where('scope', 'unit')->count());
        $previous = collect($structure)->flatMap(fn (array $volume): array => $volume['arcs'])->filter(fn (array $unit): bool => $unit['end'] < 95)->last();
        $this->assertSame($previous['start'], $layers['detail_from']);
        // 第95章首稿请求带上摘要；被摘要覆盖的第1章只留章名，不再逐条列事件。
        $stage = NovelStage::where('novel_id', $novel->id)->where('input->run_id', $ninetyFive->id)->where('input->step', 'draft')->oldest('id')->firstOrFail();
        $audit = CostLog::findOrFail($stage->output['data']['cost_log_id'])->request_parameters['prompt_audit'];
        $prompt = $audit['system_prompt'].$audit['user_prompt'];
        $this->assertStringContainsString('story_summaries', $prompt);
        $this->assertStringContainsString('前情见story_summaries', $prompt);
        $this->assertMatchesRegularExpression('/\\{"number":1,"title":"[^"]*"\\}/u', $prompt);
        $this->assertDoesNotMatchRegularExpression('/\\{"number":'.$layers['detail_from'].',"title":"[^"]*"\\}/u', $prompt);
    }

    /** 单元与卷摘要：摘要请求结果未知时只记下，不阻塞后续章节；摘要页可补齐缺的摘要，正文改过后标“需要重算”，重算另起一行。 */
    public function test_summary_failure_does_not_stop_production_and_page_fills_missing(): void
    {
        $author = User::factory()->create();
        $run = app(ProductionRunService::class)->start([...B02SettingTest::input(), 'target_chapters' => 30, 'chapter_length_policy' => ['min_characters' => 20, 'max_characters' => 300]], $author, true, false, chapterLimit: 10);
        $this->unknownFirstSummary = true;
        $run = $this->drain($run);
        $this->assertSame('completed', $run->status, $run->error ?? '');
        $novel = Novel::findOrFail($run->novel_id);
        $this->assertSame(10, $novel->chapters_done);
        // 第一卷第一个单元（第1–5章）的摘要请求结果未知：第6章照常写，只记下失败；之后的章节再补上。
        $checked = $run->artifacts['summaries_checked'];
        $this->assertArrayHasKey('error', $checked['6'][0]);
        $this->assertSame(1, CostLog::where('novel_id', $novel->id)->where('prompt_version', StorySummaries::VERSION)->where('status', 'unknown')->count());
        $this->assertNotNull(app(StorySummaries::class)->current($novel, 'unit', 1, 5));
        $this->assertNull(ChapterGenerationRun::whereHas('chapter', fn ($query) => $query->where('novel_id', $novel->id)->where('number', 6))->firstOrFail()->snapshot['story_summaries'] ?? null);
        $this->assertSame([1, 5], array_slice(array_values(collect(ChapterGenerationRun::whereHas('chapter', fn ($query) => $query->where('novel_id', $novel->id)->where('number', 10))->firstOrFail()->snapshot['story_summaries']['summaries'])->firstWhere('scope', 'volume') ?? []), 1, 2));
        // 摘要页：写完的第6–10章（第二卷）缺摘要，可以补齐；补齐后显示最新。
        $this->actingAs($author);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->assertSame([['unit', 6, 10], ['volume', 6, 10]], array_map(fn (array $range): array => [$range['scope'], $range['start'], $range['end']], app(StorySummaries::class)->due($novel, 11)));
        Bus::fake([GenerateStorySummariesJob::class]);
        $run = fn () => Bus::dispatched(GenerateStorySummariesJob::class)->last()->handle(app(StorySummaries::class));
        Livewire::test(StorySummaryPlan::class, ['record' => $novel->id])->assertSee('单元与卷摘要')->assertActionVisible('fillMissing')->callAction('fillMissing')->assertNotified('已开始生成，稍后刷新查看');
        $run();
        $this->assertSame([], app(StorySummaries::class)->due($novel, 11));
        Livewire::test(StorySummaryPlan::class, ['record' => $novel->id])->assertActionHidden('fillMissing')->assertSee('第1–5章')->assertSee('最新')->assertDontSee('需要重算');
        // 依据变了（正文改过）的摘要标“需要重算”，重算另起一行，旧摘要保留。这里用依据对不上的一行模拟。
        $summary = StorySummary::factory()->create(['novel_id' => $novel->id, 'start_chapter' => 1, 'end_chapter' => 5, 'title' => '单元1', 'source_hash' => str_repeat('b', 64)]);
        $this->assertTrue(app(StorySummaries::class)->stale($summary));
        Livewire::test(StorySummaryPlan::class, ['record' => $novel->id])->assertSee('需要重算')->callTableAction('regenerate', $summary);
        $run();
        $this->assertNotSame($summary->id, app(StorySummaries::class)->current($novel, 'unit', 1, 5)->id);
        $this->assertSame(3, StorySummary::where('novel_id', $novel->id)->where('scope', 'unit')->where('start_chapter', 1)->count());
        $this->assertFalse(app(StorySummaries::class)->stale(app(StorySummaries::class)->current($novel, 'unit', 1, 5)));
        $this->assertSame($author->id, app(StorySummaries::class)->current($novel, 'unit', 1, 5)->actor_id);
    }

    /** D01 逆向测试：必回收伏笔在窗口末章没有回收证据时阻塞提交，停在第12章前。 */
    public function test_missing_payoff_blocks_the_target_chapter(): void
    {
        $service = app(ProductionRunService::class);
        $author = User::factory()->create();
        $run = $service->start([...B02SettingTest::input(), 'target_chapters' => 12, 'chapter_length_policy' => ['min_characters' => 20, 'max_characters' => 300]], $author, true, false, chapterLimit: 10);
        [$key] = $this->longRangePlans($run, $author, 12);
        $this->foreshadowFault = 'omit_payoff';
        $run = $this->produceAll($run, $author);
        $this->assertSame(['failed', 'SUBMISSION_STOPPED:EVENT_VALIDATION_BLOCKED'], [$run->status, $run->error]);
        $this->assertSame(11, Novel::findOrFail($run->novel_id)->chapters_done);
        $validation = ChapterSubmissionValidation::latest('id')->firstOrFail();
        $this->assertContains('FORESHADOW_PAYOFF_MISSING', array_column($validation->result['errors'], 'code'));
        $this->assertNotSame('resolved', $key->fresh()->status);
        // 必回收伏笔不能通过手工登记绕过正文回收。
        $version = ChapterVersion::findOrFail(Chapter::where('novel_id', $run->novel_id)->where('number', 11)->sole()->formal_version_id);
        $this->expectExceptionMessage('必回收伏笔只能由正式提交的正文自动回收');
        app(ForeshadowLedger::class)->record($key->fresh(), $author, $key->fresh()->revision, 'resolved', $version->id, 1, mb_substr(explode("\n", $version->body)[0], 0, 2), '手工回收', (string) Str::uuid7());
    }

    /** D01：伏笔页登记长程契约，展示回收窗口、必回收与准备检查；必回收项不提供手工“已回收”。 */
    public function test_foreshadow_page_registers_long_range_contract(): void
    {
        $author = User::factory()->create();
        $run = app(ProductionRunService::class)->start([...B02SettingTest::input(), 'target_chapters' => 100], $author, true, false, chapterLimit: 10);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($author);
        Livewire::test(ViewForeshadows::class, ['record' => $run->novel_id])
            ->callAction('createPlan', ['title' => '缺口铜钥匙', 'description' => '第100章回收', 'plant' => 3, 'target' => 100, 'surface_clue' => '缺口铜钥匙', 'hidden_meaning' => '证明证据被替换',
                'payoff_from' => 100, 'payoff_to' => 100, 'must_payoff' => true])->assertHasNoActionErrors();
        $ledger = Foreshadow::sole();
        $this->assertSame([100, 100, true, true], [$ledger->payoff_from, $ledger->payoff_to, $ledger->must_payoff, $ledger->planned_before_generation]);
        Livewire::test(ViewForeshadows::class, ['record' => $run->novel_id])->assertSee('第100～100章')->assertSee('回收准备检查');
        // 窗口末章与最迟回收章不一致时拒绝登记。
        Livewire::test(ViewForeshadows::class, ['record' => $run->novel_id])
            ->callAction('createPlan', ['title' => '错误窗口', 'description' => '窗口不一致', 'plant' => 3, 'target' => 90, 'payoff_from' => 99, 'payoff_to' => 100])
            ->assertNotified('回收窗口须晚于埋设章，且窗口末章等于最迟回收章');
        $this->assertSame(1, Foreshadow::count());
    }

    /** D01：用验收样例文件启动时，伏笔契约与预算在投递任何任务前写入，契约标记为生成前登记。 */
    public function test_cli_registers_sample_contract_before_dispatch(): void
    {
        $author = User::factory()->create();
        $this->artisan('app:run-first-chapter', ['--chapters' => 10, '--input' => storage_path('app/private/d01-acceptance/input.json'), '--author' => $author->id,
            '--authorize-automatic-commit' => true, '--model' => 'deepseek-flash', '--foreshadows' => storage_path('app/private/d01-acceptance/foreshadows.json'), '--budget' => '50'])
            ->expectsOutputToContain('已登记伏笔')->assertSuccessful();
        $novel = Novel::sole();
        $this->assertSame([100, 800, 1200, '50.00000000', 'CNY', 'deepseek-flash'], [$novel->target_chapters, $novel->chapter_length_policy['min_characters'], $novel->chapter_length_policy['max_characters'], $novel->budget_amount, $novel->budget_currency, $novel->generation_config['model']]);
        $this->assertSame('不写穿越、重生、超自然能力；不写恋爱主线；不写血腥暴力', $novel->creative_brief['forbidden_content']);
        $plans = Foreshadow::orderBy('id')->get();
        $this->assertSame([[3, 100, 100, true], [2, 30, 40, true], [5, 60, 60, false]], $plans->map(fn ($plan): array => [$plan->plant_chapter, $plan->payoff_from, $plan->payoff_to, $plan->must_payoff])->all());
        $this->assertTrue($plans->every(fn ($plan): bool => $plan->planned_before_generation));
        Queue::assertPushed(AdvanceProductionRunJob::class, 1);
        $this->assertSame(0, CostLog::count());
    }

    /** D01 逆向测试：把回收提前到窗口前一章，提交被阻塞，不会提前变为已回收。 */
    public function test_early_payoff_outside_window_is_blocked(): void
    {
        $service = app(ProductionRunService::class);
        $author = User::factory()->create();
        $run = $service->start([...B02SettingTest::input(), 'target_chapters' => 12, 'chapter_length_policy' => ['min_characters' => 20, 'max_characters' => 300]], $author, true, false, chapterLimit: 10);
        [$key] = $this->longRangePlans($run, $author, 12);
        $this->foreshadowFault = 'early_payoff';
        $run = $this->produceAll($run, $author);
        $this->assertSame('failed', $run->status);
        $validation = ChapterSubmissionValidation::latest('id')->firstOrFail();
        $this->assertContains('FORESHADOW_WINDOW_VIOLATION', array_column($validation->result['errors'], 'code'));
        $this->assertNotSame('resolved', $key->fresh()->status);
    }

    /** 旧首章授权不能派生第二章提交密钥。 */
    public function test_single_chapter_authorization_cannot_expand(): void
    {
        $run = app(ProductionRunService::class)->start(B02SettingTest::input(), User::factory()->create(), true, false);
        $this->expectException(\LogicException::class);
        $run->chapterCommitKey(2);
    }

    /** 第五章拒绝不能污染前四章，也不能跳过失败生成第六章。 */
    public function test_middle_chapter_failure_preserves_prior_commits(): void
    {
        $this->rejectFifthReview = true;
        $service = app(ProductionRunService::class);
        $run = $service->start([...B02SettingTest::input(), 'chapter_length_policy' => ['min_characters' => 20, 'max_characters' => 300]], User::factory()->create(), true, false, chapterLimit: 10);
        for ($i = 0; $i < 80 && $run->status === 'pending'; $i++) {
            $run = $service->advance($run->id);
        }
        $this->assertSame('failed', $run->status);
        $this->assertSame('SUBMISSION_STOPPED:REVIEW_NOT_PASSED', $run->error);
        $this->assertSame(range(1, 4), CanonicalCommit::orderBy('state_version')->pluck('state_version')->all());
        $this->assertSame(5, Chapter::max('number'));
        $this->assertNull(Chapter::where('number', 5)->sole()->canonical_commit_id);
        $before = $service->requestCount($run);
        $service->advance($run->id);
        $this->assertSame($before, $service->requestCount($run));
        // 显式恢复必须先修正文，不能只重复评审直到碰巧通过。
        $resumed = $service->retry($run->id, User::findOrFail($run->author_id));
        $this->assertSame('content', $resumed->step);
        $repair = ChapterGenerationRun::findOrFail($resumed->artifacts['body_run_id']);
        $this->assertSame('revise', $repair->next_step);
        $this->assertSame(Chapter::where('number', 5)->sole()->current_candidate_version_id, $repair->config['submission_review']['version_id']);
        $this->assertSame($before, $service->requestCount($resumed));
    }

    /** 正文检查反复不通过而停下时，作者可在恢复时要求重新规划细纲：新运行丢弃旧细纲从细纲开始整章重写，之后照常提交。 */
    public function test_content_failure_can_retry_with_new_fine_outline(): void
    {
        $this->failFourthCheck = true;
        $service = app(ProductionRunService::class);
        $author = User::factory()->create();
        $run = $service->start([...B02SettingTest::input(), 'chapter_length_policy' => ['min_characters' => 20, 'max_characters' => 300]], $author, true, false, chapterLimit: 10);
        for ($i = 0; $i < 80 && $run->status === 'pending'; $i++) {
            $run = $service->advance($run->id);
        }
        $this->assertSame(['failed', 'content'], [$run->status, $run->step]);
        $this->assertSame(4, $run->artifacts['chapter_number']);
        // 自动恢复已用过一次，停在这一章最新的运行上；它沿用旧细纲。
        $failed = ChapterGenerationRun::whereHas('chapter', fn ($q) => $q->where('number', 4))->latest('id')->firstOrFail();
        $this->assertNotNull($failed->plan_data);

        $this->failFourthCheck = false;
        $resumed = $service->retry($run->id, $author, replan: true);
        $replanned = ChapterGenerationRun::whereHas('chapter', fn ($q) => $q->where('number', 4))->latest('id')->firstOrFail();
        $this->assertSame($failed->id, $replanned->parent_run_id);
        $this->assertSame('fine', $replanned->next_step);
        $this->assertNull($replanned->plan_data);
        $this->assertTrue(collect($resumed->history)->last()['replan']);
        $run = $resumed;
        for ($i = 0; $i < 80 && $run->status === 'pending'; $i++) {
            $run = $service->advance($run->id);
        }
        $this->assertSame('completed', $run->status, $run->error ?? '');
    }

    /** 章纲与前文冲突时：作者修订未提交章节的章纲，整章重写按修订冻结并继续提交；原章纲、旧快照和已提交章节不变。 */
    public function test_outline_revision_unblocks_rewrite_of_failed_chapter(): void
    {
        $this->rejectFifthReview = true;
        $service = app(ProductionRunService::class);
        $author = User::factory()->create();
        $run = $service->start([...B02SettingTest::input(), 'chapter_length_policy' => ['min_characters' => 20, 'max_characters' => 300]], $author, true, false, chapterLimit: 10);
        for ($i = 0; $i < 80 && $run->status === 'pending'; $i++) {
            $run = $service->advance($run->id);
        }
        $this->assertSame('SUBMISSION_STOPPED:REVIEW_NOT_PASSED', $run->error);
        $novel = Novel::findOrFail($run->novel_id);
        $plan = $novel->outlinePlans()->where('status', 'completed')->latest('id')->firstOrFail();
        $fifth = $plan->chapters()->where('chapter_number', 5)->sole();
        $original = $fifth->attributesToArray();
        $oldBody = ChapterGenerationRun::whereHas('chapter', fn ($q) => $q->where('number', 5))->latest('id')->firstOrFail();
        $revisions = app(OutlineRevisions::class);
        $points = $fifth->progression_points;
        $points[0]['after'] = '修订后的变化结果';
        $data = ['summary' => $fifth->summary, 'objective' => $fifth->objective, 'conflict' => $fifth->conflict, 'hook' => '修订后的钩子：只保留前文已建立的线索', 'progression_points' => $points];

        // 已提交章节、编号被改动和无变化的修订都被拒绝，且不发送请求。
        $committed = $plan->chapters()->where('chapter_number', 4)->sole();
        $this->assertThrows(fn () => $revisions->revise($novel->id, $committed->id, $author, [...$data, 'progression_points' => $committed->progression_points], '冲突', null), ValidationException::class);
        $this->assertThrows(fn () => $revisions->revise($novel->id, $fifth->id, $author, [...$data, 'progression_points' => [[...$points[0], 'id' => 'chapter-5-point-9']]], '冲突', null), ValidationException::class);
        $this->assertThrows(fn () => $revisions->revise($novel->id, $fifth->id, $author, [...$data, 'hook' => $fifth->hook, 'progression_points' => $fifth->progression_points], '冲突', null), ValidationException::class);
        $before = $service->requestCount($run);
        $revision = $revisions->revise($novel->id, $fifth->id, $author, $data, '章纲要求与前文正式正文冲突', null);
        $this->assertThrows(fn () => $revisions->revise($novel->id, $fifth->id, $author, [...$data, 'hook' => '另一个钩子'], '并发修订', null), ValidationException::class);
        $this->assertSame($original, $fifth->refresh()->attributesToArray());
        $this->assertSame($before, $service->requestCount($run));

        $this->rejectFifthReview = false;
        $resumed = $service->retry($run->id, $author, rewrite: true);
        $rewrite = ChapterGenerationRun::findOrFail($resumed->artifacts['body_run_id']);
        $this->assertSame('fine', $rewrite->next_step);
        $this->assertNull($rewrite->plan_data);
        $this->assertSame('修订后的钩子：只保留前文已建立的线索', $rewrite->snapshot['source_chapter']['hook']);
        $this->assertSame('修订后的变化结果', $rewrite->snapshot['source_chapter']['progression_points'][0]['after']);
        $this->assertSame(['id' => $revision->id, 'content_hash' => $revision->content_hash], $rewrite->snapshot['outline_revision']);
        $this->assertNotNull($rewrite->config['submission_review']);
        // 旧运行快照仍是原章纲，并继续通过来源核对。
        $this->assertSame($original['hook'], $oldBody->refresh()->snapshot['source_chapter']['hook']);
        app(LegacyContentSources::class)->assertPlanningSources($oldBody);
        app(LegacyContentSources::class)->assertPlanningSources($rewrite);

        $run = $resumed;
        for ($i = 0; $i < 80 && $run->status === 'pending'; $i++) {
            $run = $service->advance($run->id);
        }
        $this->assertSame('completed', $run->status, $run->error ?? '');
        $this->assertSame(10, CanonicalCommit::count());
        // 快照中的修订身份被篡改时来源核对拒绝。
        $tampered = new ChapterGenerationRun;
        $tampered->setRawAttributes($rewrite->refresh()->getAttributes());
        $tampered->snapshot = [...$rewrite->snapshot, 'outline_revision' => ['id' => $revision->id, 'content_hash' => str_repeat('0', 64)]];
        $this->assertThrows(fn () => app(LegacyContentSources::class)->assertPlanningSources($tampered), InvalidArgumentException::class);
        // 之后整章重写的章节不能再修订。
        $this->assertThrows(fn () => $revisions->revise($novel->id, $fifth->id, $author, [...$data, 'hook' => '提交后修订'], '冲突', $revision->id), ValidationException::class);
    }

    /** 提交准备失败后作者授权整章重写：已通过检查的候选另起新正文运行，按当前前文协议重新冻结，旧证据保留。 */
    public function test_rewrite_after_submission_failure_refreezes_prior_context(): void
    {
        $this->failThirdExtraction = true;
        $service = app(ProductionRunService::class);
        $author = User::factory()->create();
        $run = $service->start([...B02SettingTest::input(), 'chapter_length_policy' => ['min_characters' => 20, 'max_characters' => 300]], $author, true, false, chapterLimit: 10);
        for ($i = 0; $i < 80 && $run->status === 'pending'; $i++) {
            $run = $service->advance($run->id);
        }
        $this->assertSame('SUBMISSION_STOPPED:PROVIDER_FAILED', $run->error);
        $accepted = ChapterGenerationRun::whereHas('chapter', fn ($q) => $q->where('number', 3))->latest('id')->firstOrFail();
        $this->assertSame('b04_accepted', $accepted->stop_reason);
        $this->failThirdExtraction = false;
        $resumed = $service->retry($run->id, $author, rewrite: true);
        $this->assertSame('content', $resumed->step);
        $rewrite = ChapterGenerationRun::findOrFail($resumed->artifacts['body_run_id']);
        $this->assertSame($accepted->id, $rewrite->parent_run_id);
        $this->assertSame('draft', $rewrite->next_step);
        $this->assertSame(CanonicalChapterContext::VERSION, $rewrite->snapshot['prior_context']['version']);
        $this->assertSame(app(ContextBuilder::class)->policy(), $rewrite->snapshot['context_policy']);
        $run = $resumed;
        for ($i = 0; $i < 80 && $run->status === 'pending'; $i++) {
            $run = $service->advance($run->id);
        }
        $this->assertSame('completed', $run->status, $run->error ?? '');
        $this->assertSame(10, CanonicalCommit::count());
        $this->assertGreaterThanOrEqual(1, ChapterSubmissionRun::where('stop_reason', 'PROVIDER_FAILED')->count());
    }

    /** 滑动窗口只省略窗口外章节的原文引用，事件与段落位置完整保留；旧协议快照仍按原版本核对。 */
    public function test_prior_context_window_keeps_events_and_legacy_snapshots_verify(): void
    {
        $service = app(ProductionRunService::class);
        $author = User::factory()->create();
        $run = $service->start([...B02SettingTest::input(), 'target_chapters' => 20, 'chapter_length_policy' => ['min_characters' => 20, 'max_characters' => 300]], $author, true, false, chapterLimit: 10);
        for ($i = 0; $i < 100 && $run->status === 'pending'; $i++) {
            $run = $service->advance($run->id);
        }
        $run = $service->extend($run->novel_id, $author, 2, null, '验证滑动窗口', false);
        for ($i = 0; $i < 40 && $run->status === 'pending'; $i++) {
            $run = $service->advance($run->id);
        }
        $this->assertSame('completed', $run->status, $run->error ?? '');
        $novel = Novel::findOrFail($run->novel_id);
        $context = app(CanonicalChapterContext::class);
        $windowed = $context->build($novel, 13);
        $legacy = $context->build($novel, 13, CanonicalChapterContext::LEGACY_VERSION);
        $this->assertSame(3, $windowed['evidence_window']['full_evidence_from_chapter']);
        $this->assertArrayNotHasKey('evidence_window', $legacy);
        foreach ($windowed['chapters'] as $index => $chapter) {
            $old = $legacy['chapters'][$index];
            $this->assertSame(array_column($old['events'], 'event_id'), array_column($chapter['events'], 'event_id'));
            $this->assertSame(array_column($old['events'], 'summary'), array_column($chapter['events'], 'summary'));
            foreach ($chapter['events'] as $e => $event) {
                foreach ($event['evidence'] as $k => $evidence) {
                    $source = $old['events'][$e]['evidence'][$k];
                    $this->assertSame(array_diff_key($source, ['quote' => true]), array_diff_key($evidence, ['quote' => true]));
                    $chapter['number'] < 3 ? $this->assertArrayNotHasKey('quote', $evidence) : $this->assertSame($source['quote'], $evidence['quote']);
                }
            }
        }
        // 新运行冻结窗口版本；旧协议快照按其版本重建后仍通过来源核对。
        $twelfth = ChapterGenerationRun::whereHas('chapter', fn ($q) => $q->where('number', 12))->latest('id')->firstOrFail();
        $this->assertSame(CanonicalChapterContext::VERSION, $twelfth->snapshot['prior_context']['version']);
        $legacyRun = new ChapterGenerationRun;
        $legacyRun->setRawAttributes($twelfth->getAttributes());
        $snapshot = [...$twelfth->snapshot, 'prior_context' => $context->build($novel, 12, CanonicalChapterContext::LEGACY_VERSION)];
        $legacyRun->snapshot = $snapshot;
        $legacyRun->input_hash = PlanningJson::hash([$snapshot, $twelfth->config]);
        app(LegacyContentSources::class)->assertPlanningSources($legacyRun);
        // 声称窗口版本却携带完整引文的快照与按版本重建结果不符，拒绝。
        $legacyRun->snapshot = [...$snapshot, 'prior_context' => [...$snapshot['prior_context'], 'version' => CanonicalChapterContext::VERSION]];
        $legacyRun->input_hash = PlanningJson::hash([$legacyRun->snapshot, $twelfth->config]);
        $this->assertThrows(fn () => app(LegacyContentSources::class)->assertPlanningSources($legacyRun), InvalidArgumentException::class);

        // 跨章文风信号按近章正式正文冻结，只进入写作请求，篡改后来源核对拒绝。
        $this->assertSame(PlanningJson::hash(app(StyleSignals::class)->context($novel, 12)), PlanningJson::hash($twelfth->snapshot['style_signals']));
        $this->assertSame(['from' => 2, 'to' => 11], $twelfth->snapshot['style_signals']['window']);
        $first = ChapterGenerationRun::whereHas('chapter', fn ($q) => $q->where('number', 1))->firstOrFail();
        $this->assertArrayNotHasKey('style_signals', $first->snapshot);
        $prompts = CostLog::where('novel_id', $novel->id)->get()->groupBy(fn (CostLog $log): string => (string) ($log->request_parameters['step'] ?? 'other'))
            ->map(fn ($logs): bool => $logs->contains(fn (CostLog $log): bool => str_contains($log->request_parameters['prompt_audit']['user_prompt'] ?? '', '"style_signals"')));
        $this->assertTrue($prompts['draft']);
        $this->assertFalse($prompts['check'] ?? false);
        $tampered = new ChapterGenerationRun;
        $tampered->setRawAttributes($twelfth->getAttributes());
        $forged = $twelfth->snapshot;
        $forged['style_signals']['recent_endings'][0]['text'] = '伪造结尾';
        $tampered->snapshot = $forged;
        $tampered->input_hash = PlanningJson::hash([$forged, $twelfth->config]);
        $this->assertThrows(fn () => app(LegacyContentSources::class)->assertPlanningSources($tampered), InvalidArgumentException::class, '文风信号与正式来源');
    }

    /** 章纲页面为未提交章节提供修订入口，已提交章节不显示。 */
    public function test_outline_page_revises_unwritten_chapter(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $author = User::factory()->create();
        $this->actingAs($author);
        $service = app(ProductionRunService::class);
        $run = $service->start([...B02SettingTest::input(), 'chapter_length_policy' => ['min_characters' => 20, 'max_characters' => 300]], $author, true, false, chapterLimit: 1);
        for ($i = 0; $i < 40 && $run->status === 'pending'; $i++) {
            $run = $service->advance($run->id);
        }
        $this->assertSame('completed', $run->status, $run->error ?? '');
        $plan = Novel::findOrFail($run->novel_id)->outlinePlans()->latest('id')->firstOrFail();
        $first = $plan->chapters()->where('chapter_number', 1)->sole();
        $second = $plan->chapters()->where('chapter_number', 2)->sole();
        Livewire::test(ViewOutlinePlan::class, ['record' => $run->novel_id])->set('display', 'list')
            ->assertTableActionHidden('reviseOutline', $first)
            ->assertTableActionVisible('reviseOutline', $second)
            ->callTableAction('reviseOutline', $second, ['hook' => '作者修订的第二章钩子', 'reason' => '与前文冲突'])
            ->assertHasNoTableActionErrors()
            ->assertSee('修订 #');
        $this->assertSame('作者修订的第二章钩子', OutlineChapterRevision::sole()->hook);
        $this->assertSame($second->progression_points, OutlineChapterRevision::sole()->progression_points);
        // 下一章新运行按修订冻结。
        $body = app(ContentGenerationService::class)->start(Novel::findOrFail($run->novel_id), $author, chapterNumber: 2);
        $this->assertSame('作者修订的第二章钩子', $body->snapshot['source_chapter']['hook']);
        $this->assertSame(OutlineChapterRevision::sole()->id, $body->snapshot['outline_revision']['id']);
    }

    /** 创建入口冻结十章范围，错误篇幅计划不能创建小说或调用模型。 */
    public function test_creation_ui_validates_and_freezes_ten_chapter_scope(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create());
        Livewire::test(CreateNovel::class)->fillForm([...B02SettingTest::input(), 'target_chapters' => 5, 'production_mode' => 'auto_ten'])
            ->call('create')->assertHasFormErrors(['target_chapters']);
        $this->assertSame(0, Novel::count());
        Livewire::test(CreateNovel::class)->fillForm([...B02SettingTest::input(), 'production_mode' => 'auto_ten'])
            ->call('create')->assertHasNoFormErrors();
        $this->assertSame(10, ProductionRun::sole()->chapter_limit);
        $this->assertSame('c01-v1', ProductionRun::sole()->policy['version']);
        $this->assertSame('gpt-6.1-terra', Novel::sole()->generation_config['model']);
        Http::assertNothingSent();
    }

    /** 十章总额度高于当前次数加二十时，恢复仍须沿用既有额度且保留失败提取。 */
    public function test_ninth_chapter_extraction_recovers_without_lowering_authorized_limit(): void
    {
        $this->rejectNinthExtraction = true;
        $service = app(ProductionRunService::class);
        $run = $service->start([...B02SettingTest::input(), 'chapter_length_policy' => ['min_characters' => 20, 'max_characters' => 300]], User::factory()->create(), true, false, chapterLimit: 10);
        $limit = Novel::findOrFail($run->novel_id)->max_execution_count;
        for ($i = 0; $i < 100 && $run->status === 'pending'; $i++) {
            $run = $service->advance($run->id);
        }
        $this->assertSame('completed', $run->status, $run->error ?? '');
        $this->assertSame($limit, Novel::findOrFail($run->novel_id)->max_execution_count);
        $this->assertSame(10, CanonicalCommit::count());
        $this->assertSame(1, ChapterSubmissionRun::where('status', 'failed')->count());
        $this->assertSame(68, $service->requestCount($run));
        $this->assertTrue(collect($run->history)->contains('action', 'automatic_recovery'));
    }

    /** 恢复旧规划不覆盖60秒历史，新尝试冻结300秒且继续通过正常门禁。 */
    public function test_outline_recovery_freezes_longer_timeout_without_overwriting_old_plan(): void
    {
        $service = app(ProductionRunService::class);
        $author = User::factory()->create();
        $run = $service->start([...B02SettingTest::input(), 'chapter_length_policy' => ['min_characters' => 20, 'max_characters' => 300]], $author, true, false, chapterLimit: 10);
        $run = $service->advance($run->id);
        $run = $service->advance($run->id);
        // 本测试针对升级前的旧计划：去掉全书大纲标记，按旧流程启动。
        $novel = Novel::findOrFail($run->novel_id);
        $legacy = $novel->generation_config;
        unset($legacy['master_outline']);
        $novel->update(['generation_config' => $legacy]);
        $plan = app(OutlineGenerationService::class)->start($novel, $run->artifacts['confirmation_id'], $author, 'gpt-6.1-terra');
        $config = [...$plan->config, 'timeout_seconds' => 60];
        // 仅在内存测试库模拟升级前已冻结的计划，生产历史禁止这样改写。
        DB::table('novel_outline_plans')->where('id', $plan->id)->update(['config' => json_encode($config)]);
        $this->rejectFirstOutline = true;
        $run = $service->advance($run->id);
        $this->assertSame('pending', $run->status, $run->error ?? '');
        $this->assertSame($config, $plan->refresh()->config);
        $this->assertSame(60, CostLog::latest('id')->firstOrFail()->request_parameters['timeout_seconds']);
        $run = $service->advance($run->id);
        $this->assertSame('content', $run->step, $run->error ?? '');
        $this->assertSame(300, CostLog::latest('id')->firstOrFail()->request_parameters['timeout_seconds']);
        $this->assertSame($config, $plan->refresh()->config);
    }

    /** 确认旧未知费用后可以跨阶段执行，原记录仍未知且新增未知请求仍需再次确认。 */
    public function test_confirmed_unknown_request_does_not_block_later_chapters_or_approve_future_unknowns(): void
    {
        $service = app(ProductionRunService::class);
        $author = User::factory()->create();
        $run = $service->start([...B02SettingTest::input(), 'chapter_length_policy' => ['min_characters' => 20, 'max_characters' => 300]], $author, true, false, chapterLimit: 10);
        $this->unknownFirstOutline = true;
        for ($i = 0; $i < 10 && $run->status === 'pending'; $i++) {
            $run = $service->advance($run->id);
        }
        $this->assertSame('failed', $run->status);
        $unknownId = CostLog::where('status', 'unknown')->sole()->id;
        $run = $service->retry($run->id, $author, true);
        $this->assertSame([$unknownId], $run->acknowledgedUnknownLogIds());
        for ($i = 0; $i < 120 && $run->status === 'pending'; $i++) {
            $run = $service->advance($run->id);
        }
        $this->assertSame('completed', $run->status, $run->error ?? '');
        $this->assertSame('unknown', CostLog::findOrFail($unknownId)->status);
        $this->assertSame(10, CanonicalCommit::count());
        // 续写新建的后继运行沿前序链继承已确认的旧请求，不再因同一请求阻塞。
        $successor = ProductionRun::factory()->create(['novel_id' => $run->novel_id, 'author_id' => $author->id, 'predecessor_id' => $run->id]);
        $this->assertSame([$unknownId], $successor->acknowledgedUnknownLogIds());
        $newUnknown = CostLog::factory()->create(['novel_id' => $run->novel_id, 'mode' => 'real', 'status' => 'unknown']);
        $this->assertNotContains($newUnknown->id, $successor->acknowledgedUnknownLogIds());
        $run->update(['status' => 'failed']);
        $this->expectException(InvalidArgumentException::class);
        $service->retry($run->id, $author);
    }

    /** 生成并正式提交前四章，供基线测试使用。 */
    private function committedFour(User $author): Novel
    {
        $service = app(ProductionRunService::class);
        $run = $service->start([...B02SettingTest::input(), 'chapter_length_policy' => ['min_characters' => 20, 'max_characters' => 300]], $author, true, false, chapterLimit: 1);
        app(ForeshadowLedger::class)->plan(Novel::findOrFail($run->novel_id), $author, '基线伏笔', '后续回收线索', 1, 5, (string) Str::uuid7());
        $run = $this->drain($run);
        $this->assertSame('completed', $run->status, $run->error ?? '');
        $run = $this->drain($service->extend($run->novel_id, $author, 3, null, '基线测试续写', false));
        $this->assertSame('completed', $run->status, $run->error ?? '');

        return Novel::findOrFail($run->novel_id);
    }

    /** 在候选基线修订一章：在末段开头插入文字，事件与伏笔证据按偏移重新定位。 */
    private function reviseCommitted(CanonicalBaseline $candidate, int $number, string $insert, User $author): CanonicalCommit
    {
        $baselines = app(CanonicalBaselines::class);
        $source = $baselines->commitFor(CanonicalBaseline::findOrFail($candidate->parent_id), $number);
        $old = ChapterVersion::findOrFail($source->version_id);
        $paragraphs = explode("\n", $old->body);
        $last = count($paragraphs);
        $offset = $last > 1 ? mb_strlen(implode("\n", array_slice($paragraphs, 0, $last - 1))) + 1 : 0;
        $paragraphs[$last - 1] = $insert.$paragraphs[$last - 1];
        $body = implode("\n", $paragraphs);
        $version = ChapterVersion::create(['chapter_id' => $old->chapter_id, 'run_id' => $old->run_id, 'source_stage_id' => NovelStage::factory()->create(['novel_id' => Chapter::findOrFail($old->chapter_id)->novel_id, 'stage' => Stage::Content])->id, 'parent_version_id' => $old->id,
            'version' => (int) ChapterVersion::where('chapter_id', $old->chapter_id)->max('version') + 1, 'title' => $old->title, 'body' => $body, 'body_hash' => hash('sha256', $body),
            'character_count' => mb_strlen($body), 'count_version' => $old->count_version, 'created_at' => now()]);
        $shift = fn (array $evidence): array => $evidence['start'] >= $offset ? [...$evidence, 'start' => $evidence['start'] + mb_strlen($insert), 'end' => $evidence['end'] + mb_strlen($insert)] : $evidence;
        $events = StoryEvent::where('commit_id', $source->id)->get()->mapWithKeys(fn (StoryEvent $event): array => [$event->event_key => array_map($shift, $event->evidence)])->all();
        $foreshadows = ForeshadowEvidence::where('commit_id', $source->id)->where('baseline_id', $candidate->parent_id)->get()->mapWithKeys(fn (ForeshadowEvidence $entry): array => [$entry->id => $shift($entry->evidence)])->all();

        return $baselines->commitRevision($candidate, $number, $version, $events, $foreshadows, $author, '测试润色');
    }

    /** 候选基线修订第2章并重挂下游：验证后切换，新旧基线都能回放和导出，旧运行快照仍可核对，之后续写接在新基线上。 */
    public function test_candidate_baseline_revises_rebases_and_switches(): void
    {
        $author = User::factory()->create();
        $novel = $this->committedFour($author);
        $baselines = app(CanonicalBaselines::class);
        $initial = $baselines->current($novel);
        $this->assertSame([1, 2, 3, 4], array_map(fn (CanonicalCommit $commit): int => $commit->state_version, $baselines->chain($initial)));
        $before = app(FormalChapterExport::class)->build($novel->id, 4, 'txt');
        $evidenceBefore = ForeshadowEvidence::where('novel_id', $novel->id)->count();

        $candidate = $baselines->createCandidate($novel, 2, 'formal_revision', '测试正式稿修订', $author);
        $this->assertFalse($baselines->writable($novel->refresh(), 5));
        $revised = $this->reviseCommitted($candidate, 2, '雨停了。', $author);
        $this->assertSame('revision', $revised->origin);
        $this->assertSame(2, $baselines->rebase($candidate, $author));
        // 修订期间活动基线、导出与上下文都不变。
        $this->assertSame($before['content'], app(FormalChapterExport::class)->build($novel->id, 4, 'txt')['content']);
        $verification = $baselines->verify($candidate);
        $this->assertSame([2], $verification['changed_chapters']);
        $this->assertSame(4, $verification['chapters']);

        // 通过“提交与基线”页面切换：只对已验证候选开放，并要求原因与确认。
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($author);
        Livewire::test(ManageBaselines::class, ['record' => $novel->id])->assertSuccessful()->assertSee('正式稿修订')
            ->assertTableActionHidden('switch', $initial)->assertTableActionVisible('switch', $candidate->refresh())
            ->callTableAction('switch', $candidate, ['reason' => '确认润色', 'confirm' => true])->assertHasNoTableActionErrors()->assertNotified('已切换正式基线');
        $novel->refresh();
        $this->assertSame($candidate->id, $novel->active_baseline_id);
        $this->assertSame('superseded', $initial->refresh()->status);
        $this->assertSame(4, $novel->chapters_done);
        $this->assertSame(7, $novel->state_version);
        $chapterTwo = Chapter::where('novel_id', $novel->id)->where('number', 2)->firstOrFail();
        $this->assertSame($revised->version_id, $chapterTwo->formal_version_id);
        $after = app(FormalChapterExport::class)->build($novel->id, 4, 'txt');
        $this->assertStringContainsString('雨停了。', $after['content']);
        $this->assertSame($before['content'], app(FormalChapterExport::class)->build($novel->id, 4, 'txt', $initial->id)['content']);
        $old = app(StoryStateReplay::class)->atChapter($novel, 4, $initial->refresh());
        $new = app(StoryStateReplay::class)->atChapter($novel, 4);
        $this->assertSame(array_column($old['events'], 'summary'), array_column($new['events'], 'summary'));
        $this->assertSame(array_column($old['entities'], 'name'), array_column($new['entities'], 'name'));
        $this->assertNotSame(array_column($old['events'], 'id'), array_column($new['events'], 'id'));
        $context = app(CanonicalChapterContext::class)->build($novel, 5);
        $this->assertSame($revised->id, $context['chapters'][1]['commit_id']);
        $this->assertSame(7, $context['prior_state_version']);
        app(ForeshadowLedger::class)->context($novel, 5);
        $this->assertSame($evidenceBefore * 2, ForeshadowEvidence::where('novel_id', $novel->id)->count());
        // 旧基线冻结的运行快照仍按原基线核对。
        $fourth = ChapterGenerationRun::whereHas('chapter', fn ($q) => $q->where('novel_id', $novel->id)->where('number', 4))->latest('id')->firstOrFail();
        app(LegacyContentSources::class)->assertPlanningSources($fourth);

        // 续写第5章接在新基线上，状态序号继续单调递增。
        $this->assertTrue($baselines->writable($novel, 5));
        $run = app(ProductionRunService::class)->extend($novel->id, $author, 1, null, '基线切换后续写', false);
        $run = $this->drain($run);
        $this->assertSame('completed', $run->status, $run->error ?? '');
        $fifth = $baselines->commitFor($candidate->refresh(), 5);
        $this->assertSame($candidate->id, $fifth->baseline_id);
        $this->assertSame(7, $fifth->previous_state_version);
        $this->assertSame(8, $fifth->state_version);
        $this->assertSame(5, count($baselines->chain($candidate)));
    }

    /** 引文对不上、篡改复制事件都不能通过；放弃候选后可以继续写作。 */
    public function test_candidate_baseline_rejects_bad_evidence_and_can_be_abandoned(): void
    {
        $author = User::factory()->create();
        $novel = $this->committedFour($author);
        $baselines = app(CanonicalBaselines::class);
        $candidate = $baselines->createCandidate($novel, 3, 'formal_revision', '测试', $author);
        $this->assertThrows(fn () => $baselines->createCandidate($novel->refresh(), 2, 'formal_revision', '第二个候选', $author), InvalidArgumentException::class);
        $source = $baselines->commitFor($baselines->current($novel), 3);
        $old = ChapterVersion::findOrFail($source->version_id);
        $body = '换了开头。'.$old->body;
        $version = ChapterVersion::create(['chapter_id' => $old->chapter_id, 'run_id' => $old->run_id, 'source_stage_id' => NovelStage::factory()->create(['novel_id' => Chapter::findOrFail($old->chapter_id)->novel_id, 'stage' => Stage::Content])->id, 'parent_version_id' => $old->id,
            'version' => (int) ChapterVersion::where('chapter_id', $old->chapter_id)->max('version') + 1, 'title' => $old->title, 'body' => $body, 'body_hash' => hash('sha256', $body),
            'character_count' => mb_strlen($body), 'count_version' => $old->count_version, 'created_at' => now()]);
        // 证据未随正文偏移，引文与新位置不符，拒绝。
        $events = StoryEvent::where('commit_id', $source->id)->get()->mapWithKeys(fn (StoryEvent $event): array => [$event->event_key => $event->evidence])->all();
        $foreshadows = ForeshadowEvidence::where('commit_id', $source->id)->where('baseline_id', $candidate->parent_id)->get()->mapWithKeys(fn (ForeshadowEvidence $entry): array => [$entry->id => $entry->evidence])->all();
        $this->assertThrows(fn () => $baselines->commitRevision($candidate, 3, $version, $events, $foreshadows, $author, '错误定位'), InvalidArgumentException::class, '证据引文与修订正文位置不一致');

        $this->reviseCommitted($candidate, 3, '夜深了。', $author);
        $baselines->rebase($candidate, $author);
        // 篡改复制事件的证据位置后，回放核对拒绝验证与切换。
        $copy = StoryEvent::whereIn('commit_id', CanonicalCommit::where('baseline_id', $candidate->id)->pluck('id'))->orderBy('id')->firstOrFail();
        $evidence = $copy->evidence;
        $evidence[0]['quote'] = '伪造引文';
        DB::table('story_events')->where('id', $copy->id)->update(['evidence' => json_encode($evidence, JSON_UNESCAPED_UNICODE)]);
        $this->assertThrows(fn () => $baselines->switchTo($candidate, $author, '尝试切换'), InvalidArgumentException::class);
        $this->assertSame('candidate', $candidate->refresh()->status);

        $baselines->abandon($candidate, '放弃测试');
        $this->assertTrue($baselines->writable($novel->refresh(), 5));
        $this->assertSame(4, count($baselines->chain($baselines->current($novel))));
    }

    /** 正式稿修订：建议逐条校验，只替换接受项；事实核对不通过不能提交；通过后进入候选基线，切换后正文更新、旧基线可读。 */
    /** 事件全部成立时，核对列出的新增事实或约束变化可由作者确认为有意修改；没有可确认的变化或理由为空不能确认。 */
    public function test_author_confirms_intended_new_facts_in_formal_revision(): void
    {
        $author = User::factory()->create();
        $novel = $this->committedFour($author);
        $service = app(FormalRevisionService::class);
        $ai = app(AiTextGenerationService::class);
        $revision = $service->start($novel, $author, 2, 2, '补一处衔接动作', 4);
        $this->formalVerdict = 'equivalent';
        $two = $revision->chapters()->sole();
        $two = $service->suggest($two->id, $ai);
        $two = $service->decide($two->id, $author, ['s1' => 'accept']);

        // 不等价的核对结果不能由作者确认放行。
        $this->formalVerdict = 'not_equivalent';
        $two = $service->verify($two->id, $ai);
        $this->assertThrows(fn () => $service->confirmFactChanges($two->id, $author, '有意修改'), InvalidArgumentException::class);

        // 只有新增事实时保留平移后的证据，作者确认后视为通过，确认记录留档并可提交、切换。
        $this->formalVerdict = 'new_facts';
        $two = $service->verify($two->id, $ai);
        $this->assertSame('failed', $two->status);
        $this->assertIsArray($two->equivalence['event_evidence']);
        $this->assertThrows(fn () => $service->confirmFactChanges($two->id, $author, ' '), InvalidArgumentException::class);
        // 改变的约束同样可确认；早于本功能、未保留证据的核对在证据可确定性平移时由程序补算。
        $this->formalVerdict = 'lost';
        $two = $service->verify($two->id, $ai);
        $this->assertSame(['原有的阴雨背景被改变'], $two->equivalence['lost_constraints']);
        $two->update(['equivalence' => [...$two->equivalence, 'event_evidence' => null, 'foreshadow_evidence' => null]]);
        $two = $service->confirmFactChanges($two->id, $author, '天气是有意补充的衔接');
        $this->assertSame(['原有的阴雨背景被改变'], $two->equivalence['author_confirmed_changes']['lost_constraints']);
        $this->assertIsArray($two->equivalence['event_evidence']);
        $this->assertSame('verified', $two->status);
        $this->assertSame($author->id, $two->equivalence['author_confirmed_changes']['actor_id']);
        $this->assertSame('verified', $service->commitCandidate($revision, $author)->status);
        $service->switchTo($revision->refresh(), $author, '确认修订');
        $this->assertStringContainsString('雨停了，', app(FormalChapterExport::class)->build($novel->id, 4, 'txt')['content']);
    }

    public function test_formal_revision_polishes_committed_chapter_through_candidate_baseline(): void
    {
        $author = User::factory()->create();
        $novel = $this->committedFour($author);
        $before = app(FormalChapterExport::class)->build($novel->id, 4, 'txt');
        $initial = app(CanonicalBaselines::class)->current($novel);
        $service = app(FormalRevisionService::class);
        $ai = app(AiTextGenerationService::class);
        $this->assertThrows(fn () => $service->start($novel, $author, 2, 5, '越界', 8), InvalidArgumentException::class);
        $this->assertThrows(fn () => $service->start($novel, $author, 2, 3, '去掉重复开头', 8, 'not-a-model'), InvalidArgumentException::class);
        $revision = $service->start($novel, $author, 2, 3, '去掉重复开头', 8);
        $this->assertFalse(app(CanonicalBaselines::class)->writable($novel->refresh(), 5));
        [$two, $three] = $revision->chapters()->get()->all();
        $this->assertSame([2, 3], [$two->chapter_number, $three->chapter_number]);
        $this->assertArrayHasKey('overused_phrases', $two->signals);

        $two = $service->suggest($two->id, $ai);
        $three = $service->suggest($three->id, $ai);
        $this->assertSame('suggested', $two->status);
        $this->assertSame([true, false], array_column($two->suggestions, 'valid'));
        $this->assertSame('原句不在该段或在该段出现多次', $two->suggestions[1]['invalid_reason']);
        $this->assertThrows(fn () => $service->decide($two->id, $author, ['s2' => 'accept']), InvalidArgumentException::class);
        $two = $service->decide($two->id, $author, ['s1' => 'accept', 's2' => 'reject']);
        $three = $service->decide($three->id, $author, ['s1' => 'exception']);
        $this->assertSame('decided', $two->status);
        $this->assertSame('unchanged', $three->status);
        $source = ChapterVersion::findOrFail($two->source_version_id)->body;
        $candidate = ChapterVersion::findOrFail($two->candidate_version_id)->body;
        $this->assertSame('雨停了，'.$source, $candidate);

        // 核对不等价、或声称等价却列出新增事实，都不能通过，也不能提交候选基线。
        $this->formalVerdict = 'not_equivalent';
        $this->assertSame('failed', $service->verify($two->id, $ai)->status);
        $this->formalVerdict = 'new_facts';
        $two = $service->verify($two->id, $ai);
        $this->assertSame('failed', $two->status);
        $this->assertSame(['新增了雨停的天气事实'], $two->equivalence['new_facts']);
        $this->assertThrows(fn () => $service->commitCandidate($revision, $author), InvalidArgumentException::class);
        $this->formalVerdict = 'equivalent';
        $two = $service->verify($two->id, $ai);
        $this->assertSame('verified', $two->status, (string) $two->error);
        $this->assertSame(5, $revision->refresh()->requests_used);

        $baseline = $service->commitCandidate($revision, $author);
        $this->assertSame('verified', $baseline->status);
        $this->assertSame([2], $baseline->verification['changed_chapters']);
        $this->assertSame($before['content'], app(FormalChapterExport::class)->build($novel->id, 4, 'txt')['content']);
        $service->switchTo($revision->refresh(), $author, '确认润色');
        $this->assertSame('switched', $revision->refresh()->status);
        $after = app(FormalChapterExport::class)->build($novel->id, 4, 'txt');
        $this->assertStringContainsString('雨停了，', $after['content']);
        $this->assertSame($before['content'], app(FormalChapterExport::class)->build($novel->id, 4, 'txt', $initial->id)['content']);
        app(StoryStateReplay::class)->atChapter($novel->refresh(), 4);
        app(ForeshadowLedger::class)->context($novel, 5);
        $this->assertTrue(app(CanonicalBaselines::class)->writable($novel, 5));

        // 第二次修订即使记下的请求次数已经达到旧上限，仍可继续为下一章生成建议。
        $second = $service->start($novel, $author, 1, 2, '再润色一次', 1);
        [$one, $twoAgain] = $second->chapters()->get()->all();
        $this->assertSame('suggested', $service->suggest($one->id, $ai)->status);
        $this->assertSame(1, $second->refresh()->requests_used);
        $this->assertSame('suggested', $service->suggest($twoAgain->id, $ai)->status);
        $this->assertSame(2, $second->refresh()->requests_used);
        $service->abandon($second, '测试放弃');
        $this->assertTrue(app(CanonicalBaselines::class)->writable($novel->refresh(), 5));
    }

    /** 前章正式正文人工改过后，后续章的正式稿修订仍能提交候选基线；写入后验证失败也可以再提交。 */
    public function test_formal_revision_commits_after_prior_manual_edit_and_retries_written_candidate(): void
    {
        $author = User::factory()->create();
        $novel = $this->committedFour($author);
        $first = Chapter::where('novel_id', $novel->id)->where('number', 1)->firstOrFail();
        $formal = ChapterVersion::findOrFail($first->formal_version_id);
        app(FormalBodyEdit::class)->replace($formal, $formal->title, "雨停了。\n".$formal->body);
        $this->assertSame(2, app(StoryStateReplay::class)->atChapter($novel->fresh(), 2)['chapter']);
        $service = app(FormalRevisionService::class);
        $ai = app(AiTextGenerationService::class);
        $revision = $service->start($novel->fresh(), $author, 2, 2, '只改表达');
        $chapter = $revision->chapters()->sole();
        $chapter = $service->suggest($chapter->id, $ai);
        $chapter = $service->decide($chapter->id, $author, ['s1' => 'accept', 's2' => 'reject']);
        $this->formalVerdict = 'equivalent';
        $chapter = $service->verify($chapter->id, $ai);
        $this->assertSame('verified', $chapter->status, (string) $chapter->error);
        $baselines = app(CanonicalBaselines::class);
        $candidate = CanonicalBaseline::findOrFail($revision->baseline_id);
        $foreshadowEvidence = [];
        foreach ($chapter->equivalence['foreshadow_evidence'] ?? [] as $key => $entry) {
            $evidence = $entry['main'];
            if (isset($entry['source']['all_evidence'])) {
                $evidence['all_evidence'] = $entry['all'];
            }
            $foreshadowEvidence[(int) substr((string) $key, 1)] = $evidence;
        }
        $baselines->commitRevision($candidate, 2, ChapterVersion::findOrFail($chapter->candidate_version_id),
            $chapter->equivalence['event_evidence'], $foreshadowEvidence, $author, '模拟验证前已写入');
        $chapter->update(['status' => 'committed']);
        $this->assertSame('candidate', $candidate->refresh()->status);
        $this->assertSame('verified', $service->commitCandidate($revision->refresh(), $author)->status);
        $this->assertSame('ready', $revision->refresh()->status);
        $service->abandon($revision->refresh(), '测试放弃');
    }

    /** 正式稿修订页面：发起、排队生成建议、逐条取舍并查看改动；修订进行中不能再发起新的修订。 */
    public function test_formal_revision_page_drives_suggest_and_decide(): void
    {
        $author = User::factory()->create();
        $novel = $this->committedFour($author);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($author);
        $page = Livewire::test(FormalRevisions::class, ['record' => $novel->id])->assertSuccessful()->assertSee('尚未发起');
        Livewire::test(FormalRevisions::class, ['record' => $novel->id])->mountAction('start')->assertActionDataSet(['from' => 1, 'to' => 4, 'model' => $novel->generation_config['model']])
            ->assertDontSee('本次最多请求次数');
        $page->callAction('start', ['from' => 1, 'to' => 2, 'intent' => '去掉重复开头', 'model' => $novel->generation_config['model'], 'accept' => true])->assertHasNoActionErrors()->assertNotified('已发起正式稿修订');
        $revision = FormalRevision::sole();
        $this->assertSame($novel->generation_config['model'], $revision->model);
        $first = $revision->chapters()->firstOrFail();
        $page = Livewire::test(FormalRevisions::class, ['record' => $novel->id])->assertActionHidden('start')
            ->assertSee('第1～2章')->assertSee('已用请求 0 次')->assertSee('模型 '.$revision->model)->assertDontSee('最近错误')
            ->callTableAction('suggest', $first)->assertNotified('已排队生成建议');
        Queue::assertPushed(FormalRevisionStepJob::class, fn (FormalRevisionStepJob $job): bool => $job->chapterId === $first->id && $job->step === 'suggest');
        (new FormalRevisionStepJob($first->id, 'suggest'))->handle(app(FormalRevisionService::class), app(AiTextGenerationService::class));
        Livewire::test(FormalRevisions::class, ['record' => $novel->id])
            ->callTableAction('decide', $first->refresh(), ['s1' => 'accept', 's2' => 'reject'])->assertHasNoTableActionErrors()->assertNotified('已保存取舍')
            ->assertTableActionVisible('diff', $first->refresh())->assertTableActionVisible('verify', $first);
        $this->assertSame('decided', $first->status);
    }

    /** 已用请求达到旧上限后，事实核对仍会排队并完成。 */
    public function test_formal_revision_verify_continues_after_recorded_request_limit(): void
    {
        $author = User::factory()->create();
        $novel = $this->committedFour($author);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($author);
        $revision = app(FormalRevisionService::class)->start($novel, $author, 1, 1, '只改表达', 1);
        $chapter = $revision->chapters()->sole();
        (new FormalRevisionStepJob($chapter->id, 'suggest'))->handle(app(FormalRevisionService::class), app(AiTextGenerationService::class));
        $chapter->refresh();
        app(FormalRevisionService::class)->decide($chapter->id, $author, collect($chapter->suggestions)->mapWithKeys(fn (array $suggestion): array => [$suggestion['id'] => $suggestion['valid'] ? 'accept' : 'reject'])->all());
        $this->assertSame('decided', $chapter->refresh()->status);
        $this->assertSame(1, $revision->refresh()->requests_used);
        $this->formalVerdict = 'equivalent';
        Livewire::test(FormalRevisions::class, ['record' => $novel->id])
            ->assertSee('已用请求 1 次')
            ->assertDontSee('已用完授权')
            ->callTableAction('verify', $chapter->refresh())
            ->assertNotified('已排队事实核对');
        Queue::assertPushed(FormalRevisionStepJob::class, fn (FormalRevisionStepJob $job): bool => $job->chapterId === $chapter->id && $job->step === 'verify');
        (new FormalRevisionStepJob($chapter->id, 'verify'))->handle(app(FormalRevisionService::class), app(AiTextGenerationService::class));
        $this->assertSame('verified', $chapter->refresh()->status, (string) $chapter->error);
        $this->assertSame(2, $revision->refresh()->requests_used);
    }

    /** 建议条数不设上限：返回多少条就逐条校验多少条。 */
    public function test_formal_revision_keeps_every_returned_suggestion(): void
    {
        $items = [];
        for ($index = 1; $index <= 13; $index++) {
            $items[] = ['paragraph' => 1, 'quote' => '雨停了。', 'replacement' => '雨停了'.$index.'。', 'problem' => '润色'];
        }
        $result = FormalRevisionContract::suggestions(['suggestions' => $items], "雨停了。\n她出门。");
        $this->assertCount(13, $result);
        $this->assertSame('s13', $result[12]['id']);
        $this->assertStringNotContainsString('最多12条', FormalRevisionContract::instructions('suggest'));
        $this->assertStringContainsString('rejected_check', FormalRevisionContract::instructions('suggest'));
    }

    /** 风格化润色：勾选后按本书文风填好修订意图；“全部采纳”只采纳能定位的建议。 */
    public function test_style_polish_intent_and_accept_all(): void
    {
        $author = User::factory()->create();
        $novel = $this->committedFour($author);
        $novel->update(['story_profile' => StoryProfile::freeze(null, 'colloquial')]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($author);
        Livewire::test(FormalRevisions::class, ['record' => $novel->id])->mountAction('start')->setActionData(['style_polish' => true])
            ->assertActionDataSet(fn (array $data): bool => str_contains($data['intent'], '按本书文风「生活口语 · 泼辣」润色') && str_contains($data['intent'], '不改事实'))
            ->setActionData(['from' => 1, 'to' => 1, 'model' => $novel->generation_config['model'], 'accept' => true])->callMountedAction()->assertHasNoActionErrors();
        $first = FormalRevision::sole()->chapters()->firstOrFail();
        (new FormalRevisionStepJob($first->id, 'suggest'))->handle(app(FormalRevisionService::class), app(AiTextGenerationService::class));
        Livewire::test(FormalRevisions::class, ['record' => $novel->id])->callTableAction('acceptAll', $first->refresh())->assertNotified('已采纳本章全部有效建议');
        $this->assertSame(['s1' => 'accept', 's2' => 'reject'], $first->refresh()->decisions);
    }

    /** 已提交的单章从正文页发起正式稿修订，只建任务，不发模型请求。 */
    public function test_committed_chapter_starts_ai_polish_without_dispatching(): void
    {
        $author = User::factory()->create();
        $novel = $this->committedFour($author);
        $novel->update(['story_profile' => StoryProfile::freeze(null, 'colloquial')]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($author);
        $intent = StoryProfile::polishIntent($novel->fresh()->story_profile);
        Livewire::test(ViewChapterContent::class, ['record' => $novel->id])
            ->assertActionVisible('reduceAiFlavorCommitted')
            ->callAction('reduceAiFlavorCommitted', ['intent' => $intent, 'model' => 'gpt-4.1', 'accept' => true])
            ->assertHasNoActionErrors()
            ->assertNotified('已发起本章正式稿修订')
            ->assertSee('正式稿修订已发起')
            ->assertSee('还没有发送模型请求')
            ->assertSee('打开正式稿修订')
            ->assertActionVisible('openFormalRevision');
        $revision = FormalRevision::sole();
        $this->assertSame([$novel->chapters_done, $novel->chapters_done], [$revision->from_chapter, $revision->to_chapter]);
        $this->assertSame($intent, $revision->intent);
        $this->assertSame('gpt-4.1', $revision->model);
        $this->assertSame(0, $revision->requests_used);
        $this->assertSame('pending', $revision->chapters()->sole()->status);
        Livewire::test(ViewChapterContent::class, ['record' => $novel->id])->assertActionHidden('reduceAiFlavorCommitted')
            ->assertSee('正式稿修订已发起')->assertActionVisible('openFormalRevision');
    }

    /** 核对失败后可以带着失败原因重新生成建议，页面标出导致未通过的已接受建议。 */
    public function test_failed_formal_revision_can_regenerate_suggestions_and_names_the_cause(): void
    {
        $author = User::factory()->create();
        $novel = $this->committedFour($author);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($author);
        $service = app(FormalRevisionService::class);
        $ai = app(AiTextGenerationService::class);
        $revision = $service->start($novel, $author, 1, 1, '只改表达');
        $this->assertSame($novel->generation_config['model'], $revision->model);
        $chapter = $revision->chapters()->sole();
        $chapter = $service->suggest($chapter->id, $ai);
        $chapter = $service->decide($chapter->id, $author, ['s1' => 'accept', 's2' => 'reject']);
        $this->formalVerdict = 'not_equivalent';
        $chapter = $service->verify($chapter->id, $ai);
        $this->assertSame('failed', $chapter->status);
        $this->assertSame(['s1'], array_column($chapter->equivalence['implicated_suggestions'], 'id'));
        $this->assertSame(['s1'], array_column($service->implicatedSuggestions($chapter), 'id'));
        $legacy = $chapter->equivalence;
        unset($legacy['implicated_suggestions']);
        $chapter->update(['equivalence' => $legacy]);
        $this->assertSame(['s1'], array_column($service->implicatedSuggestions($chapter->refresh()), 'id'));
        Livewire::test(FormalRevisions::class, ['record' => $novel->id])
            ->assertSee('导致未通过')
            ->assertSee('s1 第1段')
            ->assertTableActionVisible('suggest', $chapter)
            ->mountTableAction('decide', $chapter)
            ->assertSee('核对未通过');
        $this->expectRejectedCheck = true;
        $service->dispatch([$chapter->id], 'suggest');
        Queue::assertPushed(FormalRevisionStepJob::class, fn (FormalRevisionStepJob $job): bool => $job->chapterId === $chapter->id && $job->step === 'suggest');
        $chapter = $service->suggest($chapter->id, $ai);
        $this->assertSame('suggested', $chapter->status);
        $this->assertNull($chapter->equivalence);
        $this->assertFalse($this->expectRejectedCheck);
        $service->abandon($revision->refresh(), '测试放弃');
    }

    /** 正式稿修订的假供应商：建议把第1段整段加上开头语，并附一条引文不存在的建议；核对按设定给出结论并重新定位待定位证据。
     * @return array<string, mixed>
     */
    private function formalRevisionResponse(Request $request, CostLog $log): array
    {
        $payload = self::requestPayload($request, '冻结输入：');
        if ($log->request_parameters['revision_purpose'] === 'suggest') {
            if ($this->expectRejectedCheck) {
                $this->assertArrayHasKey('rejected_check', $payload);
                $this->assertNotSame([], $payload['rejected_check']['failed_events']);
                $this->assertNotSame([], $payload['rejected_check']['implicated_suggestions']);
                $this->expectRejectedCheck = false;
            } else {
                $this->assertArrayNotHasKey('rejected_check', $payload);
            }
            $first = $payload['paragraphs'][0]['text'];

            return ['suggestions' => [['paragraph' => 1, 'quote' => $first, 'replacement' => '雨停了，'.$first, 'problem' => '开头与近章雷同'],
                ['paragraph' => 1, 'quote' => '不存在的原句', 'replacement' => '改法', 'problem' => '无效建议']]];
        }
        $changed = $payload['changed_paragraphs'][0] ?? ['paragraph' => 1, 'after' => ''];

        return ['verdict' => $this->formalVerdict === 'not_equivalent' ? 'not_equivalent' : 'equivalent', 'summary' => '隔离核对',
            'event_checks' => array_map(fn (array $event): array => ['event_key' => $event['event_key'], 'holds' => $this->formalVerdict !== 'not_equivalent', 'reason' => '隔离核对'], $payload['events']),
            'new_facts' => $this->formalVerdict === 'new_facts' ? ['新增了雨停的天气事实'] : [], 'lost_constraints' => $this->formalVerdict === 'lost' ? ['原有的阴雨背景被改变'] : [], 'literary_issues' => [],
            'relocations' => array_map(fn (array $item): array => ['ref' => $item['ref'], 'paragraph' => $changed['paragraph'], 'quote' => mb_substr($changed['after'], 0, 6)], $payload['unresolved'])];
    }

    /** 整章重写重新冻结上一章交接；细纲第一场对不上未完场面时丢弃旧细纲并重新规划。 */
    public function test_rewrite_refreezes_handoff_and_replans_mismatched_opening_scene(): void
    {
        $author = User::factory()->create();
        $run = $this->drain(app(ProductionRunService::class)->start([...B02SettingTest::input(), 'chapter_length_policy' => ['min_characters' => 20, 'max_characters' => 300]], $author, true, false, chapterLimit: 1));
        $this->assertSame('completed', $run->status, $run->error ?? '');
        $novel = Novel::findOrFail($run->novel_id);
        $first = Chapter::where('novel_id', $novel->id)->where('number', 1)->firstOrFail();
        $check = ChapterProgressionCheck::where('chapter_id', $first->id)->latest('id')->firstOrFail();
        $result = $check->result;
        $result['handoff'] = ['story_time' => '夜里', 'location' => '灯塔', 'open_promises' => []];
        DB::table('chapter_progression_checks')->where('id', $check->id)->update(['result' => PlanningJson::encode($result)]);
        $handoff = ChapterHandoff::previous($novel->fresh(), 2);
        $opening = ChapterHandoff::unfinishedOpening($novel->fresh(), 2);
        $this->assertNotNull($handoff);
        $this->assertNotNull($opening);
        $parent = app(ContentGenerationService::class)->start($novel->fresh(), $author, reason: '手动第2章', chapterNumber: 2);
        $this->assertSame($handoff, $parent->snapshot['previous_handoff']);
        for ($i = 0; $i < 10 && $parent->status === 'pending'; $i++) {
            app(ContentExecutionService::class)->runStep($parent->id, $parent->invocation_id, app(AiTextGenerationService::class));
            $parent->refresh();
        }
        $this->assertNotNull($parent->plan_data);
        $this->assertSame('灯塔', $parent->plan_data['scenes'][0]['place']);
        $snapshot = $parent->snapshot;
        unset($snapshot['previous_handoff'], $snapshot['unfinished_opening']);
        $plan = $parent->plan_data;
        $plan['scenes'][0]['place'] = '与上一章结束地点不同的灶间';
        $fine = NovelStage::findOrFail($parent->fine_stage_id);
        $output = $fine->output;
        $output['data']['result'] = $plan;
        DB::table('novel_stages')->where('id', $fine->id)->update(['output' => PlanningJson::encode($output)]);
        DB::table('chapter_generation_runs')->where('id', $parent->id)->update([
            'snapshot' => PlanningJson::encode($snapshot),
            'plan_data' => PlanningJson::encode($plan),
            'input_hash' => PlanningJson::hash([$snapshot, $parent->config]),
        ]);
        $parent->refresh();
        $this->assertArrayNotHasKey('previous_handoff', $parent->snapshot);
        $child = app(ContentGenerationService::class)->recover($parent->id, $author, '整章重写并接回上一章交接', rewrite: true);
        $this->assertSame($handoff, $child->snapshot['previous_handoff']);
        $this->assertSame($opening['location'], $child->snapshot['unfinished_opening']['location']);
        $this->assertSame('fine', $child->next_step);
        $this->assertNull($child->plan_data);
        $this->assertNull($child->fine_stage_id);
        $this->assertSame('与上一章结束地点不同的灶间', $parent->fresh()->plan_data['scenes'][0]['place']);
    }

    /** 前一章正式正文被人工改过后，下一章人工编辑仍能打开；保存新候选时按当前前文重新冻结。 */
    public function test_editor_opens_after_prior_formal_body_was_manually_edited(): void
    {
        $author = User::factory()->create();
        $run = $this->drain(app(ProductionRunService::class)->start([...B02SettingTest::input(), 'chapter_length_policy' => ['min_characters' => 20, 'max_characters' => 300]], $author, true, false, chapterLimit: 1));
        $this->assertSame('completed', $run->status, $run->error ?? '');
        $novel = Novel::findOrFail($run->novel_id);
        $first = Chapter::where('novel_id', $novel->id)->where('number', 1)->firstOrFail();
        $formal = ChapterVersion::findOrFail($first->formal_version_id);
        $parent = app(ContentGenerationService::class)->start($novel->fresh(), $author, reason: '手动第2章', chapterNumber: 2);
        for ($i = 0; $i < 12 && $parent->status === 'pending'; $i++) {
            app(ContentExecutionService::class)->runStep($parent->id, $parent->invocation_id, app(AiTextGenerationService::class));
            $parent->refresh();
        }
        $candidate = ChapterVersion::findOrFail($parent->chapter->fresh()->current_candidate_version_id);
        $frozenHash = $parent->snapshot['prior_context']['chapters'][0]['body_hash'];
        $edited = app(FormalBodyEdit::class)->replace($formal, $formal->title, $formal->body."\n她把改过的一句补在章末。");
        $this->assertNotSame($frozenHash, $edited->body_hash);
        try {
            app(LegacyContentSources::class)->assertPlanningSources($parent->fresh());
            $this->fail('前一章正式正文改过后，旧运行仍应对不上前文摘要');
        } catch (InvalidArgumentException $error) {
            $this->assertSame('首章冻结来源不匹配：前文摘要与正式来源', $error->getMessage());
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($author);
        $novel->refresh()->update(['status' => NovelStatus::Paused]);
        Livewire::withQueryParams(['chapter' => 2])->test(EditChapterDraft::class, ['record' => $novel->id])
            ->assertSet('versionId', $candidate->id)
            ->assertSee('候选标题')
            ->assertSee('前一章的正式正文已经改过')
            ->assertDontSee('暂不能编辑');

        $drafts = app(ManualContentDrafts::class);
        $revision = $drafts->save($novel->id, $candidate->id, $author, $candidate->title, $candidate->body."\n她记下这一处改动。", 0);
        $saved = app(ContentGenerationService::class)->saveManualCandidate($novel->id, $candidate->id, $author, $revision, '前文改过后继续人工修改');
        $child = ChapterGenerationRun::findOrFail($saved->run_id);
        $this->assertSame($edited->body_hash, $child->snapshot['prior_context']['chapters'][0]['body_hash']);
        $this->assertSame($frozenHash, $parent->fresh()->snapshot['prior_context']['chapters'][0]['body_hash']);
        app(LegacyContentSources::class)->assertPlanningSources($child);
    }

    /** 前一章正式正文被人工改过后，仍可记录当前候选的全文核对；提交准备按当前前文冻结，旧运行快照不动。 */
    public function test_reading_review_records_after_prior_formal_body_was_manually_edited(): void
    {
        $author = User::factory()->create();
        $run = $this->drain(app(ProductionRunService::class)->start([...B02SettingTest::input(), 'chapter_length_policy' => ['min_characters' => 20, 'max_characters' => 300]], $author, true, false, chapterLimit: 1));
        $this->assertSame('completed', $run->status, $run->error ?? '');
        $novel = Novel::findOrFail($run->novel_id);
        $first = Chapter::where('novel_id', $novel->id)->where('number', 1)->firstOrFail();
        $formal = ChapterVersion::findOrFail($first->formal_version_id);
        $parent = app(ContentGenerationService::class)->start($novel->fresh(), $author, reason: '手动第2章', chapterNumber: 2);
        for ($i = 0; $i < 12 && $parent->status === 'pending'; $i++) {
            app(ContentExecutionService::class)->runStep($parent->id, $parent->invocation_id, app(AiTextGenerationService::class));
            $parent->refresh();
        }
        $this->assertSame('awaiting_review', $parent->stop_reason);
        $frozenHash = $parent->snapshot['prior_context']['chapters'][0]['body_hash'];
        $edited = app(FormalBodyEdit::class)->replace($formal, $formal->title, $formal->body."\n她把改过的一句补在章末。");
        $this->assertNotSame($frozenHash, $edited->body_hash);
        try {
            app(ContentGenerationService::class)->assertFrozenSources($parent->fresh());
            $this->fail('前一章正式正文改过后，旧运行仍应对不上前文摘要');
        } catch (InvalidArgumentException $error) {
            $this->assertSame('首章冻结来源不匹配：前文摘要与正式来源', $error->getMessage());
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($author);
        $novel->refresh()->update(['status' => NovelStatus::Paused]);
        Livewire::withQueryParams(['chapter' => 2])->test(ViewChapterContent::class, ['record' => $novel->id])
            ->assertSee('记录全文核对')
            ->callAction('fullReading', ['accepted' => true, 'notes' => '前文改过后核对当前正文'])
            ->assertHasNoActionErrors();
        $parent->refresh();
        $this->assertSame('b04_accepted', $parent->stop_reason);
        $this->assertSame($frozenHash, $parent->snapshot['prior_context']['chapters'][0]['body_hash']);

        $submission = app(ChapterSubmissionService::class)->prepare($parent->chapter->fresh()->current_candidate_version_id, $author, 1, '前文改过后提交准备', dispatch: false);
        $this->assertSame($edited->body_hash, $submission->snapshot['content_sources']['prior_context']['chapters'][0]['body_hash']);
        $this->assertSame($frozenHash, $parent->fresh()->snapshot['prior_context']['chapters'][0]['body_hash']);
        app(ChapterSubmissionService::class)->assertCurrent($submission);
    }
}
