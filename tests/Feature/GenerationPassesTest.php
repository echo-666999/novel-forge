<?php

namespace Tests\Feature;

use App\Jobs\RunOutlineBatchJob;
use App\Models\ChapterGenerationRun;
use App\Models\ChapterVersion;
use App\Models\NovelSettingConfirmation;
use App\Models\ScenePlanVersion;
use App\Models\StoryStructureVersion;
use App\Models\User;
use App\Services\Pipeline\ContentExecutionService;
use App\Services\Pipeline\ContentGenerationService;
use App\Services\Pipeline\ContentSchema;
use App\Services\Pipeline\ContentStyleRules;
use App\Services\Pipeline\CreateNovelService;
use App\Services\Pipeline\MasterOutline;
use App\Services\Pipeline\OutlineExecutor;
use App\Services\Pipeline\OutlineGenerationService;
use App\Services\Pipeline\OutlineRhythm;
use App\Services\Pipeline\ReadingQuality;
use App\Services\Pipeline\RecurringCharacters;
use App\Services\Pipeline\ScenePlanning;
use App\Services\Pipeline\StoryProfile;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** 新书才打开的阅读重写、默认润色和几项本地提醒。旧书和已经开始的运行不补。 */
class GenerationPassesTest extends TestCase
{
    use DatabaseMigrations;

    /** @return array<string, mixed> */
    protected function migrateFreshUsing(): array
    {
        return ['--path' => ['database/migrations', 'database/settings']];
    }

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        config(['app.env' => 'local', 'ai.providers.openai.key' => 'sk-passes-test', 'ai.providers.openai.url' => 'https://api.openai.com/v1']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create());
    }

    protected function tearDown(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        DB::table('scene_plan_versions')->delete();
        B04ContentTest::clearFixtures();
        parent::tearDown();
    }

    public function test_new_books_freeze_the_passes_and_chapter_runs_copy_them(): void
    {
        $novel = app(CreateNovelService::class)->createAndStart([...B02SettingTest::input(), 'title' => '开关新书'], false)->novel;
        $this->assertSame([
            ReadingQuality::REWRITE_VERSION,
            ContentStyleRules::POLISH_VERSION,
            ScenePlanning::STREAK_VERSION,
            OutlineRhythm::MACRO_BLOCK,
            OutlineRhythm::PAYOFF_GAP,
            StoryProfile::SAMPLE_VERSION,
            RecurringCharacters::DRAFT_VERSION,
            ContentStyleRules::PROP_CAP,
        ], [
            $novel->generation_config['reading_rewrite'],
            $novel->generation_config['style_polish'],
            $novel->generation_config['scene_streak'],
            $novel->generation_config['macro_goal_block'],
            $novel->generation_config['payoff_gap'],
            $novel->generation_config['sample_instruction'],
            $novel->generation_config['character_card_draft'],
            $novel->generation_config['prop_cap'],
        ]);

        $plain = B04ContentTest::readyNovel();
        $plain->update(['chapter_length_policy' => ['min_characters' => 2500, 'max_characters' => 3500]]);
        $plainRun = app(ContentGenerationService::class)->start($plain, User::firstOrFail());
        $this->assertSame(9, $plainRun->request_limit);
        $this->assertArrayNotHasKey('reading_rewrite', $plainRun->config);
        $this->assertArrayNotHasKey('style_polish', $plainRun->config);

        $flagged = B04ContentTest::readyNovel();
        $flagged->update(['chapter_length_policy' => ['min_characters' => 2500, 'max_characters' => 3500], 'generation_config' => [...($flagged->generation_config ?? []),
            'reading_rewrite' => ReadingQuality::REWRITE_VERSION, 'style_polish' => ContentStyleRules::POLISH_VERSION,
            'sample_instruction' => StoryProfile::SAMPLE_VERSION, 'prop_cap' => ContentStyleRules::PROP_CAP]]);
        $run = app(ContentGenerationService::class)->start($flagged, User::firstOrFail());
        $this->assertSame(13, $run->request_limit);
        $this->assertSame(ReadingQuality::REWRITE_VERSION, $run->config['reading_rewrite']);
        $this->assertSame(ContentStyleRules::POLISH_VERSION, $run->config['style_polish']);
        $this->assertSame(StoryProfile::SAMPLE_VERSION, $run->config['sample_instruction']);
        $this->assertSame(ContentStyleRules::PROP_CAP, $run->config['prop_cap']);
    }

    public function test_low_scores_rewrite_once_and_polish_uses_the_next_pass(): void
    {
        $run = ChapterGenerationRun::factory()->create(['config' => [
            'reading_rewrite' => ReadingQuality::REWRITE_VERSION, 'style_polish' => ContentStyleRules::POLISH_VERSION, 'max_retries' => 1,
        ], 'request_limit' => 9, 'requests_used' => 3, 'retry_count' => 1, 'control_history' => []]);
        $run->chapter->novel->update(['max_execution_count' => 50, 'execution_count' => 0]);
        $body = B04ContentTest::body();
        $version = ChapterVersion::factory()->create(['run_id' => $run->id, 'chapter_id' => $run->chapter_id, 'body' => $body,
            'body_hash' => hash('sha256', $body), 'character_count' => ContentSchema::count($body)]);
        $run->chapter->update(['current_candidate_version_id' => $version->id]);
        $service = app(ContentExecutionService::class);
        $low = ['reading_quality' => ['payoff' => 1, 'emotion' => 2, 'top_fix' => '把对峙写长']];
        $high = ['reading_quality' => ['payoff' => 4, 'emotion' => 4, 'top_fix' => '']];

        $this->assertSame('style_polish', $service->continuationAfterPass($run->fresh(), $high, $version->body_hash)['action']);
        $rewrite = $service->continuationAfterPass($run->fresh(), $low, $version->body_hash);
        $this->assertSame('reading_rewrite', $rewrite['action']);
        $this->assertSame(3, $rewrite['requests_used']);
        $run->update(['control_history' => [$rewrite]]);
        $this->assertSame('style_polish', $service->continuationAfterPass($run->fresh(), $low, $version->body_hash)['action']);
        $run->update(['control_history' => [$rewrite, ['action' => 'style_polish', 'body_hash' => $version->body_hash, 'requests_used' => 5]]]);
        $this->assertNull($service->continuationAfterPass($run->fresh(), $low, $version->body_hash));
        $run->update(['requests_used' => 8, 'control_history' => []]);
        $this->assertSame('reading_rewrite', $service->continuationAfterPass($run->fresh(), $low, $version->body_hash)['action']);
        $plain = ChapterGenerationRun::factory()->create(['config' => ['max_retries' => 1], 'request_limit' => 9, 'requests_used' => 3, 'retry_count' => 1, 'control_history' => []]);
        $plain->chapter->novel->update(['max_execution_count' => 50, 'execution_count' => 0]);
        $plainVersion = ChapterVersion::factory()->create(['run_id' => $plain->id, 'chapter_id' => $plain->chapter_id, 'body' => $body,
            'body_hash' => hash('sha256', $body), 'character_count' => ContentSchema::count($body)]);
        $plain->chapter->update(['current_candidate_version_id' => $plainVersion->id]);
        $this->assertNull($service->continuationAfterPass($plain->fresh(), $low, $plainVersion->body_hash));
    }

    public function test_scene_streak_reminds_when_place_and_closing_cast_repeat(): void
    {
        $novel = B04ContentTest::readyNovel();
        $plan = $novel->outlinePlans()->firstOrFail();
        foreach ($plan->chapters()->whereIn('chapter_number', [1, 2])->get() as $chapter) {
            ScenePlanVersion::query()->create(['novel_id' => $novel->id, 'outline_chapter_id' => $chapter->id, 'status' => 'frozen',
                'scenes' => [['place' => '灯塔', 'participants' => '林澈'], ['place' => '港口', 'participants' => '林澈、工头']],
                'source_hash' => 'x', 'content_hash' => 'y', 'reason' => '测试', 'actor_id' => User::firstOrFail()->id, 'created_at' => now()]);
        }
        $reminder = app(ScenePlanning::class)->streakReminder($plan, 3);
        $this->assertSame('开场地点「灯塔」配上收尾人物「林澈、工头」已经连续2章。本章换一个开场地点，或换掉收尾时在场的人。', $reminder);
        $this->assertNull(app(ScenePlanning::class)->streakReminder($plan, 2));
    }

    public function test_macro_goal_gap_blocks_a_new_book_master_outline(): void
    {
        $confirmation = NovelSettingConfirmation::factory()->create(['confirmed_by' => auth()->id()]);
        $novel = $confirmation->novel;
        $novel->update(['target_chapters' => 70, 'max_execution_count' => 50, 'generation_config' => [...$novel->generation_config,
            'master_outline' => MasterOutline::VERSION, 'unit_rolling' => MasterOutline::UNIT_VERSION,
            'macro_goal_block' => OutlineRhythm::MACRO_BLOCK, 'payoff_gap' => OutlineRhythm::PAYOFF_GAP]]);
        $plan = app(OutlineGenerationService::class)->start($novel, $confirmation->id, auth()->user());
        $this->assertSame(OutlineRhythm::MACRO_BLOCK, $plan->config['macro_goal_block']);
        $this->assertSame(OutlineRhythm::PAYOFF_GAP_CHAPTERS, $plan->config['payoff_rhythm']['setup_gap']);

        $old = NovelSettingConfirmation::factory()->create(['confirmed_by' => auth()->id()]);
        $old->novel->update(['target_chapters' => 70, 'max_execution_count' => 50, 'generation_config' => [...$old->novel->generation_config,
            'master_outline' => MasterOutline::VERSION, 'unit_rolling' => MasterOutline::UNIT_VERSION]]);
        $oldPlan = app(OutlineGenerationService::class)->start($old->novel, $old->id, auth()->user());
        $this->assertArrayNotHasKey('macro_goal_block', $oldPlan->config);
        $this->assertArrayNotHasKey('setup_gap', $oldPlan->config['payoff_rhythm']);

        Http::fake(['https://api.openai.com/v1/responses' => Http::response(B02SettingTest::response(json_encode(B03OutlineTest::masterOutline(70))))]);
        $before = StoryStructureVersion::where('novel_id', $novel->id)->count();
        $job = Queue::pushed(RunOutlineBatchJob::class)->first(fn (RunOutlineBatchJob $queued): bool => $queued->planId === $plan->id);
        $this->assertInstanceOf(RunOutlineBatchJob::class, $job);
        $job->handle(app(OutlineGenerationService::class), app(OutlineExecutor::class));
        $this->assertSame(['error', 'batch_failed'], [$plan->refresh()->status, $plan->stop_reason]);
        $this->assertSame($before, StoryStructureVersion::where('novel_id', $novel->id)->count());
        $this->assertSame('macro_goal_gap', $novel->stages()->where('stage', 'outline')->latest('id')->firstOrFail()->output['data']['error_category']);
    }
}
