<?php

namespace Tests\Feature;

use App\Enums\NovelStatus;
use App\Filament\Resources\Novels\Pages\VolumeReviewPlan;
use App\Jobs\GenerateVolumeReviewJob;
use App\Models\Chapter;
use App\Models\ChapterGenerationRun;
use App\Models\ChapterVersion;
use App\Models\Novel;
use App\Models\NovelOutlinePlan;
use App\Models\NovelSettingConfirmation;
use App\Models\ProductionRun;
use App\Models\StoryStructureVersion;
use App\Models\StorySummary;
use App\Models\User;
use App\Models\VolumePlanReview;
use App\Services\Ai\OutlineGenerationAgent;
use App\Services\Ai\TextRequestOptions;
use App\Services\Pipeline\ChapterProductionStepper;
use App\Services\Pipeline\CreateNovelService;
use App\Services\Pipeline\MasterOutline;
use App\Services\Pipeline\OutlineGenerationService;
use App\Services\Pipeline\PlanReview;
use App\Services\Pipeline\StoryStructure;
use App\Services\Pipeline\StorySummaries;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Livewire;
use ReflectionMethod;
use Tests\TestCase;

/** 复盘：下一单元章纲吸收上一单元的实际结局；卷写完后的调整由作者确认，只改还没写到的卷。 */
class PlanReviewTest extends TestCase
{
    use DatabaseMigrations;

    /** 只运行项目迁移与设置迁移，跳过 SQLite 不支持的扩展迁移。
     * @return array{'--path': list<string>}
     */
    protected function migrateFreshUsing(): array
    {
        return ['--path' => ['database/migrations', 'database/settings']];
    }

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create());
    }

    protected function tearDown(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        B04ContentTest::clearFixtures();
        if (Schema::hasTable('production_runs')) {
            DB::table('production_runs')->delete();
        }
        parent::tearDown();
    }

    /** 本批正好从新单元开头写、上一单元已提交并有摘要时，带上摘要和落点；计划结局和正文不一致时两边都留下。 */
    public function test_unit_review_carries_the_actual_ending(): void
    {
        $novel = $this->book(10);
        $this->summary($novel);
        $service = app(PlanReview::class);
        $config = $this->planConfig();
        $withoutLanding = $service->unitReview($novel, 11, $config);
        $this->assertNull($withoutLanding['landing']);
        $this->assertSame('计划拿到执照', $withoutLanding['unit']['planned_ending']);
        $this->assertSame('执照没办下来，摊子已经开张。', $withoutLanding['ending_state']);
        $this->assertNotSame($withoutLanding['unit']['planned_ending'], $withoutLanding['ending_state']);

        Chapter::factory()->create([
            'novel_id' => $novel->id, 'number' => 10,
            'progression_result' => ['milestone_review' => ['achievement' => 'missing', 'reason' => '执照没写到', 'ending_state' => '计划拿到执照']],
        ]);
        $review = $service->unitReview($novel, 11, $config);
        $this->assertSame(['起摊', 1, 10], [$review['unit']['title'], $review['unit']['start'], $review['unit']['end']]);
        $this->assertSame(['工商审核还在等通知'], $review['carry_over']);
        $this->assertSame('missing', $review['landing']['achievement']);
        $this->assertSame('执照没写到', $review['landing']['reason']);

        $this->assertNull($service->unitReview($novel, 12, $config));
        $this->assertNull($service->unitReview($novel, 1, $config));
        $this->assertNull($service->unitReview($novel, 11, ['unit_rolling' => MasterOutline::UNIT_VERSION]));
        $this->assertNull($service->unitReview($this->book(10), 11, $config));
        $novel->update(['chapters_done' => 9]);
        $this->assertNull($service->unitReview($novel->refresh(), 11, $config));
    }

    /** 确认只改还没写到的卷，章序不变；依据变了不能确认；没有改动或驳回都不另存版本。 */
    public function test_confirm_revises_only_unwritten_volumes(): void
    {
        $novel = $this->book(20);
        $this->summary($novel);
        $before = StoryStructureVersion::where('novel_id', $novel->id)->sole()->structure;
        $changed = PlanReview::apply($before, [
            ['start' => 1, 'goal' => '不该改已写卷', 'opponent' => '不该改'],
            ['start' => 21, 'title' => '邻县', 'goal' => '改去邻县', 'opponent' => '钱有福', 'climax' => '当面对质', 'ending_state' => '邻县站稳'],
        ], 20);
        $this->assertSame($before[0], $changed[0]);
        $this->assertSame([21, 30, '改去邻县', '主要对手与矛盾：钱有福', '当面对质', '邻县站稳'], [
            $changed[1]['start'], $changed[1]['end'], $changed[1]['goal'], $changed[1]['turning_point'], $changed[1]['climax'], $changed[1]['ending_state'],
        ]);
        $this->assertSame($before[1]['arcs'], $changed[1]['arcs']);
        $this->assertNull(PlanReview::apply($before, [['start' => 21, 'goal' => '改去邻县']], 21));
        $this->assertNull(PlanReview::apply($before, [], 20));
        $parsed = PlanReview::parse(json_encode([
            'differences' => [' 差别一 ', ''],
            'adjustments' => [['start' => 21, 'goal' => '改去邻县', 'opponent' => '钱有福', 'title' => ''], ['start' => '21', 'goal' => '丢掉'], '坏的'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $this->assertSame(['差别一'], $parsed['differences']);
        $this->assertSame([['start' => 21, 'goal' => '改去邻县', 'opponent' => '钱有福']], $parsed['adjustments']);

        $service = app(PlanReview::class);
        $author = User::firstOrFail();
        $accepted = $service->confirm($this->proposed($novel, [['start' => 21, 'goal' => '改去邻县', 'opponent' => '钱有福']]), $author, '实际没往邻镇走');
        $this->assertSame('accepted', $accepted->status);
        $latest = StoryStructureVersion::where('novel_id', $novel->id)->where('status', 'frozen')->latest('id')->firstOrFail()->structure;
        $this->assertSame('第一卷的目标', $latest[0]['goal']);
        $this->assertSame('转折', $latest[0]['turning_point']);
        $this->assertSame('改去邻县', $latest[1]['goal']);
        $this->assertSame('主要对手与矛盾：钱有福', $latest[1]['turning_point']);
        $this->assertSame([1, 10, 11, 20], [$latest[0]['arcs'][0]['start'], $latest[0]['arcs'][0]['end'], $latest[0]['arcs'][1]['start'], $latest[0]['arcs'][1]['end']]);

        $stale = $this->proposed($novel->refresh(), [['start' => 21, 'goal' => '再改一次']]);
        StorySummary::factory()->create([
            'novel_id' => $novel->id, 'scope' => 'unit', 'start_chapter' => 1, 'end_chapter' => 10,
            'summary' => '另一版摘要', 'ending_state' => '另一版结局', 'carry_over' => ['新的未了'],
        ]);
        $this->assertThrows(fn () => $service->confirm($stale, $author, '依据已变'), ValidationException::class);
        $this->assertSame('proposed', $stale->fresh()->status);

        $versions = StoryStructureVersion::where('novel_id', $novel->id)->count();
        $empty = $service->confirm($this->proposed($novel->refresh(), []), $author, '没有要改的');
        $this->assertSame('accepted', $empty->status);
        $rejected = $service->reject($this->proposed($novel->refresh(), [['start' => 21, 'goal' => '驳回这条']]), $author, '先不改');
        $this->assertSame('rejected', $rejected->status);
        $this->assertSame($versions, StoryStructureVersion::where('novel_id', $novel->id)->count());
        $this->assertSame('改去邻县', StoryStructureVersion::where('novel_id', $novel->id)->latest('id')->firstOrFail()->structure[1]['goal']);
        $this->assertThrows(fn () => $service->reject($this->proposed($novel, []), $author, ' '), ValidationException::class);
    }

    /** 卷写完后页面可以发起复盘，不直接请求模型；确认后另存后续卷，没开复盘的书没有这个按钮。 */
    public function test_page_dispatches_generation_and_accepts_a_proposal(): void
    {
        $novel = $this->book(20);
        $this->summary($novel);
        $this->assertSame([['start' => 1, 'end' => 20, 'title' => '第一卷']], app(PlanReview::class)->due($novel));
        Bus::fake([GenerateVolumeReviewJob::class]);
        Livewire::test(VolumeReviewPlan::class, ['record' => $novel->id])
            ->assertSee('一卷写完后，可以对照粗卷纲')
            ->assertActionVisible('generate')
            ->callAction('generate')
            ->assertNotified('已开始生成，稍后刷新查看');
        Bus::assertDispatched(GenerateVolumeReviewJob::class, fn (GenerateVolumeReviewJob $job): bool => $job->novelId === $novel->id && $job->volumeStart === 1 && $job->actorId === User::firstOrFail()->id);

        $review = $this->proposed($novel, [['start' => 21, 'goal' => '改去邻县']]);
        Livewire::test(VolumeReviewPlan::class, ['record' => $novel->id])
            ->assertSee('执照没办下来')
            ->assertSee('待确认')
            ->assertActionHidden('generate')
            ->callTableAction('accept', $review, ['reason' => '按实际结局改后续卷'])
            ->assertHasNoActionErrors()
            ->assertNotified('已采纳，后续卷纲另存新版本');
        $saved = StoryStructureVersion::where('novel_id', $novel->id)->latest('id')->firstOrFail()->structure;
        $this->assertSame('改去邻县', $saved[1]['goal']);
        $this->assertSame('第一卷的目标', $saved[0]['goal']);

        $plain = Novel::factory()->create();
        Livewire::test(VolumeReviewPlan::class, ['record' => $plain->id])
            ->assertSee('本书没有开启卷复盘')
            ->assertActionHidden('generate');
    }

    /** 新书同时冻结复盘；章纲指令要求从实际结局接上，卷复盘请求单独成一次结构化调用。 */
    public function test_new_books_freeze_plan_review_and_outlines_follow_the_text(): void
    {
        $novel = app(CreateNovelService::class)->createAndStart([...B02SettingTest::input(), 'title' => '复盘新书'], false)->novel;
        $this->assertSame(PlanReview::VERSION, $novel->generation_config['plan_review']);
        $this->assertTrue(PlanReview::enabled($novel->generation_config));
        $this->assertFalse(PlanReview::enabled(['plan_review' => PlanReview::VERSION]));
        $this->assertFalse(PlanReview::frozen(null));

        $withReview = (new OutlineGenerationAgent(TextRequestOptions::outline(0.7, 11, 20, 30, 180)->withUnitReview(true)))->instructions();
        $this->assertStringContainsString('从这里的实际结局接上', $withReview);
        $this->assertStringContainsString('把已经发生的偏差写进本单元的目标和冲突', $withReview);
        $this->assertStringNotContainsString('单元复盘', (new OutlineGenerationAgent(TextRequestOptions::outline(0.7, 11, 20, 30, 180)))->instructions());
        $this->assertSame('本批若是新单元的开头，unit_review是最近一个已经写完的单元按正式正文写的摘要和落点检查；它和本批之间若还有已生成、尚未写正文的章纲，那些章仍在已有章纲里。实际结局与计划不同时，从实际结局接上，不要按过时的结束状态往下写。', PlanReview::outlinePromptPrefix());

        $options = TextRequestOptions::volumeReview(1, 20);
        $this->assertTrue($options->isStructured());
        $this->assertNull($options->outlineRange);
        $this->assertSame(PlanReview::VERSION, $options->toArray()['schema_version']);
        $this->assertSame(['start' => 1, 'end' => 20], $options->toArray()['volume']);
        $this->expectException(InvalidArgumentException::class);
        TextRequestOptions::volumeReview(5, 4);
    }

    /** 章纲领先一个尚未写的单元时，复盘用再往前那个已经写完的单元；紧挨着的单元已经提交时仍用它，没有摘要则为空。 */
    public function test_unit_review_uses_the_latest_written_unit_across_an_unwritten_lead(): void
    {
        $novel = $this->book(10);
        $this->summary($novel);
        $review = app(PlanReview::class)->unitReview($novel, 21, $this->planConfig());
        $this->assertSame([1, 10, '执照没办下来，摊子已经开张。'], [$review['unit']['start'], $review['unit']['end'], $review['ending_state']]);

        $novel->update(['chapters_done' => 20]);
        $this->assertNull(app(PlanReview::class)->unitReview($novel->refresh(), 21, $this->planConfig()));

        StorySummary::factory()->create([
            'novel_id' => $novel->id, 'scope' => 'unit', 'start_chapter' => 11, 'end_chapter' => 20, 'title' => '站稳',
            'summary' => '摊子站稳了。', 'ending_state' => '摊子站稳了。', 'carry_over' => [],
        ]);
        $later = app(PlanReview::class)->unitReview($novel->refresh(), 21, $this->planConfig());
        $this->assertSame([11, 20], [$later['unit']['start'], $later['unit']['end']]);
    }

    /** 自动生产开写最后一个已有章纲的单元前，先补刚写完的单元摘要，再去生成下一段章纲。 */
    public function test_production_summarizes_the_finished_unit_before_the_next_outline(): void
    {
        $novel = Novel::factory()->create([
            'target_chapters' => 6,
            'status' => NovelStatus::Paused,
            'max_execution_count' => 20,
            'generation_config' => [
                'model' => 'gpt-4.1-mini',
                'plan_review' => PlanReview::VERSION,
                'unit_rolling' => MasterOutline::UNIT_VERSION,
                'story_summary' => StorySummaries::VERSION,
            ],
        ]);
        $arc = fn (string $title, int $start, int $end, string $ending): array => [
            'title' => $title, 'start' => $start, 'end' => $end, 'goal' => $title.'的目标',
            'turning_point' => '转折', 'climax' => '高潮', 'ending_state' => $ending,
        ];
        app(StoryStructure::class)->save($novel->id, User::firstOrFail(), [[
            ...$arc('第一卷', 1, 6, '本卷结束'),
            'arcs' => [$arc('起摊', 1, 2, '计划拿到执照'), $arc('站稳', 3, 4, '摊子站稳'), $arc('邻镇', 5, 6, '邻镇站稳')],
        ]], true, '测试分卷', null);
        $novel->update(['chapters_done' => 2]);
        foreach ([1, 2] as $number) {
            $body = ChapterGenerationRun::factory()->create();
            $body->chapter->update(['novel_id' => $novel->id, 'number' => $number, 'title' => '第'.$number.'章']);
            $version = ChapterVersion::factory()->create(['run_id' => $body->id]);
            $body->chapter->update(['formal_version_id' => $version->id]);
        }
        $plan = NovelOutlinePlan::factory()->create([
            'novel_id' => $novel->id,
            'status' => 'volume_ready',
            'next_chapter' => 5,
            'outline_through' => 4,
            'target_chapters' => 6,
            'config' => ['model' => 'gpt-4.1-mini', 'unit_rolling' => MasterOutline::UNIT_VERSION, 'plan_review' => PlanReview::VERSION, 'enable_fine_outline' => true],
        ]);
        $run = ProductionRun::factory()->create([
            'novel_id' => $novel->id, 'status' => 'running', 'step' => 'content',
            'start_chapter' => 1, 'chapter_limit' => 4, 'artifacts' => ['chapter_number' => 3],
        ]);
        config(['ai.providers.openai.key' => 'sk-plan-review-isolated', 'ai.providers.openai.url' => 'https://api.openai.com/v1']);
        Http::fake(['https://api.openai.com/v1/responses' => Http::response(B02SettingTest::response(json_encode([
            'summary' => '执照没办下来，摊子先开了。', 'ending_state' => '摊子已经开张。', 'carry_over' => ['工商还在等通知'],
        ], JSON_UNESCAPED_UNICODE)))]);

        $artifacts = app(ChapterProductionStepper::class)->perform($run, $novel->refresh(), User::firstOrFail(), $run->artifacts);

        $this->assertSame('outline', $run->step);
        $this->assertSame('pending', $plan->fresh()->status);
        $this->assertArrayHasKey('summary_id', $artifacts['summaries_checked']['3'][0]);
        $review = app(PlanReview::class)->unitReview($novel->refresh(), 5, $plan->fresh()->config);
        $this->assertSame([1, 2, '摊子已经开张。'], [$review['unit']['start'], $review['unit']['end'], $review['ending_state']]);
        Http::assertSentCount(1);
    }

    /** 大纲计划启动时才抄上复盘标记；旧书没有这个标记，已启动的计划也不会补。 */
    public function test_outline_plans_copy_the_flag_only_for_new_books(): void
    {
        Bus::fake();
        $author = User::firstOrFail();
        $confirmation = NovelSettingConfirmation::factory()->create(['confirmed_by' => $author->id]);
        $confirmation->novel->update(['generation_config' => [...$confirmation->novel->generation_config,
            'master_outline' => MasterOutline::VERSION, 'unit_rolling' => MasterOutline::UNIT_VERSION,
            'story_summary' => StorySummaries::VERSION, 'plan_review' => PlanReview::VERSION]]);
        $plan = app(OutlineGenerationService::class)->start($confirmation->novel->refresh(), $confirmation->id, $author);
        $this->assertSame(PlanReview::VERSION, $plan->config['plan_review']);

        $old = NovelSettingConfirmation::factory()->create(['confirmed_by' => $author->id]);
        $old->novel->update(['generation_config' => [...$old->novel->generation_config,
            'master_outline' => MasterOutline::VERSION, 'unit_rolling' => MasterOutline::UNIT_VERSION]]);
        $oldPlan = app(OutlineGenerationService::class)->start($old->novel->refresh(), $old->id, $author);
        $this->assertArrayNotHasKey('plan_review', $oldPlan->config);
    }

    /** 两卷连续覆盖 30 章；先冻结，再记已提交章数，避免已提交章位挡住第一次保存。 */
    private function book(int $done): Novel
    {
        $novel = Novel::factory()->create([
            'target_chapters' => 30,
            'generation_config' => [
                'plan_review' => PlanReview::VERSION,
                'unit_rolling' => MasterOutline::UNIT_VERSION,
                'story_summary' => StorySummaries::VERSION,
            ],
        ]);
        $arc = fn (string $title, int $start, int $end, string $ending): array => [
            'title' => $title, 'start' => $start, 'end' => $end, 'goal' => $title.'的目标',
            'turning_point' => '转折', 'climax' => '高潮', 'ending_state' => $ending,
        ];
        app(StoryStructure::class)->save($novel->id, User::firstOrFail(), [
            [...$arc('第一卷', 1, 20, '本卷结束'), 'arcs' => [$arc('起摊', 1, 10, '计划拿到执照'), $arc('站稳', 11, 20, '摊子站稳')]],
            [...$arc('第二卷', 21, 30, '邻镇开张'), 'arcs' => [$arc('邻镇', 21, 30, '邻镇站稳')]],
        ], true, '测试分卷', null);
        $novel->update(['chapters_done' => $done]);

        return $novel->refresh();
    }

    /** 上一单元的当前摘要，结局和计划不同。 */
    private function summary(Novel $novel): StorySummary
    {
        return StorySummary::factory()->create([
            'novel_id' => $novel->id, 'scope' => 'unit', 'start_chapter' => 1, 'end_chapter' => 10, 'title' => '起摊',
            'summary' => '周小麦没办下执照，先把摊子摆起来了。', 'ending_state' => '执照没办下来，摊子已经开张。', 'carry_over' => ['工商审核还在等通知'],
        ]);
    }

    /** @param  list<array<string, mixed>>  $adjustments */
    private function proposed(Novel $novel, array $adjustments): VolumePlanReview
    {
        return VolumePlanReview::factory()->create([
            'novel_id' => $novel->id, 'volume_start' => 1, 'volume_end' => 20, 'title' => '第一卷',
            'differences' => ['执照没办下来'], 'adjustments' => $adjustments, 'source_hash' => $this->sourceHash($novel),
        ]);
    }

    /** @return array{plan_review: string, unit_rolling: string} */
    private function planConfig(): array
    {
        return ['plan_review' => PlanReview::VERSION, 'unit_rolling' => MasterOutline::UNIT_VERSION];
    }

    private function sourceHash(Novel $novel): string
    {
        return (new ReflectionMethod(PlanReview::class, 'sourceHash'))->invoke(app(PlanReview::class), $novel);
    }
}
