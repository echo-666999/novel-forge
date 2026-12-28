<?php

namespace Tests\Feature;

use App\Enums\GenerationMode;
use App\Enums\NovelStatus;
use App\Enums\Stage;
use App\Enums\StageStatus;
use App\Filament\Resources\Novels\Pages\BlueprintVersions;
use App\Filament\Resources\Novels\Pages\ConfirmSettingVersion;
use App\Filament\Resources\Novels\Pages\StoryStructurePlan;
use App\Filament\Resources\Novels\Pages\ViewForeshadows;
use App\Filament\Resources\Novels\Pages\ViewMasterOutline;
use App\Filament\Resources\Novels\Pages\ViewNovel;
use App\Filament\Resources\Novels\Pages\ViewOutlinePlan;
use App\Jobs\RunOutlineBatchJob;
use App\Jobs\RunSettingJob;
use App\Models\Chapter;
use App\Models\CostLog;
use App\Models\Foreshadow;
use App\Models\Novel;
use App\Models\NovelOutlinePlan;
use App\Models\NovelSettingConfirmation;
use App\Models\NovelStage;
use App\Models\ProductionRun;
use App\Models\StoryStructureVersion;
use App\Models\User;
use App\Services\Pipeline\ConfirmSettingService;
use App\Services\Pipeline\ForeshadowLedger;
use App\Services\Pipeline\MasterOutline;
use App\Services\Pipeline\NovelProgressQuery;
use App\Services\Pipeline\OutlineExecutor;
use App\Services\Pipeline\OutlineForeshadows;
use App\Services\Pipeline\OutlineGenerationService;
use App\Services\Pipeline\OutlineRhythm;
use App\Services\Pipeline\OutlineSchema;
use App\Services\Pipeline\OutlineThreads;
use App\Services\Pipeline\PlanningJson;
use App\Services\Pipeline\RunControlService;
use App\Services\Pipeline\SettingExecutor;
use App\Services\Pipeline\SocialOrder;
use Database\Factories\NovelSettingConfirmationFactory;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;
use Tests\Unit\SocialOrderTest;

/** 在隔离内存库通过真实 SDK 协议验证长篇分批、作者确认和重试边界。 */
class B03OutlineTest extends TestCase
{
    use DatabaseMigrations;

    /** SQLite 只执行应用迁移。
     * @return array<string, mixed>
     */
    protected function migrateFreshUsing(): array
    {
        return ['--path' => ['database/migrations', 'database/settings']];
    }

    /** 工厂用户、假队列和禁止外网，任何调用必须命中测试响应。 */
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.env' => 'local', 'ai.providers.openai.key' => 'sk-b03-test-key', 'ai.providers.openai.url' => 'https://api.openai.com/v1']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create());
        Queue::fake();
        Http::preventStrayRequests();
    }

    /** 仅清理内存夹具后允许迁移回滚，不触碰实际作者确认或数据库。 */
    protected function tearDown(): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame(0, Chapter::query()->count());
        foreach (['production_runs', 'story_structure_versions', 'foreshadow_evidence', 'foreshadows', 'novel_outline_chapters', 'novel_outline_plans', 'novel_setting_confirmations'] as $table) {
            DB::table($table)->delete();
        }
        DB::table('novels')->update(['generation_mode' => 'simulation']);
        parent::tearDown();
    }

    /** 一次最多十章的独立候选样本；前后差异可由后续正文检查定位。
     * @return array<string, mixed>
     */
    public static function batch(int $start = 1, int $end = 10, int $total = 10, bool $rhythm = true): array
    {
        $chapters = [];
        foreach (range($start, $end) as $number) {
            $chapters[] = ['chapter_number' => $number, 'title' => '档案室的第'.$number.'份证据', 'summary' => '主角核查档案并找出新的航线信息。', 'objective' => '确认第'.$number.'份线索', 'conflict' => '记录被人刻意涂改', 'hook' => '签名指向下一处调查地点',
                'progression_points' => [['change_type' => 'information', 'subject' => '林澈', 'before' => '缺少第'.$number.'份航线证据', 'action' => '比对原档与来信', 'after' => '取得第'.$number.'份可验证航线证据', 'verification' => '正文呈现比对过程和新证据，改变下一步调查目的地']]];
            // 新计划冻结爽点节奏：每三章一次中兑现，钩子类型轮换。
            if ($rhythm) {
                $chapters[array_key_last($chapters)]['rhythm'] = ['payoff' => ['type' => '揭秘', 'size' => $number % 3 === 0 ? 'medium' : 'small', 'description' => '林澈当众拿出第'.$number.'份证据，篡改者的帮手脸色发白。'],
                    'emotional_peak' => '林澈对着涂改的签名压住火气', 'hook_type' => array_keys(OutlineRhythm::HOOK_TYPES)[$number % 5]];
            }
        }
        $result = ['chapters' => $chapters, 'handoff' => ['continuity_summary' => '候选规划推进到第'.$end.'章，下一章承接已取得的证据。', 'open_threads' => ['幕后篡改者仍待揭示']]];
        if ($start === 1) {
            $result['roadmap'] = ['whole_story_summary' => '主角沿证据链寻找失踪师父并揭开篡改旧案的动机。', 'ending_direction' => '师徒重逢并公开证据，人物选择承担代价。', 'major_turning_points' => [['chapter_number' => $total, 'change' => '查明篡改者并完成主要调查']]];
        }

        return $result;
    }

    /** 细卷纲夹具：约二十章一个单元，不足的并入最后一个单元。
     * @return array{units: list<array<string, mixed>>}
     */
    public static function volumeDetail(int $start, int $end): array
    {
        $units = [];
        for ($from = $start; $from <= $end; $from += 20) {
            $to = $end - $from < 30 ? $end : $from + 19;
            $units[] = ['title' => '单元'.(count($units) + 1), 'start' => $from, 'end' => $to, 'goal' => '找到原档', 'turning_point' => '原档被调包', 'climax' => '当众对质', 'ending_state' => '拿到新线索'];
            if ($to === $end) {
                break;
            }
        }

        return ['units' => $units];
    }

    /** 全书大纲夹具：不足二十章一卷，二十章及以上分成多卷，每卷一弧；自动生产测试用它走完全书大纲和按卷滚动。
     * @return array<string, mixed>
     */
    public static function masterOutline(int $total): array
    {
        // 二十章及以上按每卷至少五章、最多八卷分卷，自动生产测试会走到“写到最后一卷时生成下一卷”。
        $size = $total < 20 ? $total : max(5, (int) ceil($total / MasterOutline::MAX_VOLUMES));
        $volumes = [];
        for ($start = 1; $start <= $total; $start += $size) {
            $node = ['title' => '第'.(count($volumes) + 1).'卷', 'start' => $start, 'end' => min($total, $start + $size - 1), 'goal' => '找到师父', 'climax' => '师徒重逢', 'ending_state' => '真相公开'];
            $volumes[] = [...$node, 'opponent' => '篡改者', 'threads_in_play' => ['A'], 'arcs' => [[...$node, 'turning_point' => '找到原档']]];
        }

        return ['whole_story_summary' => '主角沿证据链寻找失踪师父并揭开篡改旧案的动机。', 'ending_direction' => '师徒重逢并公开证据。', 'protagonist_arc' => '从怕事到担当。',
            'major_turning_points' => [['chapter_number' => $total, 'change' => '查明篡改者']],
            'threads' => [['key' => 'A', 'name' => '追查旧航线', 'type' => 'main', 'owner' => '林澈', 'goal' => '找到师父']], 'foreshadows' => [],
            'volumes' => $volumes];
    }

    /** 按 SDK 真实 HTTP 协议返回批次，回调可检查请求前已提交的意图。 */
    private function fakeBatches(): void
    {
        Http::fake(['https://api.openai.com/v1/responses' => function (Request $request) {
            $log = CostLog::query()->latest('id')->firstOrFail();
            $range = $log->request_parameters['range'];
            $this->assertSame(0, DB::transactionLevel());
            $this->assertSame('pending', $log->status);
            $this->assertSame(16384, $request['max_output_tokens']);
            $this->assertTrue($request['text']['format']['strict']);
            $this->assertSame($range['start'], $request['text']['format']['schema']['properties']['chapters']['items']['properties']['chapter_number']['minimum']);

            return Http::response(B02SettingTest::response(json_encode(self::batch($range['start'], $range['end'], $range['total']), JSON_UNESCAPED_UNICODE)));
        }]);
    }

    /** 确定性消费已捕获的固定批次消息，不能无限循环或意外调用外网。 */
    private function drain(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $job = Queue::pushed(RunOutlineBatchJob::class)->get($i);
            if ($job === null) {
                return;
            }
            $job->handle(app(OutlineGenerationService::class), app(OutlineExecutor::class));
        }
        $this->fail('测试批次数超过固定保护上限');
    }

    /** 每批十章，整批完成后才推进，并保持模拟任务与旧设定回调隔离。 */
    public function test_ten_chapter_outline_and_read_only_page_use_real_protocol_once(): void
    {
        $confirmation = NovelSettingConfirmation::factory()->create(['confirmed_by' => auth()->id()]);
        $novel = $confirmation->novel;
        $this->assertTrue($confirmation->hasValidHash());
        $plan = app(OutlineGenerationService::class)->start($novel, $confirmation->id, auth()->user());
        $this->assertSame(16384, $plan->config['max_output_tokens']);
        $oldJob = new RunSettingJob($novel->id, $novel->generation_config['invocation_id']);
        $oldJob->handle(app(SettingExecutor::class));
        $oldJob->failed(new RuntimeException('迟到设定回调'));
        $this->assertSame(NovelStatus::Pending, $novel->fresh()->status);
        $this->fakeBatches();
        $job = Queue::pushed(RunOutlineBatchJob::class)->sole();
        $job->handle(app(OutlineGenerationService::class), app(OutlineExecutor::class));
        $before = $plan->fresh()->getRawOriginal();
        $job->handle(app(OutlineGenerationService::class), app(OutlineExecutor::class));
        $job->failed(new RuntimeException('迟到失败'));
        $this->assertSame($before, $plan->fresh()->getRawOriginal());
        $this->assertSame('completed', $plan->fresh()->status);
        $this->assertSame(11, $plan->fresh()->next_chapter);
        $this->assertSame(10, $plan->chapters()->count());
        $this->assertSame('chapter-1-point-1', $plan->chapters()->first()->progression_points[0]['id']);
        $this->assertSame(Stage::FineOutline, $novel->fresh()->current_stage);
        $this->assertSame(2, $novel->fresh()->execution_count);
        $this->assertSame('33.33', $novel->fresh()->progress);
        $this->assertSame('unknown', CostLog::query()->sole()->billing_status);
        Livewire::test(ViewMasterOutline::class, ['record' => $novel->id])->assertSee('章节大纲已完成')->assertDontSee('停止原因')->assertSee('请求与费用记录')->assertSee('1 个大纲批次请求')->assertDontSee('确认设定记录编号');
        // 章节大纲页只放章纲表，全书层面的内容不在这里。
        // 默认树形：按章列出章名与“推进点”按钮，按钮直接打开表格的同名动作。
        Livewire::test(ViewOutlinePlan::class, ['record' => $novel->id])->assertSet('display', 'tree')->assertSee('全部章节')->assertSee($plan->chapters()->first()->title)->assertSee('推进点（')
            ->call('mountTableAction', 'readChapter', (string) $plan->chapters()->first()->id)->assertActionMounted(TestAction::make('readChapter')->table($plan->chapters()->first()))
            // 树形视图下表格隐藏，弹窗由树形模板渲染，否则按钮点了没有反应；两种视图都只渲染一份。
            ->tap(fn ($page) => $this->assertSame(1, substr_count($page->html(), 'filamentActionModals')));
        $this->assertSame(1, substr_count(Livewire::test(ViewOutlinePlan::class, ['record' => $novel->id])->set('display', 'list')->html(), 'filamentActionModals'));
        $page = Livewire::test(ViewOutlinePlan::class, ['record' => $novel->id])->set('display', 'list')->assertSee('章节大纲已完成')->assertDontSee('请求与费用记录')->assertCanSeeTableRecords($plan->chapters()->get())->mountTableAction('readChapter', $plan->chapters()->first())->assertActionMounted(TestAction::make('readChapter')->table($plan->chapters()->first()));
        // 弹窗以本章目标置顶，推进点按变化流程展示并单列正文完成条件。
        $modalHtml = $page->instance()->getMountedAction()->getModalContent()->render();
        $this->assertMatchesRegularExpression('/本章目标.*'.preg_quote(e($plan->chapters()->first()->objective), '/').'.*必须完成的情节推进点.*变化前.*具体行动.*变化后.*正文完成条件/s', $modalHtml);
        $this->assertStringContainsString('取得第1份可验证航线证据', $modalHtml);
        $this->assertStringContainsString('原章纲', $modalHtml);
        Http::assertSentCount(1);
    }

    /** 百章在一次授权范围内分十批，后续批次复用走向与上一批输入。 */
    public function test_hundred_chapters_are_generated_in_ten_ordered_batches(): void
    {
        $confirmation = NovelSettingConfirmation::factory()->create();
        $novel = $confirmation->novel;
        $novel->update(['target_chapters' => 100, 'max_execution_count' => 11]);
        $plan = app(OutlineGenerationService::class)->start($novel, $confirmation->id, auth()->user());
        $this->fakeBatches();
        $this->drain();
        $this->assertSame('completed', $plan->fresh()->status);
        $this->assertSame(range(1, 100), $plan->chapters()->orderBy('chapter_number')->pluck('chapter_number')->all());
        $stages = $novel->stages()->where('stage', Stage::Outline->value)->orderBy('id')->get();
        $this->assertCount(10, $stages);
        $this->assertCount(10, $stages[1]->input['previous_chapters']);
        $this->assertSame(PlanningJson::hash($plan->fresh()->roadmap), PlanningJson::hash($stages[9]->input['roadmap']));
        $this->assertSame(11, $novel->fresh()->execution_count);
        $this->assertSame(0, $novel->fresh()->chapters_done);
        Http::assertSentCount(10);
    }

    /** 默认记录上限不再让百章大纲中途暂停。 */
    public function test_allowance_pause_and_continuation_preserve_successful_chapters(): void
    {
        $confirmation = NovelSettingConfirmation::factory()->create();
        $novel = $confirmation->novel;
        $novel->update(['target_chapters' => 100]);
        $plan = app(OutlineGenerationService::class)->start($novel, $confirmation->id, auth()->user());
        $this->fakeBatches();
        $this->drain();
        $this->assertSame('completed', $plan->fresh()->status);
        $this->assertSame(101, $plan->fresh()->next_chapter);
        $this->assertSame(range(1, 100), $plan->chapters()->orderBy('chapter_number')->pluck('chapter_number')->all());
        Http::assertSentCount(10);
    }

    /** 无法通过删掉问题、伪造摘要或不勾选确认来批准来源候选。 */
    public function test_confirmation_requires_source_decisions_and_explicit_acknowledgment(): void
    {
        $novel = Novel::factory()->create(['generation_mode' => GenerationMode::SettingReal, 'status' => NovelStatus::Paused, 'current_stage' => Stage::Outline, 'execution_count' => 1]);
        $setting = NovelSettingConfirmationFactory::setting();
        $setting['open_questions'] = [['question' => '师父是否存活？', 'impact' => '核心人物生死', 'blocking' => true]];
        $stage = NovelStage::factory()->create(['novel_id' => $novel->id, 'stage' => Stage::Setting, 'status' => StageStatus::Completed, 'output' => ['simulation' => false, 'data' => ['setting' => $setting]]]);
        $before = $stage->fresh()->getRawOriginal();
        $service = app(ConfirmSettingService::class);
        $draft = $service->draft($novel);
        foreach ([[], ['acknowledged' => true], ['acknowledged' => true, 'source_hash' => 'forged']] as $changes) {
            try {
                $service->confirm($novel, auth()->user(), array_replace($draft, $changes));
                $this->fail('不完整确认应被拒绝');
            } catch (ValidationException) {
                $this->assertSame(0, NovelSettingConfirmation::query()->count());
            }
        }
        $draft['answers'][0]['answer'] = '师父存活，终局与主角重逢。';
        $draft['acknowledged'] = true;
        $confirmation = $service->confirm($novel, auth()->user(), $draft);
        $this->assertSame([], $confirmation->setting['open_questions']);
        $this->assertSame($draft['answers'][0]['answer'], $confirmation->decisions[0]['answer']);
        $this->assertTrue($confirmation->hasValidHash());
        $this->assertSame($confirmation->id, $service->confirm($novel, auth()->user(), $draft)->id);
        $this->assertSame($before, $stage->fresh()->getRawOriginal());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    /** 章序、推进点和文本的不合格样本整批拒绝。
     * @return array<string, array{string}>
     */
    public static function invalidBatches(): array
    {
        $missing = self::batch();
        array_pop($missing['chapters']);
        $duplicate = self::batch();
        $duplicate['chapters'][1]['chapter_number'] = 1;
        $empty = self::batch();
        $empty['chapters'][0]['progression_points'] = [];
        $four = self::batch();
        $four['chapters'][0]['progression_points'] = array_fill(0, 4, $four['chapters'][0]['progression_points'][0]);
        $same = self::batch();
        $same['chapters'][0]['progression_points'][0]['after'] = $same['chapters'][0]['progression_points'][0]['before'].'　';
        $title = self::batch();
        $title['chapters'][0]['title'] = '第1章';
        $blank = self::batch();
        $blank['chapters'][0]['hook'] = '　';
        $mood = self::batch();
        $mood['chapters'][0]['progression_points'][0]['change_type'] = 'mood';

        return ['missing chapter' => [json_encode($missing)], 'duplicate' => [json_encode($duplicate)], 'no points' => [json_encode($empty)], 'four points' => [json_encode($four)], 'same state' => [json_encode($same)], 'placeholder title' => [json_encode($title)], 'blank hook' => [json_encode($blank)], 'mood type' => [json_encode($mood)], 'broken json' => ['{"chapters":'], 'markdown wrapper' => ['```json'.json_encode(self::batch()).'```']];
    }

    /** 费用响应保存成功并不意味着大纲结构成功；失败不能写入任何候选章。 */
    #[DataProvider('invalidBatches')]
    public function test_invalid_batch_preserves_cost_and_accepts_no_chapters(string $text): void
    {
        $confirmation = NovelSettingConfirmation::factory()->create();
        $plan = app(OutlineGenerationService::class)->start($confirmation->novel, $confirmation->id, auth()->user());
        Http::fake(['https://api.openai.com/v1/responses' => Http::response(B02SettingTest::response($text))]);
        $this->drain();
        $this->assertSame('error', $plan->fresh()->status);
        $this->assertSame(1, $plan->fresh()->next_chapter);
        $this->assertSame(0, $plan->chapters()->count());
        $this->assertSame($text, CostLog::query()->sole()->response_text);
        $this->assertSame('succeeded', CostLog::query()->sole()->status);
        $this->assertSame(StageStatus::Failed, $confirmation->novel->stages()->where('stage', 'outline')->sole()->status);
        Http::assertSentCount(1);
    }

    /** 一批成功后第二批未知，确认续跑只重试失败范围，不覆盖成功批次。 */
    public function test_unknown_second_batch_requires_confirmation_before_retry(): void
    {
        $confirmation = NovelSettingConfirmation::factory()->create();
        $novel = $confirmation->novel;
        $novel->update(['target_chapters' => 20]);
        $plan = app(OutlineGenerationService::class)->start($novel, $confirmation->id, auth()->user());
        Http::fakeSequence('https://api.openai.com/v1/responses')->push(B02SettingTest::response(json_encode(self::batch(1, 10, 20))))->push(['error' => ['message' => '测试服务中断']], 503)->push(B02SettingTest::response(json_encode(self::batch(11, 20, 20))));
        $this->drain();
        $this->assertSame('error', $plan->fresh()->status);
        $this->assertSame(11, $plan->fresh()->next_chapter);
        $before = $plan->chapters()->get()->map->getRawOriginal()->all();
        Queue::fake();
        $this->artisan('app:continue-outline', ['plan' => $plan->id])->assertExitCode(1)->expectsOutputToContain('--confirm-unknown');
        $this->artisan('app:continue-outline', ['plan' => $plan->id, '--confirm-unknown' => true])->assertExitCode(0);
        $this->drain();
        $this->assertSame('completed', $plan->fresh()->status);
        $this->assertSame(3, CostLog::query()->count());
        $this->assertSame($before, $plan->chapters()->where('chapter_number', '<=', 10)->get()->map->getRawOriginal()->all());
        $this->assertSame(4, $novel->fresh()->execution_count);
        Http::assertSentCount(3);
    }

    /** 错误关联、外部篡改和重复启动在请求前失败。 */
    public function test_cross_novel_tamper_and_duplicate_start_are_rejected(): void
    {
        $confirmation = NovelSettingConfirmation::factory()->create();
        $other = Novel::factory()->create();
        try {
            app(OutlineGenerationService::class)->start($other, $confirmation->id, auth()->user());
            $this->fail('跨书应拒绝');
        } catch (ModelNotFoundException) {
            $this->assertTrue(true);
        }
        $plan = app(OutlineGenerationService::class)->start($confirmation->novel, $confirmation->id, auth()->user());
        try {
            app(OutlineGenerationService::class)->start($confirmation->novel, $confirmation->id, auth()->user());
            $this->fail('重复应拒绝');
        } catch (ValidationException) {
            $this->assertSame(1, NovelOutlinePlan::query()->count());
        }
        $confirmation->setting = [];
        $this->expectException(LogicException::class);
        $confirmation->save();
    }

    /** 投递回执未知时，已经运行的计划不能被标记成未启动失败。 */
    public function test_dispatch_failure_does_not_overwrite_running_plan(): void
    {
        $confirmation = NovelSettingConfirmation::factory()->create();
        Bus::shouldReceive('dispatch')->once()->andReturnUsing(function (RunOutlineBatchJob $job): void {
            $this->assertSame(0, DB::transactionLevel());
            NovelOutlinePlan::findOrFail($job->planId)->update(['status' => 'running']);
            throw new RuntimeException('测试回执丢失');
        });
        $plan = app(OutlineGenerationService::class)->start($confirmation->novel, $confirmation->id, auth()->user());
        $this->assertSame('running', $plan->status);
        Http::assertNothingSent();
    }

    /** 带故事根基的设定：确认表单显示并保存开篇交代清单、主角处境和目标阶梯，表单提交的章号存为整数；小说页显示清单。 */
    public function test_confirmation_form_keeps_opening_brief(): void
    {
        $setting = [...NovelSettingConfirmationFactory::setting(), 'opening_brief' => ['premise_hook' => '林澈重生回到灯塔失火前一年', 'items' => [
            ['topic' => '前世的结局', 'content' => '被当成纵火者', 'technique' => '回忆', 'chapter' => 1],
            ['topic' => '重生的时间点', 'content' => '冬至', 'technique' => '内心独白', 'chapter' => 1],
            ['topic' => '这一世的打算', 'content' => '找出纵火者', 'technique' => '对话', 'chapter' => 2],
        ]], 'protagonist_situation' => '灯塔见习守塔人，住塔下小屋', 'goal_ladder' => [['goal' => '保住灯塔', 'done_when' => '失火当夜无人伤亡', 'tradeoff' => '得罪工头'], ['goal' => '找出纵火者', 'done_when' => '当众揭穿', 'tradeoff' => '离开港口']]];
        $confirmation = NovelSettingConfirmation::factory()->create(['confirmed_by' => auth()->id(), 'setting' => $setting]);
        $novel = $confirmation->novel;
        Livewire::test(ConfirmSettingVersion::class, ['record' => $novel->id])->fillForm(['setting.opening_brief.premise_hook' => '林澈重生回到失火前一年的冬至', 'setting.protagonist_situation' => '灯塔见习守塔人，夜里值班', 'acknowledged' => true])->call('save')->assertHasNoFormErrors()->assertNotified('设定版本已确认');
        // 清单字段只有可见时才会提交，改动被保存说明这一节对带清单的设定可见。
        $latest = $novel->settingConfirmations()->latest('id')->firstOrFail();
        $this->assertSame('林澈重生回到失火前一年的冬至', $latest->setting['opening_brief']['premise_hook']);
        $this->assertSame([1, 1, 2], array_column($latest->setting['opening_brief']['items'], 'chapter'));
        $this->assertSame('灯塔见习守塔人，夜里值班', $latest->setting['protagonist_situation']);
        $this->assertSame(['保住灯塔', '找出纵火者'], array_column($latest->setting['goal_ladder'], 'goal'));
        Livewire::test(ViewNovel::class, ['record' => $novel->id])->assertSee('开篇交代 · 前三章交代项')->assertSee('这一世的打算')->assertSee('主线目标阶梯')->assertSee('失火当夜无人伤亡');
    }

    /** 后台确认和付费启动分开提交，未同意请求时绝不投递。 */
    public function test_filament_confirmation_then_explicit_paid_start(): void
    {
        $confirmation = NovelSettingConfirmation::factory()->create(['confirmed_by' => auth()->id()]);
        $novel = $confirmation->novel;
        $draft = app(ConfirmSettingService::class)->draft($novel);
        $draft['setting']['world']['background'] = '作者修订后的灯塔背景';
        $draft['acknowledged'] = true;
        Livewire::test(ConfirmSettingVersion::class, ['record' => $novel->id])->fillForm(['setting.world.background' => '作者修订后的灯塔背景', 'acknowledged' => true])->call('save')->assertHasNoFormErrors()->assertNotified('设定版本已确认');
        Queue::assertNothingPushed();
        Http::assertNothingSent();
        $latest = $novel->settingConfirmations()->latest('id')->firstOrFail();
        $this->assertSame('作者修订后的灯塔背景', $latest->setting['world']['background']);
        Livewire::test(ViewNovel::class, ['record' => $novel->id])->assertSee('作者修订后的灯塔背景')->callAction('generateOutline', ['confirmation_id' => $latest->id, 'accept_request' => false])->assertHasActionErrors(['accept_request' => 'accepted']);
        Queue::assertNothingPushed();
        Livewire::test(ViewNovel::class, ['record' => $novel->id])->callAction('generateOutline', ['confirmation_id' => $latest->id, 'accept_request' => true])->assertHasNoActionErrors();
        Queue::assertPushed(RunOutlineBatchJob::class, 1);
        $this->assertSame(1, NovelOutlinePlan::query()->count());
        // 大纲建立后蓝图页的确认入口隐藏，绕过界面直接保存也会被拒绝。
        NovelOutlinePlan::query()->update(['status' => 'completed']);
        Livewire::test(BlueprintVersions::class, ['record' => $novel->id])->assertActionHidden('confirm')->assertActionHidden('requirements');
        try {
            app(ConfirmSettingService::class)->confirm($novel, auth()->user(), [...$draft, 'source_hash' => app(ConfirmSettingService::class)->draft($novel)['source_hash']]);
            $this->fail('大纲建立后不应再保存确认版本');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('大纲已按原确认版本生成', $exception->getMessage());
        }
        $this->assertSame(2, $novel->settingConfirmations()->count());
    }

    /** 未确认来源不能通过伪造版本编号启动模型。 */
    public function test_unconfirmed_novel_is_rejected_before_any_dispatch(): void
    {
        $novel = Novel::factory()->create(['generation_mode' => GenerationMode::SettingReal, 'status' => NovelStatus::Paused, 'current_stage' => Stage::Outline]);
        try {
            app(OutlineGenerationService::class)->start($novel, 999999, auth()->user());
            $this->fail('未确认来源应拒绝');
        } catch (ModelNotFoundException) {
            $this->assertSame(0, NovelOutlinePlan::query()->count());
        }
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    /** 同一请求尚未返回时另一消费者必须看到 running 并退出。 */
    public function test_overlapping_delivery_cannot_create_second_attempt(): void
    {
        $confirmation = NovelSettingConfirmation::factory()->create();
        $plan = app(OutlineGenerationService::class)->start($confirmation->novel, $confirmation->id, auth()->user());
        Http::fake(['https://api.openai.com/v1/responses' => function () use ($plan) {
            app(OutlineGenerationService::class)->runBatch($plan->id, $plan->invocation_id, app(OutlineExecutor::class));
            $this->assertSame(1, CostLog::query()->count());

            return Http::response(B02SettingTest::response(json_encode(self::batch())));
        }]);
        $this->drain();
        $this->assertSame(1, $confirmation->novel->stages()->where('stage', 'outline')->count());
        Http::assertSentCount(1);
    }

    /** 接纳过程写到第五章发生数据库故障时，已写的本批章节必须全部回滚。 */
    public function test_settlement_failure_rolls_back_entire_batch_but_keeps_cost_evidence(): void
    {
        $confirmation = NovelSettingConfirmation::factory()->create();
        $plan = app(OutlineGenerationService::class)->start($confirmation->novel, $confirmation->id, auth()->user());
        $this->fakeBatches();
        $inserts = 0;
        DB::listen(function (QueryExecuted $query) use (&$inserts): void {
            if (str_starts_with($query->sql, 'insert into "novel_outline_chapters"') && ++$inserts === 5) {
                throw new RuntimeException('测试整批接纳中断');
            }
        });
        $job = Queue::pushed(RunOutlineBatchJob::class)->sole();
        try {
            $job->handle(app(OutlineGenerationService::class), app(OutlineExecutor::class));
            $this->fail('应触发本地落库故障');
        } catch (RuntimeException) {
            $job->failed(new RuntimeException('任务结算中断'));
        }
        $this->assertSame(0, $plan->chapters()->count());
        $this->assertSame(1, $plan->fresh()->next_chapter);
        $this->assertSame('error', $plan->fresh()->status);
        $this->assertSame('succeeded', CostLog::query()->sole()->status);
        $this->assertNotNull(CostLog::query()->sole()->response_text);
        $this->assertSame('unknown', $confirmation->novel->stages()->where('stage', 'outline')->sole()->output['data']['outcome']);
        Http::assertSentCount(1);
    }

    /** 初始投递故障不丢失计划，显式继续可换新令牌，旧消息不会领取新批次。 */
    public function test_unclaimed_dispatch_failure_is_resumable_and_stale_job_is_ignored(): void
    {
        $confirmation = NovelSettingConfirmation::factory()->create();
        $stale = null;
        Bus::shouldReceive('dispatch')->once()->andReturnUsing(function (RunOutlineBatchJob $job) use (&$stale): void {
            $stale = $job;
            throw new RuntimeException('测试 Redis 回执失败');
        });
        $plan = app(OutlineGenerationService::class)->start($confirmation->novel, $confirmation->id, auth()->user());
        $this->assertSame('error', $plan->status);
        $this->assertSame('dispatch_unconfirmed', $plan->stop_reason);
        Bus::shouldReceive('dispatch')->once()->andReturn(null);
        $resumed = app(OutlineGenerationService::class)->continue($plan->id);
        $this->assertNotSame($stale->invocationId, $resumed->invocation_id);
        $stale->handle(app(OutlineGenerationService::class), app(OutlineExecutor::class));
        $stale->failed(new RuntimeException('迟到回调'));
        $this->assertSame('pending', $plan->fresh()->status);
        $this->assertSame(0, CostLog::query()->count());
        Http::assertNothingSent();
    }

    /** 外部写入改变确认快照或来源输出，不能静默作为后续批次的新输入。 */
    public function test_tampered_confirmation_is_rejected_before_request(): void
    {
        $confirmation = NovelSettingConfirmation::factory()->create();
        DB::table('novel_setting_confirmations')->where('id', $confirmation->id)->update(['content_hash' => str_repeat('0', 64)]);
        try {
            app(OutlineGenerationService::class)->start($confirmation->novel, $confirmation->id, auth()->user());
            $this->fail('篡改摘要应拒绝');
        } catch (ValidationException) {
            $this->assertSame(0, NovelOutlinePlan::query()->count());
        }
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    /** 实际后台重复列表可提交问题答案，不能通过省略问题身份绕过阻塞校验。 */
    public function test_filament_blocking_question_answer_is_saved_with_source_identity(): void
    {
        $novel = Novel::factory()->create(['generation_mode' => GenerationMode::SettingReal, 'status' => NovelStatus::Paused, 'current_stage' => Stage::Outline]);
        $setting = NovelSettingConfirmationFactory::setting();
        $setting['open_questions'] = [['question' => '师父是否存活？', 'impact' => '影响结局', 'blocking' => true]];
        NovelStage::factory()->create(['novel_id' => $novel->id, 'stage' => Stage::Setting, 'status' => StageStatus::Completed, 'output' => ['simulation' => false, 'data' => ['setting' => $setting]]]);
        Livewire::test(ConfirmSettingVersion::class, ['record' => $novel->id])->fillForm(['answers' => [['answer' => '师父存活并在结局重逢。']], 'acknowledged' => true])->call('save')->assertHasNoFormErrors()->assertNotified('设定版本已确认');
        $confirmation = $novel->settingConfirmations()->sole();
        $this->assertSame('师父是否存活？', $confirmation->decisions[0]['question']);
        $this->assertSame('师父存活并在结局重逢。', $confirmation->decisions[0]['answer']);
        $this->assertSame([], $confirmation->setting['open_questions']);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    /** 已保存作者决定时迁移回滚必须拒绝，不能删除确认历史。 */
    public function test_migration_rollback_rejects_saved_confirmation_history(): void
    {
        NovelSettingConfirmation::factory()->create();
        $migration = require database_path('migrations/2026_11_03_190822_create_b03_planning_tables.php');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('拒绝删除 B03 历史');
        $migration->down();
    }

    /** B08批次在途暂停保留十章，继续时只生成剩余章并解除暂停标志。 */
    public function test_b08_inflight_pause_preserves_batch_and_continues(): void
    {
        $confirmation = NovelSettingConfirmation::factory()->create(['confirmed_by' => auth()->id()]);
        $novel = $confirmation->novel;
        $novel->update(['target_chapters' => 11, 'max_execution_count' => 10]);
        $service = app(OutlineGenerationService::class);
        $plan = $service->start($novel, $confirmation->id, auth()->user());
        Http::fake(['*' => function (Request $request) use ($novel) {
            app(RunControlService::class)->pause($novel->id, auth()->user(), 'B08在途大纲暂停');

            return Http::response(B02SettingTest::response(json_encode(self::batch(1, 10, 11))));
        }]);
        $service->runBatch($plan->id, $plan->invocation_id, app(OutlineExecutor::class));
        $this->assertSame('user_paused', $plan->fresh()->stop_reason);
        $this->assertCount(10, $plan->chapters()->get());
        $before = $plan->chapters()->get()->map->getRawOriginal()->all();
        $service->continue($plan->id, authorId: auth()->id());
        $this->assertFalse($novel->fresh()->pause_requested);
        $this->assertSame($before, $plan->chapters()->get()->map->getRawOriginal()->all());
        $this->assertSame(11, $plan->fresh()->next_chapter);
        Http::assertSentCount(1);
    }

    /** 新计划冻结爽点节奏：请求结构与指令带节奏字段，章节保存兑现点；节奏问题只记提醒并交给下一批，不让大纲停下。 */
    public function test_payoff_rhythm_is_frozen_checked_and_fed_forward(): void
    {
        $confirmation = NovelSettingConfirmation::factory()->create();
        $novel = $confirmation->novel;
        $novel->update(['target_chapters' => 20]);
        $plan = app(OutlineGenerationService::class)->start($novel, $confirmation->id, auth()->user());
        $this->assertSame(OutlineRhythm::DEFAULT_TYPES, $plan->config['payoff_rhythm']['payoff_types']);
        // 第一批全是小兑现、钩子都是悬念：连续五章无中兑现、钩子重复都应记为提醒。
        $flat = self::batch(1, 10, 20);
        foreach ($flat['chapters'] as &$chapter) {
            $chapter['rhythm']['payoff']['size'] = 'small';
            $chapter['rhythm']['hook_type'] = 'suspense';
        }
        unset($chapter);
        Http::fakeSequence('https://api.openai.com/v1/responses')->push(B02SettingTest::response(json_encode($flat)))->push(B02SettingTest::response(json_encode(self::batch(11, 20, 20))));
        $this->drain();
        $this->assertSame('completed', $plan->fresh()->status);
        $this->assertSame('揭秘', $plan->chapters()->where('chapter_number', 1)->sole()->rhythm['payoff']['type']);
        $first = $novel->stages()->where('stage', 'outline')->oldest('id')->firstOrFail();
        $issues = $first->output['data']['rhythm_issues'];
        $this->assertContains('第1至5章连续5章没有中兑现或大兑现', $issues);
        $this->assertContains('第1至3章的章末钩子都是悬念', $issues);
        $second = $novel->stages()->where('stage', 'outline')->latest('id')->firstOrFail();
        $this->assertSame($issues, $second->input['rhythm_feedback']['issues']);
        $this->assertArrayHasKey('rhythm', $second->input['previous_chapters'][0]);
        Livewire::test(StoryStructurePlan::class, ['record' => $novel->id])->assertSee('节奏提醒')->assertSee('第1至5章连续5章没有中兑现或大兑现');
        Livewire::test(ViewMasterOutline::class, ['record' => $novel->id])->assertDontSee('节奏提醒');
        Livewire::test(ViewOutlinePlan::class, ['record' => $novel->id])->assertSee('小·揭秘')->assertDontSee('节奏提醒');
        Http::assertSent(fn (Request $request): bool => isset($request['text']['format']['schema']['properties']['chapters']['items']['properties']['rhythm'])
            && str_contains(json_encode($request->data(), JSON_UNESCAPED_UNICODE), '爽点节奏'));
        // 只有第一批章纲带第一章的兑现与钩子要求。
        $this->assertSame(1, collect(Http::recorded())->filter(fn (array $pair): bool => str_contains(json_encode($pair[0]->data(), JSON_UNESCAPED_UNICODE), '第一章的要求：rhythm.payoff至少是medium'))->count());
    }

    /** 新计划首批列出长程伏笔：合格条目在接纳时登记进伏笔账本，不合格的丢弃，不影响大纲接纳；未埋设的可以撤回。 */
    public function test_outline_foreshadows_are_registered(): void
    {
        $confirmation = NovelSettingConfirmation::factory()->create(['confirmed_by' => auth()->id()]);
        $novel = $confirmation->novel;
        $novel->update(['target_chapters' => 20]);
        $plan = app(OutlineGenerationService::class)->start($novel, $confirmation->id, auth()->user());
        $this->assertSame(OutlineForeshadows::VERSION, $plan->config['outline_foreshadows']);
        $first = self::batch(1, 10, 20);
        $foreshadow = fn (string $title, int $plant, int $from, int $to): array => ['title' => $title, 'surface_clue' => $title.'的表面线索', 'hidden_meaning' => '师父留下的暗号', 'payoff_effect' => '林澈据此改道', 'plant_chapter' => $plant, 'payoff_from' => $from, 'payoff_to' => $to];
        $first['roadmap']['foreshadows'] = [$foreshadow('褪色的签名', 2, 8, 12), $foreshadow('灯塔的第三格', 3, 15, 20), $foreshadow('回收早于埋设', 9, 5, 6)];
        Http::fakeSequence('https://api.openai.com/v1/responses')->push(B02SettingTest::response(json_encode($first)))->push(B02SettingTest::response(json_encode(self::batch(11, 20, 20))));
        $this->drain();
        $this->assertSame('completed', $plan->fresh()->status);
        $stage = $novel->stages()->where('stage', 'outline')->oldest('id')->firstOrFail();
        $this->assertSame(1, $stage->output['data']['foreshadow_dropped']);
        $this->assertSame(['registered' => 2, 'failed' => []], $stage->output['data']['foreshadow_registration']);
        $ledger = Foreshadow::where('novel_id', $novel->id)->orderBy('id')->get();
        $this->assertSame([['褪色的签名', 2, 8, 12], ['灯塔的第三格', 3, 15, 20]], $ledger->map(fn (Foreshadow $item): array => [$item->title, $item->plant_chapter, $item->payoff_from, $item->payoff_to])->all());
        $this->assertTrue($ledger[0]->hasWindow());
        $this->assertStringStartsWith(OutlineForeshadows::MARK, $ledger[0]->description);
        // 后续批次的请求不再要求伏笔字段。
        Http::assertSent(fn (Request $request): bool => isset($request['text']['format']['schema']['properties']['roadmap']['properties']['foreshadows']) && str_contains(json_encode($request->data(), JSON_UNESCAPED_UNICODE), '长程伏笔'));
        $this->assertSame('planned', app(ForeshadowLedger::class)->context($novel, 2)['items'][0]['status']);
        Livewire::test(ViewForeshadows::class, ['record' => $novel->id])->assertSee('大纲自动登记')->callTableAction('withdraw', $ledger[1]);
        $this->assertSame('withdrawn', $ledger[1]->fresh()->status);
        $this->assertSame(['褪色的签名'], array_column(app(ForeshadowLedger::class)->context($novel, 5)['items'], 'title'));
        $this->assertSame(['褪色的签名'], array_column(app(ForeshadowLedger::class)->readiness($novel), 'title'));
    }

    /** 新计划冻结多线编排：首批定义线索，每章存线索、视角与短切镜头；多线提醒只记录并交给下一批，页面显示。 */
    public function test_outline_threads_are_frozen_checked_and_fed_forward(): void
    {
        $confirmation = NovelSettingConfirmation::factory()->create();
        $novel = $confirmation->novel;
        $novel->update(['target_chapters' => 20]);
        $plan = app(OutlineGenerationService::class)->start($novel, $confirmation->id, auth()->user());
        $this->assertSame(OutlineThreads::VERSION, $plan->config['outline_threads']);
        $first = self::batch(1, 10, 20);
        $first['roadmap']['threads'] = [['key' => 'A', 'name' => '追查旧航线', 'type' => 'main', 'owner' => '林澈', 'goal' => '找到师父'],
            ['key' => 'B', 'name' => '篡改者的布局', 'type' => 'antagonist', 'owner' => '工头', 'goal' => '被揭穿']];
        foreach ($first['chapters'] as $index => &$chapter) {
            // 第1章推反派线并带短切镜头，之后全推主线：主线独占过久、反派线断档都应记提醒。
            $chapter['threads'] = $index === 0 ? ['focus' => ['B', 'A'], 'pov' => '工头', 'cutaways' => [['thread' => 'B', 'content' => '工头连夜改了出港记录']]] : ['focus' => ['A'], 'pov' => '林澈', 'cutaways' => []];
        }
        unset($chapter);
        Http::fakeSequence('https://api.openai.com/v1/responses')->push(B02SettingTest::response(json_encode($first)))->push(B02SettingTest::response(json_encode(self::batch(11, 20, 20))));
        $this->drain();
        $this->assertSame('completed', $plan->fresh()->status);
        $this->assertSame(['A', 'B'], array_column($plan->fresh()->roadmap['threads'], 'key'));
        $this->assertSame(['focus' => ['B', 'A'], 'pov' => '工头', 'cutaways' => [['thread' => 'B', 'content' => '工头连夜改了出港记录']]], $plan->chapters()->where('chapter_number', 1)->sole()->threads);
        // 第二批没给线索字段：按主线、主角视角补齐，不让批次失败。
        $this->assertSame(['A'], $plan->chapters()->where('chapter_number', 11)->sole()->threads['focus']);
        $stages = $novel->stages()->where('stage', 'outline')->orderBy('id')->get();
        $issues = $stages[0]->output['data']['thread_issues'];
        $this->assertContains('第2至6章连续5章只推主线，没有别的线插进来', $issues);
        $this->assertContains('「篡改者的布局」已经9章没有出现（到第10章）', $issues);
        $this->assertSame($issues, $stages[1]->input['thread_feedback']['issues']);
        $this->assertArrayHasKey('threads', $stages[1]->input['previous_chapters'][0]);
        Http::assertSent(fn (Request $request): bool => isset($request['text']['format']['schema']['properties']['roadmap']['properties']['threads']) && str_contains(json_encode($request->data(), JSON_UNESCAPED_UNICODE), '多线编排'));
        Livewire::test(ViewForeshadows::class, ['record' => $novel->id])->assertSee('线索健康度')->assertSee('篡改者的布局');
        Livewire::test(ViewMasterOutline::class, ['record' => $novel->id])->assertDontSee('多线提醒')->assertDontSee('线索健康度');
        Livewire::test(ViewOutlinePlan::class, ['record' => $novel->id])->assertSee('短切')->set('display', 'list')->assertSee('B + A · 工头')->assertSee('短切：B 工头连夜改了出港记录');
    }

    /** 新书先生成全书大纲：总纲与分卷单独一次请求，分卷存为冻结卷弧；手动模式审阅后继续，章节大纲按卷滚动到第二卷末，
     * 计划停在“已生成到下一卷”可写正文；写到最后一卷时生成下一卷，最后全部完成。 */
    public function test_master_outline_and_rolling_volumes(): void
    {
        $confirmation = NovelSettingConfirmation::factory()->create(['confirmed_by' => auth()->id()]);
        $novel = $confirmation->novel;
        // 按步骤选模型：全书大纲单独用一个模型，章节大纲用本书模型。
        $novel->update(['target_chapters' => 70, 'max_execution_count' => 50, 'generation_config' => [...$novel->generation_config, 'master_outline' => MasterOutline::VERSION, 'stage_models' => ['master_outline' => 'gpt-4.1']]]);
        $plan = app(OutlineGenerationService::class)->start($novel, $confirmation->id, auth()->user());
        $this->assertTrue(MasterOutline::frozen($plan->config));
        $this->assertSame('gpt-4.1', $plan->config['master_model']);
        $bookModel = $plan->config['model'];
        $this->assertNotSame('gpt-4.1', $bookModel);
        $this->assertTrue($plan->config['pause_after_master']);
        $this->assertSame(300, $plan->config['timeout_seconds']);
        Queue::assertPushed(RunOutlineBatchJob::class, fn (RunOutlineBatchJob $job): bool => $job->connection === 'redis_content_acceptance');
        $arc = fn (string $title, int $start, int $end): array => ['title' => $title, 'start' => $start, 'end' => $end, 'goal' => $title.'目标', 'turning_point' => $title.'转折', 'climax' => $title.'高潮', 'ending_state' => $title.'结束'];
        $volume = fn (string $title, int $start, int $end, array $arcs): array => ['title' => $title, 'start' => $start, 'end' => $end, 'goal' => $title.'目标', 'opponent' => '篡改者', 'climax' => $title.'高潮', 'ending_state' => $title.'卷末', 'threads_in_play' => ['A'], 'arcs' => $arcs];
        $master = ['whole_story_summary' => '林澈沿证据链找师父。', 'ending_direction' => '师徒重逢。', 'protagonist_arc' => '从怕事到担当。',
            'major_turning_points' => [['chapter_number' => 20, 'change' => '找到原档'], ['chapter_number' => 45, 'change' => '揭穿工头'], ['chapter_number' => 70, 'change' => '重逢']],
            'threads' => [['key' => 'A', 'name' => '追查', 'type' => 'main', 'owner' => '林澈', 'goal' => '找到师父']],
            'foreshadows' => [['title' => '褪色签名', 'surface_clue' => '签名褪色', 'hidden_meaning' => '师父的暗号', 'payoff_effect' => '改道', 'plant_chapter' => 2, 'payoff_from' => 30, 'payoff_to' => 40]],
            // 第二卷写成从第22章开始、末卷没到最后一章：按顺序衔接，末卷补到第70章。
            'volumes' => [$volume('灯塔卷', 1, 20, [$arc('来信', 1, 10), $arc('原档', 11, 20)]), $volume('港口卷', 22, 45, [$arc('工头', 22, 45)]), $volume('重逢卷', 46, 60, [])]];
        $batch = function (int $start, int $end): string {
            $data = self::batch($start, $end, 70);
            unset($data['roadmap']);

            return json_encode($data);
        };
        Http::fakeSequence('https://api.openai.com/v1/responses')->push(B02SettingTest::response(json_encode($master)))
            ->push(B02SettingTest::response($batch(1, 10)))->push(B02SettingTest::response($batch(11, 20)))->push(B02SettingTest::response($batch(21, 30)))
            ->push(B02SettingTest::response($batch(31, 40)))->push(B02SettingTest::response($batch(41, 45)))
            ->push(B02SettingTest::response($batch(46, 55)))->push(B02SettingTest::response($batch(56, 65)))->push(B02SettingTest::response($batch(66, 70)));
        $this->drain();
        $plan->refresh();
        $this->assertSame(['paused', 'master_ready'], [$plan->status, $plan->stop_reason]);
        $this->assertSame('从怕事到担当。', $plan->roadmap['protagonist_arc']);
        $this->assertSame(45, $plan->outline_through);
        $structure = StoryStructureVersion::where('novel_id', $novel->id)->sole();
        $this->assertSame('frozen', $structure->status);
        $this->assertSame([[1, 20], [21, 45], [46, 70]], array_map(fn (array $item): array => [$item['start'], $item['end']], $structure->structure));
        $this->assertSame('主要对手与矛盾：篡改者', $structure->structure[0]['turning_point']);
        $this->assertSame([[46, 70]], array_map(fn (array $item): array => [$item['start'], $item['end']], $structure->structure[2]['arcs']));
        $this->assertSame(1, Foreshadow::where('novel_id', $novel->id)->count());
        $this->assertSame('gpt-4.1', CostLog::where('prompt_version', MasterOutline::VERSION)->sole()->requested_model);
        Http::assertSent(fn (Request $request): bool => isset($request['text']['format']['schema']['properties']['volumes']));

        // 作者审阅后继续：按卷生成到第二卷末（第45章），批次不跨卷。
        app(OutlineGenerationService::class)->continue($plan->id);
        $this->drain();
        $plan->refresh();
        // 手动继续使用300秒等待，DeepSeek、GPT、Grok 共用，不得改回60秒。
        $this->assertSame(300, collect($plan->control_history)->last()['timeout_seconds']);
        $this->assertSame(300, $novel->stages()->where('stage', 'outline')->where('input->range->start', 1)->sole()->input['generation_config']['timeout_seconds']);
        $this->assertSame(['volume_ready', 'awaiting_next_volume'], [$plan->status, $plan->stop_reason]);
        $this->assertSame(46, $plan->next_chapter);
        $ranges = $novel->stages()->where('stage', 'outline')->where('status', 'completed')->orderBy('id')->get()->map(fn ($stage): array => [$stage->input['range']['start'], $stage->input['range']['end']])->all();
        $this->assertSame([[0, 0], [1, 10], [11, 20], [21, 30], [31, 40], [41, 45]], $ranges);
        $batch21 = $novel->stages()->where('stage', 'outline')->where('input->range->start', 21)->sole();
        $this->assertSame('港口卷', $batch21->input['volume_plan']['current_volume']['title']);
        $this->assertSame('重逢卷', $batch21->input['volume_plan']['next_volume']['title']);
        // 写到弧末时查本弧有没有大兑现（跨批的弧取本卷前批章纲一起判断），卷末三章有中兑现（第18、45章）就不提醒卷末。
        $volumeIssues = fn (int $start): array => $novel->stages()->where('stage', 'outline')->where('input->range->start', $start)->sole()->output['data']['volume_issues'];
        $this->assertSame(['第1卷「灯塔卷」的弧「来信」（第1至10章）没有安排大兑现，弧高潮「来信高潮」落空'], $volumeIssues(1));
        $this->assertSame([], $volumeIssues(31));
        $this->assertSame(['第2卷「港口卷」的弧「工头」（第21至45章）没有安排大兑现，弧高潮「工头高潮」落空'], $volumeIssues(41));
        Livewire::test(StoryStructurePlan::class, ['record' => $novel->id])->assertSee('分卷提醒')->assertSee('弧「工头」');
        Livewire::test(ViewMasterOutline::class, ['record' => $novel->id])->assertDontSee('分卷提醒');
        Http::assertSent(fn (Request $request): bool => ($request['text']['format']['schema']['properties']['chapters']['items']['properties']['chapter_number']['minimum'] ?? null) === 1
            && ! isset($request['text']['format']['schema']['properties']['roadmap']) && str_contains(json_encode($request->data(), JSON_UNESCAPED_UNICODE), '分卷要求'));
        $this->assertSame(Stage::Content->value, $novel->fresh()->current_stage->value === Stage::FineOutline->value ? Stage::Content->value : $novel->fresh()->current_stage->value);
        $this->assertSame([$plan->id], $novel->outlinePlans()->usable()->pluck('id')->all());
        $service = app(OutlineGenerationService::class);
        $this->assertFalse($service->needsNextVolume($plan, 20));
        $this->assertTrue($service->needsNextVolume($plan, 21));

        $this->assertSame([$bookModel], CostLog::where('prompt_version', 'b03-outline-prompt-v1')->distinct()->pluck('requested_model')->all());

        // 写到第二卷时生成第三卷，生成完即全部完成；其间作者改了章节大纲模型，从这一卷起改用新模型并记进操作记录。
        $novel->update(['generation_config' => [...$novel->fresh()->generation_config, 'stage_models' => ['master_outline' => 'gpt-4.1', 'outline' => 'gpt-4.1-nano']]]);
        Livewire::test(ViewNovel::class, ['record' => $novel->id])->assertActionVisible('extendVolume')->callAction('extendVolume')->assertNotified('正在调用模型：生成第46至55章章纲');
        $this->assertSame(['from' => $bookModel, 'to' => 'gpt-4.1-nano'], collect($plan->refresh()->control_history)->last()['model_change']);
        $this->assertSame(70, $plan->refresh()->outline_through);
        $this->drain();
        $this->assertSame('completed', $plan->refresh()->status);
        $this->assertSame(70, $plan->chapters()->count());
        $this->assertSame(['gpt-4.1-nano'], CostLog::where('prompt_version', 'b03-outline-prompt-v1')->where('id', '>', CostLog::where('requested_model', $bookModel)->max('id'))->distinct()->pluck('requested_model')->all());
        Livewire::test(ViewMasterOutline::class, ['record' => $novel->id])->assertSee('主角成长线')->assertSee('从怕事到担当。')->assertSee('全书大纲模型 gpt-4.1 · 章节大纲模型 gpt-4.1-nano')->assertDontSee('港口卷（第21–45章）');
        Livewire::test(StoryStructurePlan::class, ['record' => $novel->id])->assertSee('港口卷')->assertSee('第21–45章');
        // 章节大纲树按冻结分卷分组，卷头给出章纲进度。
        Livewire::test(ViewOutlinePlan::class, ['record' => $novel->id])->assertSee('港口卷')->assertSee('第21–45章')->assertSee('章纲 25/25');
        $this->expectException(ValidationException::class);
        $service->extendVolume($plan->id);
    }

    /** 确认设定带社会秩序时，章节大纲请求附上职权与常理要求；没有时不附。 */
    public function test_social_order_reaches_outline_instructions(): void
    {
        $confirmation = NovelSettingConfirmation::factory()->create(['setting' => [...NovelSettingConfirmationFactory::setting(), 'social_order' => SocialOrder::parse(SocialOrderTest::order())]]);
        $novel = $confirmation->novel;
        $novel->update(['target_chapters' => 10]);
        app(OutlineGenerationService::class)->start($novel, $confirmation->id, auth()->user());
        Http::fakeSequence('https://api.openai.com/v1/responses')->push(B02SettingTest::response(json_encode(self::batch(1, 10, 10))));
        $this->drain();
        Http::assertSent(fn (Request $request): bool => str_contains(json_encode($request->data(), JSON_UNESCAPED_UNICODE), '社会秩序：情节要符合confirmed_setting.social_order'));
    }

    /** 按单元滚动：卷内分单元，第一轮章纲只生成到第2个单元末，批次不跨单元；写进已生成的最后一个单元才需要下一段，每次只生成一个单元。
     * 单元章数不在建议区间时提醒；某卷没给单元时按约二十章自动均分。 */
    public function test_unit_rolling_generates_outlines_by_unit(): void
    {
        $confirmation = NovelSettingConfirmation::factory()->create(['confirmed_by' => auth()->id()]);
        $novel = $confirmation->novel;
        $novel->update(['target_chapters' => 70, 'max_execution_count' => 50, 'generation_config' => [...$novel->generation_config,
            'master_outline' => MasterOutline::VERSION, 'unit_rolling' => MasterOutline::UNIT_VERSION]]);
        $plan = app(OutlineGenerationService::class)->start($novel, $confirmation->id, auth()->user());
        $this->assertTrue(MasterOutline::units($plan->config));
        $unit = fn (string $title, int $start, int $end): array => ['title' => $title, 'start' => $start, 'end' => $end, 'goal' => $title.'目标', 'turning_point' => $title.'转折', 'climax' => $title.'高潮', 'ending_state' => $title.'结束'];
        $volume = fn (string $title, int $start, int $end, array $units): array => ['title' => $title, 'start' => $start, 'end' => $end, 'goal' => $title.'目标', 'opponent' => '篡改者', 'climax' => $title.'高潮', 'ending_state' => $title.'卷末', 'threads_in_play' => ['A'], 'arcs' => $units];
        $master = [...self::masterOutline(70), 'volumes' => [
            $volume('灯塔卷', 1, 36, [$unit('来信', 1, 12), $unit('原档', 13, 24), $unit('港口', 25, 36)]),
            $volume('重逢卷', 37, 70, [])]];
        $batch = function (int $start, int $end): string {
            $data = self::batch($start, $end, 70);
            unset($data['roadmap']);

            return json_encode($data);
        };
        Http::fakeSequence('https://api.openai.com/v1/responses')->push(B02SettingTest::response(json_encode($master)))
            ->push(B02SettingTest::response($batch(1, 10)))->push(B02SettingTest::response($batch(11, 12)))
            ->push(B02SettingTest::response($batch(13, 22)))->push(B02SettingTest::response($batch(23, 24)))
            ->push(B02SettingTest::response($batch(25, 34)))->push(B02SettingTest::response($batch(35, 36)));
        $this->drain();
        $plan->refresh();
        $this->assertSame(24, $plan->outline_through);
        Http::assertSent(fn (Request $request): bool => str_contains(json_encode($request->data(), JSON_UNESCAPED_UNICODE), 'arcs是卷内的剧情单元'));
        // 没给单元的卷（34章）均分成两个单元。
        $structure = StoryStructureVersion::where('novel_id', $novel->id)->sole()->structure;
        $this->assertSame([[37, 53], [54, 70]], array_map(fn (array $item): array => [$item['start'], $item['end']], $structure[1]['arcs']));
        // 单元章数不在10–30章时提醒（36章的灯塔卷三个单元都在区间内；重逢卷均分后17章也在区间内），这里没有提醒。
        $this->assertSame([], $novel->stages()->where('stage', 'outline')->oldest('id')->firstOrFail()->output['data']['volume_issues']);

        app(OutlineGenerationService::class)->continue($plan->id);
        $this->drain();
        $plan->refresh();
        $this->assertSame(['volume_ready', 25], [$plan->status, $plan->next_chapter]);
        $ranges = $novel->stages()->where('stage', 'outline')->where('status', 'completed')->orderBy('id')->get()->map(fn ($stage): array => [$stage->input['range']['start'], $stage->input['range']['end']])->all();
        $this->assertSame([[0, 0], [1, 10], [11, 12], [13, 22], [23, 24]], $ranges);
        Http::assertSent(fn (Request $request): bool => str_contains(json_encode($request->data(), JSON_UNESCAPED_UNICODE), '本批章纲都属于同一个单元'));
        $service = app(OutlineGenerationService::class);
        $this->assertFalse($service->needsNextVolume($plan, 12));
        $this->assertTrue($service->needsNextVolume($plan, 13));
        Livewire::test(ViewNovel::class, ['record' => $novel->id])->assertActionHasLabel('extendVolume', '生成下一单元章节大纲')->callAction('extendVolume');
        $this->assertSame(36, $plan->refresh()->outline_through);
        $this->drain();
        $this->assertSame(['volume_ready', 37], [$plan->refresh()->status, $plan->next_chapter]);
        Livewire::test(ViewMasterOutline::class, ['record' => $novel->id])->assertSee('下一单元从第37章起');
        // 单元章数不在建议区间时提醒。
        $this->assertSame(['第1卷「灯塔卷」的单元「来信」（第1至5章）共5章，建议每个单元10至30章', '第1卷「灯塔卷」的单元「港口」（第31至36章）共6章，建议每个单元10至30章'],
            MasterOutline::unitIssues([[...$structure[0], 'arcs' => [$unit('来信', 1, 5), $unit('原档', 6, 30), $unit('港口', 31, 36)]]]));
    }

    /** 自动生产已结束的书，作者手动生成下一段章纲时要投递队列任务；自动生产还在推进时由它的编排器执行，不另派任务。 */
    public function test_extend_dispatches_unless_production_run_is_driving(): void
    {
        $confirmation = NovelSettingConfirmation::factory()->create(['confirmed_by' => auth()->id()]);
        $novel = $confirmation->novel;
        $novel->update(['target_chapters' => 70, 'max_execution_count' => 50, 'generation_config' => [...$novel->generation_config,
            'master_outline' => MasterOutline::VERSION, 'unit_rolling' => MasterOutline::UNIT_VERSION]]);
        $plan = app(OutlineGenerationService::class)->start($novel, $confirmation->id, auth()->user());
        $batch = function (int $start, int $end): string {
            $data = self::batch($start, $end, 70);
            unset($data['roadmap']);

            return json_encode($data);
        };
        Http::fakeSequence('https://api.openai.com/v1/responses')->push(B02SettingTest::response(json_encode(self::masterOutline(70))))
            ->push(B02SettingTest::response($batch(1, 9)))->push(B02SettingTest::response($batch(10, 18)));
        $this->drain();
        app(OutlineGenerationService::class)->continue($plan->id);
        $this->drain();
        $this->assertSame('volume_ready', $plan->refresh()->status);
        $novel->refresh()->update(['status' => NovelStatus::Paused]);
        $run = ProductionRun::factory()->create(['novel_id' => $novel->id, 'status' => 'running']);
        Bus::fake([RunOutlineBatchJob::class]);
        app(OutlineGenerationService::class)->extendVolume($plan->id);
        Bus::assertNotDispatched(RunOutlineBatchJob::class);
        // 回到可扩展状态，改为自动生产已完成后再扩展。
        $plan->refresh()->update(['status' => 'volume_ready']);
        $novel->refresh()->update(['status' => NovelStatus::Paused, 'current_stage' => Stage::Content]);
        $run->update(['status' => 'completed']);
        app(OutlineGenerationService::class)->extendVolume($plan->id);
        Bus::assertDispatched(RunOutlineBatchJob::class, fn (RunOutlineBatchJob $job): bool => $job->planId === $plan->id);
    }

    /** 粗卷纲与细卷纲两段生成：全书大纲只写粗卷纲（不分单元、按目标章数定卷数），进入每一卷前单独请求一次细卷纲；
     * 第一卷细化后章纲生成到第2个单元末，之后进入新卷时先细化这一卷，再只生成它的第一个单元。 */
    public function test_volume_detail_refines_each_volume_before_its_outlines(): void
    {
        $confirmation = NovelSettingConfirmation::factory()->create(['confirmed_by' => auth()->id()]);
        $novel = $confirmation->novel;
        $novel->update(['target_chapters' => 120, 'max_execution_count' => 50, 'generation_config' => [...$novel->generation_config,
            'master_outline' => MasterOutline::VERSION, 'unit_rolling' => MasterOutline::UNIT_VERSION, 'volume_detail' => MasterOutline::DETAIL_VERSION]]);
        $plan = app(OutlineGenerationService::class)->start($novel, $confirmation->id, auth()->user());
        $this->assertTrue(MasterOutline::detail($plan->config));
        $this->assertSame(['count' => 3, 'min' => 20, 'max' => 60], MasterOutline::volumeRange(120));
        $this->assertSame(['count' => 8, 'min' => 80, 'max' => 200], MasterOutline::volumeRange(1000));
        $volume = fn (string $title, int $start, int $end): array => ['title' => $title, 'start' => $start, 'end' => $end, 'goal' => $title.'目标', 'opponent' => '篡改者', 'climax' => $title.'高潮', 'ending_state' => $title.'卷末', 'threads_in_play' => ['A']];
        $master = [...self::masterOutline(120), 'volumes' => [$volume('灯塔卷', 1, 40), $volume('港口卷', 41, 80), $volume('重逢卷', 81, 120)]];
        $batch = function (int $start, int $end): string {
            $data = self::batch($start, $end, 120);
            unset($data['roadmap']);

            return json_encode($data);
        };
        Http::fakeSequence('https://api.openai.com/v1/responses')->push(B02SettingTest::response(json_encode($master)))
            ->push(B02SettingTest::response(json_encode(self::volumeDetail(1, 40))))
            ->push(B02SettingTest::response($batch(1, 10)))->push(B02SettingTest::response($batch(11, 20)))
            ->push(B02SettingTest::response($batch(21, 30)))->push(B02SettingTest::response($batch(31, 40)))
            ->push(B02SettingTest::response(json_encode(self::volumeDetail(41, 80))))
            ->push(B02SettingTest::response($batch(41, 50)))->push(B02SettingTest::response($batch(51, 60)));
        $this->drain();
        // 全书大纲只写粗卷纲：指令里不要求分单元，每卷先放一个整卷占位的单元。
        Http::assertSent(fn (Request $request): bool => str_contains(json_encode($request->data(), JSON_UNESCAPED_UNICODE), 'volumes是粗卷纲'));
        app(OutlineGenerationService::class)->continue($plan->id);
        $this->drain();
        $plan->refresh();
        $this->assertSame(['volume_ready', 41, 40], [$plan->status, $plan->next_chapter, $plan->outline_through]);
        $stages = $novel->stages()->where('stage', 'outline')->where('status', 'completed')->orderBy('id')->get();
        $this->assertSame(['master', 'volume_detail', null, null, null, null], $stages->map(fn ($stage): ?string => $stage->input['mode'] ?? null)->all());
        // 细卷纲请求带上总纲和全部粗卷纲；细化出的单元写进新的冻结卷弧规划，其余卷仍是占位。
        $this->assertSame([1, 40], [$stages[1]->input['range']['start'], $stages[1]->input['range']['end']]);
        $this->assertSame([1, 3], [$stages[1]->input['volume_detail']['volume_number'], $stages[1]->input['volume_detail']['volume_count']]);
        Http::assertSent(fn (Request $request): bool => str_contains(json_encode($request->data(), JSON_UNESCAPED_UNICODE), '划分剧情单元'));
        $structure = StoryStructureVersion::where('novel_id', $novel->id)->where('status', 'frozen')->latest('id')->firstOrFail()->structure;
        $this->assertSame([[1, 20], [21, 40]], array_map(fn (array $item): array => [$item['start'], $item['end']], $structure[0]['arcs']));
        $this->assertSame([[41, 80]], array_map(fn (array $item): array => [$item['start'], $item['end']], $structure[1]['arcs']));
        $this->assertSame(2, StoryStructureVersion::where('novel_id', $novel->id)->count());
        Livewire::test(ViewMasterOutline::class, ['record' => $novel->id])->assertSee('细卷纲（第1～40章这一卷的单元划分）');
        // 进入第二卷：先细化第二卷，再只生成它的第一个单元。
        $this->assertTrue(app(OutlineGenerationService::class)->needsNextVolume($plan, 21));
        app(OutlineGenerationService::class)->extendVolume($plan->id);
        $this->drain();
        $plan->refresh();
        $this->assertSame(['volume_ready', 61, 60], [$plan->status, $plan->next_chapter, $plan->outline_through]);
        $detail = $novel->stages()->where('stage', 'outline')->where('input->mode', 'volume_detail')->latest('id')->firstOrFail();
        $this->assertSame([2, 41], [$detail->input['volume_detail']['volume_number'], $detail->input['range']['start']]);
        $this->assertSame(40, collect($detail->input['previous_chapters'])->last()['chapter_number']);
        $this->assertSame([[41, 60], [61, 80]], array_map(fn (array $item): array => [$item['start'], $item['end']], StoryStructureVersion::where('novel_id', $novel->id)->where('status', 'frozen')->latest('id')->firstOrFail()->structure[1]['arcs']));
    }

    /** 旧计划仍冻结8192时，继续只重跑失败的章纲批次，并改用16384；已完成的全书大纲和细卷纲不重跑。截断仍整批失败。 */
    public function test_paused_legacy_outline_cap_continues_at_16384_without_rerunning_master_or_volume_detail(): void
    {
        $confirmation = NovelSettingConfirmation::factory()->create(['confirmed_by' => auth()->id()]);
        $novel = $confirmation->novel;
        $novel->update(['target_chapters' => 40, 'max_execution_count' => 20, 'generation_config' => [...$novel->generation_config,
            'master_outline' => MasterOutline::VERSION, 'unit_rolling' => MasterOutline::UNIT_VERSION, 'volume_detail' => MasterOutline::DETAIL_VERSION]]);
        $plan = app(OutlineGenerationService::class)->start($novel, $confirmation->id, auth()->user());
        $master = [...self::masterOutline(40), 'volumes' => [['title' => '灯塔卷', 'start' => 1, 'end' => 40, 'goal' => '找到师父', 'opponent' => '篡改者', 'climax' => '对质', 'ending_state' => '拿到原档', 'threads_in_play' => ['A']]]];
        $batch = function (int $start, int $end): string {
            $data = self::batch($start, $end, 40);
            unset($data['roadmap']);

            return json_encode($data);
        };
        Http::fakeSequence('https://api.openai.com/v1/responses')
            ->push(B02SettingTest::response(json_encode($master)))
            ->push(B02SettingTest::response(json_encode(self::volumeDetail(1, 40))))
            ->push(B02SettingTest::response('{"chapters":['))
            ->push(B02SettingTest::response($batch(1, 10)))->push(B02SettingTest::response($batch(11, 20)))
            ->push(B02SettingTest::response($batch(21, 30)))->push(B02SettingTest::response($batch(31, 40)));
        $this->drain();
        $this->assertSame(['paused', 'master_ready'], [$plan->fresh()->status, $plan->fresh()->stop_reason]);
        app(OutlineGenerationService::class)->continue($plan->id);
        $this->drain();
        $plan->refresh();
        $this->assertSame(['error', 'batch_failed', 1], [$plan->status, $plan->stop_reason, $plan->next_chapter]);
        $this->assertSame(0, $plan->chapters()->count());
        $this->assertSame('invalid_outline_schema', $novel->stages()->where('stage', 'outline')->latest('id')->firstOrFail()->output['data']['error_category']);
        DB::table('novel_outline_plans')->where('id', $plan->id)->update(['config' => json_encode([...$plan->config, 'max_output_tokens' => 8192])]);
        $this->assertSame(8192, $plan->fresh()->config['max_output_tokens']);
        app(OutlineGenerationService::class)->continue($plan->id);
        $this->drain();
        $plan->refresh();
        $this->assertSame(8192, $plan->config['max_output_tokens']);
        $this->assertSame(['completed', 41], [$plan->status, $plan->next_chapter]);
        $this->assertSame(40, $plan->chapters()->count());
        $this->assertSame(1, $novel->stages()->where('stage', 'outline')->where('input->mode', 'master')->count());
        $this->assertSame(1, $novel->stages()->where('stage', 'outline')->where('input->mode', 'volume_detail')->count());
        $retry = $novel->stages()->where('stage', 'outline')->where('input->range->start', 1)->where('status', 'completed')->latest('id')->firstOrFail();
        $this->assertSame(16384, $retry->input['generation_config']['max_output_tokens']);
        $this->assertSame(16384, CostLog::query()->where('novel_stage_id', $retry->id)->sole()->request_parameters['max_output_tokens']);
        Http::assertSent(fn (Request $request): bool => ($request['max_output_tokens'] ?? null) === 16384
            && str_contains(json_encode($request->data(), JSON_UNESCAPED_UNICODE), '本批输出上限为16384'));
    }

    /** 旧计划冻结180秒时，继续只把本批等待升到300秒，DeepSeek、GPT、Grok 共用，冻结配置不改。 */
    public function test_continue_upgrades_frozen_180_timeout_to_300_without_rewriting_plan(): void
    {
        $confirmation = NovelSettingConfirmation::factory()->create(['confirmed_by' => auth()->id()]);
        $novel = $confirmation->novel;
        $novel->update(['target_chapters' => 40, 'generation_config' => [...$novel->generation_config,
            'master_outline' => MasterOutline::VERSION, 'unit_rolling' => MasterOutline::UNIT_VERSION, 'volume_detail' => MasterOutline::DETAIL_VERSION]]);
        $plan = app(OutlineGenerationService::class)->start($novel, $confirmation->id, auth()->user());
        $master = [...self::masterOutline(40), 'volumes' => [['title' => '灯塔卷', 'start' => 1, 'end' => 40, 'goal' => '找到师父', 'opponent' => '篡改者', 'climax' => '对质', 'ending_state' => '拿到原档', 'threads_in_play' => ['A']]]];
        $batch = function (int $start, int $end): string {
            $data = self::batch($start, $end, 40);
            unset($data['roadmap']);

            return json_encode($data);
        };
        Http::fakeSequence('https://api.openai.com/v1/responses')
            ->push(B02SettingTest::response(json_encode($master)))
            ->push(B02SettingTest::response(json_encode(self::volumeDetail(1, 40))))
            ->push(['error' => ['message' => '测试服务中断']], 503)
            ->push(B02SettingTest::response($batch(1, 10)));
        $this->drain();
        $this->assertSame(['paused', 'master_ready'], [$plan->fresh()->status, $plan->fresh()->stop_reason]);
        app(OutlineGenerationService::class)->continue($plan->id);
        $this->drain();
        $plan->refresh();
        $this->assertSame(['error', 'batch_failed', 1], [$plan->status, $plan->stop_reason, $plan->next_chapter]);
        DB::table('novel_outline_plans')->where('id', $plan->id)->update(['config' => json_encode([...$plan->config, 'timeout_seconds' => 180])]);
        $this->assertSame(180, $plan->fresh()->config['timeout_seconds']);
        app(OutlineGenerationService::class)->continue($plan->id, true);
        $this->assertSame(300, collect($plan->fresh()->control_history)->last()['timeout_seconds']);
        $this->drain();
        $plan->refresh();
        $this->assertSame(180, $plan->config['timeout_seconds']);
        $retry = $novel->stages()->where('stage', 'outline')->where('input->range->start', 1)->where('status', 'completed')->latest('id')->firstOrFail();
        $this->assertSame(300, $retry->input['generation_config']['timeout_seconds']);
        $this->assertSame(300, CostLog::query()->where('novel_stage_id', $retry->id)->sole()->request_parameters['timeout_seconds']);
        $this->assertSame(1, $novel->stages()->where('stage', 'outline')->where('input->mode', 'master')->count());
        $this->assertSame(1, $novel->stages()->where('stage', 'outline')->where('input->mode', 'volume_detail')->count());
    }

    /** 全书页在请求期间自己刷新，并写明正在调用的那一步；细卷纲连接失败时书保持暂停，说明失败的那一次，继续前必须确认未知结果。 */
    public function test_master_page_follows_the_request_and_a_dropped_connection_stays_paused(): void
    {
        $confirmation = NovelSettingConfirmation::factory()->create(['confirmed_by' => auth()->id()]);
        $novel = $confirmation->novel;
        $novel->update(['target_chapters' => 40, 'max_execution_count' => 20, 'generation_config' => [...$novel->generation_config,
            'master_outline' => MasterOutline::VERSION, 'unit_rolling' => MasterOutline::UNIT_VERSION, 'volume_detail' => MasterOutline::DETAIL_VERSION]]);
        $calls = 0;
        $master = [...self::masterOutline(40), 'volumes' => [['title' => '灯塔卷', 'start' => 1, 'end' => 40, 'goal' => '找到师父', 'opponent' => '篡改者', 'climax' => '对质', 'ending_state' => '拿到原档', 'threads_in_play' => ['A']]]];
        Http::fake(['https://api.openai.com/v1/responses' => function () use (&$calls, $master) {
            $calls++;
            if ($calls === 1) {
                return Http::response(B02SettingTest::response(json_encode($master)));
            }

            throw new ConnectionException('Connection refused');
        }]);
        $plan = app(OutlineGenerationService::class)->start($novel, $confirmation->id, auth()->user());
        $page = Livewire::test(ViewMasterOutline::class, ['record' => $novel->id]);
        $page->assertSee('正在调用模型：生成全书大纲与分卷')->assertSee('这一页会自动刷新')->assertSeeHtml('wire:poll.5s');
        $this->drain();
        $this->assertSame(['paused', 'master_ready'], [$plan->fresh()->status, $plan->fresh()->stop_reason]);
        Livewire::test(ViewMasterOutline::class, ['record' => $novel->id])->assertSee('全书大纲与分卷已生成')->assertSee('下一步：到“卷与单元”页审阅')->assertDontSeeHtml('wire:poll.5s');
        app(OutlineGenerationService::class)->continue($plan->id);
        Livewire::test(ViewMasterOutline::class, ['record' => $novel->id])->assertSee('正在调用模型：为第1至40章「灯塔卷」划分单元')->assertSeeHtml('wire:poll.5s');
        $this->drain();
        $plan->refresh();
        $novel->refresh();
        $this->assertSame(['error', 'batch_failed', NovelStatus::Paused], [$plan->status, $plan->stop_reason, $novel->status]);
        $progress = app(NovelProgressQuery::class)->for($novel);
        $this->assertSame('为第1至40章「灯塔卷」划分单元：没有得到模型响应', $progress['headline']);
        $this->assertStringContainsString('供应商请求结果无法确认', $progress['detail']);
        $this->assertStringContainsString('已核查未知调用', $progress['detail']);
        Livewire::test(ViewMasterOutline::class, ['record' => $novel->id])->assertSee('没有得到模型响应')->assertSee('供应商请求结果无法确认')->assertDontSee('运行异常');
        try {
            app(OutlineGenerationService::class)->continue($plan->id);
            $this->fail('未知结果应先确认');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('未知', $exception->errors()['outline'][0]);
        }
        Livewire::test(ViewNovel::class, ['record' => $novel->id])
            ->callAction('continueOutline', ['confirm_unknown' => false])
            ->assertHasActionErrors(['confirm_unknown' => 'accepted']);
        Livewire::test(ViewNovel::class, ['record' => $novel->id])
            ->callAction('continueOutline', ['confirm_unknown' => true])
            ->assertNotified('正在调用模型：为第1至40章「灯塔卷」划分单元');
        $this->assertSame('pending', $plan->fresh()->status);
    }

    /** 带故事根基的设定：首批只排5章，之后每批10章。 */
    public function test_foundation_plan_uses_short_first_batch(): void
    {
        $setting = [...NovelSettingConfirmationFactory::setting(), 'opening_brief' => ['premise_hook' => '重生', 'items' => [['topic' => 'a', 'content' => 'b', 'technique' => 'c', 'chapter' => 1], ['topic' => 'd', 'content' => 'e', 'technique' => 'f', 'chapter' => 1], ['topic' => 'g', 'content' => 'h', 'technique' => 'i', 'chapter' => 2]]]];
        $confirmation = NovelSettingConfirmation::factory()->create(['setting' => $setting]);
        $novel = $confirmation->novel;
        $novel->update(['target_chapters' => 15]);
        $plan = app(OutlineGenerationService::class)->start($novel, $confirmation->id, auth()->user());
        $this->assertSame(OutlineGenerationService::FIRST_BATCH_SIZE, $plan->config['first_batch_size']);
        Http::fakeSequence('https://api.openai.com/v1/responses')->push(B02SettingTest::response(json_encode(self::batch(1, 5, 15))))->push(B02SettingTest::response(json_encode(self::batch(6, 15, 15))));
        $this->drain();
        $this->assertSame('completed', $plan->fresh()->status);
        $this->assertSame([['start' => 1, 'end' => 5, 'total' => 15], ['start' => 6, 'end' => 15, 'total' => 15]], $novel->stages()->where('stage', 'outline')->orderBy('id')->get()->map(fn ($stage): array => $stage->input['range'])->all());
        $this->assertSame(2, OutlineGenerationService::batchCount(15));
        $this->assertSame(2, OutlineGenerationService::batchCount(15, false));
        $this->assertSame(11, OutlineGenerationService::batchCount(100));
    }

    /** 顶层多给的说明字段直接丢掉；后续批次夹带的全书走向同样丢掉，不能覆盖冻结走向。 */
    public function test_unknown_top_level_fields_are_dropped(): void
    {
        $parsed = OutlineSchema::parse(json_encode([...self::batch(1, 10, 10, false), 'chapters_note' => '说明']), 1, 10, 10);
        $this->assertSame(['chapters', 'handoff', 'roadmap'], array_keys($parsed));
        $later = self::batch(11, 20, 20, false);
        $later['roadmap'] = self::batch(1, 10, 20, false)['roadmap'];
        $this->assertArrayNotHasKey('roadmap', OutlineSchema::parse(json_encode($later), 11, 20, 20));
    }

    /** 冻结前的旧计划不带节奏：请求结构不变，响应里多出的节奏字段丢掉。 */
    public function test_plans_without_frozen_rhythm_keep_old_schema(): void
    {
        $this->assertArrayNotHasKey('rhythm', OutlineSchema::schema(new JsonSchemaTypeFactory, 1, 10, 10)['chapters']->toArray()['items']['properties']);
        $parsed = OutlineSchema::parse(json_encode(self::batch()), 1, 10, 10);
        $this->assertArrayNotHasKey('rhythm', $parsed['chapters'][0]);
        $this->assertSame('档案室的第1份证据', $parsed['chapters'][0]['title']);
    }
}
