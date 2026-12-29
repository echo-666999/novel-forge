<?php

namespace Tests\Feature;

use App\Enums\ReviewStrictness;
use App\Filament\Pages\ProductionOverview;
use App\Filament\Resources\Novels\NovelResource;
use App\Filament\Resources\Novels\Pages\BlueprintVersions;
use App\Filament\Resources\Novels\Pages\ConfirmSettingVersion;
use App\Filament\Resources\Novels\Pages\GuidedCreateNovel;
use App\Filament\Resources\Novels\Pages\ListNovels;
use App\Filament\Resources\Novels\Pages\PrepareNovel;
use App\Filament\Resources\Novels\Pages\ViewNovel;
use App\Filament\Resources\Novels\Pages\ViewNovelCosts;
use App\Filament\Resources\Novels\Pages\ViewNovelRun;
use App\Jobs\ReviseSettingJob;
use App\Jobs\RunOutlineBatchJob;
use App\Jobs\RunSettingJob;
use App\Models\ChapterGenerationRun;
use App\Models\ChapterSubmissionRun;
use App\Models\CostLog;
use App\Models\Novel;
use App\Models\NovelDraft;
use App\Models\OutlineChapterRevision;
use App\Models\ProductionRun;
use App\Models\SettingRevision;
use App\Models\StoryStructureVersion;
use App\Models\User;
use App\Services\Ai\NovelCostSummary;
use App\Services\Pipeline\CreateNovelService;
use App\Services\Pipeline\GuidedPremise;
use App\Services\Pipeline\MasterOutline;
use App\Services\Pipeline\NovelPreparationService;
use App\Services\Pipeline\NovelProgressQuery;
use App\Services\Pipeline\PlanningJson;
use App\Services\Pipeline\SettingRevisionService;
use App\Services\Pipeline\StageModels;
use App\Services\Pipeline\StorySummaries;
use App\Settings\GeneralSettings;
use Closure;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;
use Tests\Unit\SocialOrderTest;

/** 引导建书的筹备阶段：逐步生成、审定并开书，模型响应全部隔离。 */
class NovelPreparationTest extends TestCase
{
    use DatabaseMigrations;

    private User $author;

    /** @var array<string, mixed> */
    private array $setting;

    /** 清除前每次请求的故障：failed 或 unknown。 */
    private ?string $fault = null;

    /** AI 修改稿的响应：收到修改前的设定，返回修改后的字段。 */
    private ?Closure $proposal = null;

    /** @var list<object> */
    private array $handledJobs = [];

    /** @return array<string, mixed> */
    protected function migrateFreshUsing(): array
    {
        return ['--path' => ['database/migrations', 'database/settings']];
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.env' => 'local', 'ai.providers.openai.key' => 'sk-isolated', 'ai.providers.openai.url' => 'https://api.openai.com/v1']);
        $settings = app(GeneralSettings::class);
        $settings->default_model = 'gpt-6.1-terra';
        $settings->save();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->author = User::factory()->create();
        $this->actingAs($this->author);
        $this->setting = B02SettingTest::setting();
        Queue::fake();
        Http::preventStrayRequests();
        Http::fake(['*' => fn (Request $request) => $this->respond($request)]);
    }

    protected function tearDown(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        DB::table('cost_logs')->update(['reserved_cost' => null, 'reserved_currency' => null]);
        DB::table('novels')->update(['budget_amount' => null, 'budget_currency' => null, 'creative_brief' => null, 'archive_history' => null, 'archived_at' => null]);
        DB::table('production_runs')->delete();
        B04ContentTest::clearFixtures();
        parent::tearDown();
    }

    private function respond(Request $request): mixed
    {
        $this->assertSame(0, DB::transactionLevel());
        $fault = $this->fault;
        if ($fault === 'unknown') {
            throw new ConnectionException('隔离结果未知');
        }
        if ($fault === 'failed') {
            return Http::response(['error' => ['message' => '隔离失败']], 400);
        }
        $parameters = CostLog::latest('id')->firstOrFail()->request_parameters;
        $data = match ($parameters['schema_version']) {
            'b02-setting-v1' => $this->setting,
            SettingRevisionService::VERSION => ['setting' => ($this->proposal)(SettingRevision::latest('id')->firstOrFail()->base_setting), 'summary' => '按意见改了一处。'],
            MasterOutline::VERSION => B03OutlineTest::masterOutline($parameters['total']),
            MasterOutline::DETAIL_VERSION => B03OutlineTest::volumeDetail($parameters['volume']['start'], $parameters['volume']['end']),
            StorySummaries::VERSION => ['summary' => '主角找到原档。', 'ending_state' => '拿到新线索', 'carry_over' => ['篡改者还没露面']],
            'b03-outline-v1' => B03OutlineTest::batch($parameters['range']['start'], $parameters['range']['end'], $parameters['range']['total']),
            default => match ($parameters['purpose'] ?? null) {
                null => null,
                'ledger' => ['open_items' => []],
                'review' => ['review' => ['verdict' => 'pass', 'summary' => '隔离评审通过', 'evidence_ids' => ['p1'], 'findings' => []]],
                default => ['events' => [['key' => 'event-1', 'event_type' => 'observation', 'narrative_order' => 1,
                    'actor_ref' => array_key_first(ChapterSubmissionRun::findOrFail($parameters['submission_run_id'])->snapshot['entity_catalog']), 'target_refs' => [], 'time_scope' => 'present',
                    'fact_category' => 'objective_confirmed', 'summary' => '隔离观察', 'evidence_ids' => ['p1'], 'state_changes' => []]]],
            },
        };
        if ($data === null) {
            $response = B04ContentTest::validResponse($request);
            if (($parameters['step'] ?? null) === 'fine') {
                $fine = B04ContentTest::fine();
                $fine['scenes'][0]['action'] = '读取来信并当场核对可验证信息，确认守夜没有外人闯入';
                $ids = array_column(self::requestPayload($request)['progression_points'], 'id');
                foreach ($fine['scenes'] as &$scene) {
                    $scene['point_ids'] = $ids;
                }
                unset($scene);
                $fine['hook_transition']['point_ids'] = $ids;
                $response['output'][0]['content'][0]['text'] = PlanningJson::encode($fine);
            }

            return Http::response($response);
        }

        return Http::response([...B02SettingTest::response(PlanningJson::encode($data)), 'model' => $request['model'].'-2025-04-14']);
    }

    private function runQueuedJobs(): void
    {
        for ($round = 0; $round < 80; $round++) {
            $ran = false;
            foreach (Queue::pushedJobs() as $entries) {
                foreach ($entries as $entry) {
                    if (! in_array($entry['job'], $this->handledJobs, true)) {
                        $this->handledJobs[] = $entry['job'];
                        app()->call([$entry['job'], 'handle']);
                        $ran = true;
                    }
                }
            }
            if (! $ran) {
                return;
            }
        }
    }

    private function service(): NovelPreparationService
    {
        return app(NovelPreparationService::class);
    }

    private function begin(int $chapters = 10): Novel
    {
        $input = [...B02SettingTest::input(), 'target_chapters' => $chapters, 'chapter_length_policy' => ['min_characters' => 20, 'max_characters' => 300]];

        return $this->service()->begin($input, $this->author, ['answers' => ['title' => $input['title'], 'guide' => ['mode' => GuidedPremise::PASTE, 'pasted' => $input['premise_raw']]], 'composed_premise' => $input['premise_raw']])->novel;
    }

    private function reviewed(int $chapters = 10): Novel
    {
        $novel = $this->begin($chapters);
        $this->runQueuedJobs();
        $this->service()->saveAnswers($novel->refresh(), ['来信不能改变已经发生的过去。']);

        return $novel->refresh();
    }

    private function ready(int $chapters = 10): Novel
    {
        $novel = $this->reviewed($chapters);
        $this->service()->lock($novel, $this->author);
        $this->runQueuedJobs();
        $this->service()->startChapters($novel->refresh(), $this->author);
        $this->runQueuedJobs();

        return $novel->refresh();
    }

    private function page(Novel $novel): Testable
    {
        return Livewire::test(PrepareNovel::class, ['record' => $novel->id]);
    }

    public function test_author_walks_from_setting_to_first_chapter_candidate(): void
    {
        $novel = $this->begin(20);
        $url = NovelResource::getUrl('prepare', ['record' => $novel]);
        $this->get($url)->assertOk()->assertSee('已排队，等待后台开始');
        $page = $this->page($novel)->assertSet('step', 'generate')->assertSeeHtml('wire:poll.5s="refreshProgress"')
            ->call('goTo', 'launch')->assertSet('step', 'generate')->assertNotified('还不能离开这一步');

        $this->runQueuedJobs();
        $page->call('refreshProgress')->assertSet('step', 'questions')->assertSee('来信是否能改变已经发生的过去？')
            ->call('goTo', 'setting')->assertHasFormErrors(['answers.0' => 'required'])->assertSet('step', 'questions')
            ->set('data.answers.0', '来信不能改变已经发生的过去。')
            ->call('goTo', 'setting')->assertSet('step', 'setting')->assertSet('part', 'world')
            ->set('data.setting.world.era', '')->call('goToPart', 'characters')->assertHasFormErrors(['setting.world.era'])->assertSet('part', 'world')
            ->set('data.setting.world.era', '作者改过的时代')->call('goToPart', 'characters')->assertSet('part', 'characters')->assertSee('林澈');

        // 离开再回来，停在同一段，前面的修改还在。
        $page = $this->page($novel)->assertSet('step', 'setting')->assertSet('part', 'characters')
            ->callAction('retargetProfile', ['style_preset' => 'colloquial'])->assertNotified('题材与文风已更新')
            ->call('goToPart', 'goals')->set('data.setting.core_conflict', '作者改过的核心矛盾。')
            ->call('goToPart', 'tone')->assertSee('下一步将锁定设定')
            ->set('data.setting.tone.pacing', '作者改过的节奏');
        $this->assertSame('colloquial', $novel->refresh()->story_profile['style']['key']);
        $page->callAction('lock')->assertHasActionErrors(['accept']);
        $this->assertSame(0, $novel->settingConfirmations()->count());
        Queue::assertNotPushed(RunOutlineBatchJob::class);
        $page->setActionData(['accept' => true])->callMountedAction()->assertHasNoActionErrors()->assertSet('step', 'master')->assertSet('phase', 'running');
        $confirmation = $novel->settingConfirmations()->sole();
        $this->assertSame(['作者改过的时代', '作者改过的核心矛盾。', '作者改过的节奏'], [$confirmation->setting['world']['era'], $confirmation->setting['core_conflict'], $confirmation->setting['tone']['pacing']]);
        $this->assertSame('来信不能改变已经发生的过去。', $confirmation->decisions[0]['answer']);
        $this->assertThrows(fn () => $this->service()->savePart($novel->refresh(), 'tone', []), ValidationException::class);

        $this->runQueuedJobs();
        $page->call('refreshProgress')->assertSet('step', 'master')->assertSet('phase', 'done')->assertSee('主角成长线');
        $page->call('save')->assertNotified('已保存');
        $this->assertSame(1, StoryStructureVersion::count());
        $page->set('data.volumes.0.end', 20)->call('save')->assertHasErrors('data.volumes.0.end');
        $page->set('data.volumes.0.end', 7)->set('data.volumes.0.goal', '作者改过的本卷目标')
            ->callAction('startChapters', ['accept' => true])->assertHasNoActionErrors()->assertSet('step', 'chapters');
        $volumes = $this->service()->structure($novel)->structure;
        $this->assertSame([7, 8, 7], [$volumes[0]['end'], $volumes[1]['start'], $volumes[0]['arcs'][0]['end']]);
        $this->assertSame('作者改过的本卷目标', $volumes[0]['goal']);

        $this->runQueuedJobs();
        $page->call('refreshProgress')->assertSet('step', 'chapters')->assertSet('phase', 'done');
        $first = $this->service()->plan($novel)->chapters()->where('chapter_number', 1)->sole();
        $revise = TestAction::make('reviseChapter')->arguments(['id' => $first->id]);
        $page->callAction($revise)->assertNotified('修订没有保存');
        $page->setActionData(['hook' => '作者改过的钩子'])->callMountedAction()->assertNotified('第1章章纲已修订')->assertSee('作者改过的钩子')->assertSee('已修订');
        $this->assertSame($first->progression_points, OutlineChapterRevision::sole()->progression_points);

        // 回看已锁定内容不改变进度。
        $page->call('goTo', 'launch')->assertSee('其中修订了1章')->assertSee('已花费')
            ->call('goTo', 'setting')->assertSee('已锁定的设定')
            ->call('goTo', 'questions')->assertSee('已锁定的回答')
            ->call('goTo', 'master')->assertSee('作者改过的本卷目标')
            ->call('goTo', 'generate')->assertSee('设定已生成')
            ->call('backToCurrent')->assertSet('step', 'launch');

        $page->set('data.review_strictness', ReviewStrictness::Standard->value)->call('launch')->assertHasFormErrors(['accept']);
        $this->assertSame(0, ChapterGenerationRun::count());
        $this->page($novel)->assertSet('data.review_strictness', 'standard')->set('data.accept', true)->call('launch')
            ->assertRedirect(NovelResource::getUrl('content', ['record' => $novel]));
        $novel->refresh();
        $this->assertFalse($novel->isPreparing());
        $this->assertNotNull($novel->preparation->launched_at);
        $this->assertSame(ReviewStrictness::Standard, $novel->review_strictness);
        $this->assertSame('作者改过的钩子', ChapterGenerationRun::sole()->snapshot['source_chapter']['hook']);
        $this->runQueuedJobs();
        $this->assertSame('awaiting_review', ChapterGenerationRun::sole()->stop_reason);
        $this->get($url)->assertRedirect(NovelResource::getUrl('view', ['record' => $novel]));
    }

    public function test_automatic_launch_commits_the_authorized_chapters_from_the_first(): void
    {
        $novel = $this->ready();
        $page = $this->page($novel)->call('goTo', 'launch')->set('data.mode', 'automatic')->set('data.accept', true)
            ->set('data.count', 11)->call('launch')->assertHasFormErrors(['count']);
        $page->set('data.count', 2)->assertSet('data.accept', false)->set('data.accept', true)->call('launch')->assertRedirect(NovelResource::getUrl('run', ['record' => $novel]));
        $run = ProductionRun::sole();
        $this->assertSame([1, 2, 'content'], [$run->start_chapter, $run->chapter_limit, $run->step]);
        $this->assertThrows(fn () => $this->service()->launch($novel, $this->author, 'automatic', 2, 'loose'), ValidationException::class);
        $this->runQueuedJobs();
        $this->assertSame('completed', $run->refresh()->status, (string) $run->error);
        $this->assertSame(2, $novel->refresh()->chapters_done);
        $this->assertSame(1, $novel->settingConfirmations()->count());
    }

    public function test_failed_and_unknown_generation_can_be_resumed(): void
    {
        $novel = $this->begin();
        $this->fault = 'failed';
        $this->runQueuedJobs();
        $this->fault = null;
        $page = $this->page($novel)->assertSee('设定生成失败')->assertSee('重新生成设定')
            ->callAction('resume', ['accept' => true])->assertSet('phase', 'running');
        Queue::assertPushed(RunSettingJob::class, 2);
        $this->runQueuedJobs();
        $this->service()->saveAnswers($novel->refresh(), ['不能。']);
        $this->service()->lock($novel->refresh(), $this->author);
        $this->fault = 'unknown';
        $this->runQueuedJobs();
        $this->fault = null;
        $unknown = CostLog::where('status', 'unknown')->sole()->id;
        $this->assertThrows(fn () => $this->service()->resume($novel->refresh(), $this->author), ValidationException::class);
        $page = $this->page($novel)->assertSet('step', 'master')->assertSee('「继续生成」')->assertDontSee('继续大纲')
            ->callAction('resume', ['accept' => true])->assertHasActionErrors(['confirm_unknown'])
            ->setActionData(['accept' => true, 'confirm_unknown' => true])->callMountedAction()->assertHasNoActionErrors();
        $this->runQueuedJobs();
        $this->page($novel)->callAction('startChapters', ['accept' => true])->assertHasActionErrors(['confirm_unknown'])
            ->setActionData(['accept' => true, 'confirm_unknown' => true])->callMountedAction()->assertHasNoActionErrors();
        $this->runQueuedJobs();
        $this->page($novel)->call('goTo', 'launch')->set('data.mode', 'automatic')->set('data.accept', true)
            ->call('launch')->assertHasFormErrors(['confirm_unknown'])
            ->set('data.confirm_unknown', true)->call('launch')->assertHasNoFormErrors();
        $run = ProductionRun::sole();
        $this->assertSame([$unknown], $run->acknowledgedUnknownLogIds());
        $this->runQueuedJobs();
        $this->assertSame('completed', $run->refresh()->status, (string) $run->error);
    }

    public function test_extended_setting_survives_every_part(): void
    {
        $this->setting['open_questions'][] = ['question' => '师父是否还活着？', 'impact' => '影响结局', 'blocking' => false];
        $this->setting['characters'][0] += ['tier' => 'protagonist', 'desire' => '保住灯塔', 'fear' => '被遗忘', 'flaw' => '多疑', 'secret' => '暂无',
            'relation_to_protagonist' => '本人', 'arc' => '从怕事到担当', 'quirks' => ['摸钥匙'], 'voice_samples' => ['灯不能灭。']];
        $this->setting += ['opening_brief' => ['premise_hook' => '林澈重生回到灯塔失火前一年', 'items' => [
            ['topic' => '前世的结局', 'content' => '被当成纵火者', 'technique' => '回忆', 'chapter' => 1],
            ['topic' => '重生的时间点', 'content' => '冬至', 'technique' => '内心独白', 'chapter' => 1],
            ['topic' => '这一世的打算', 'content' => '找出纵火者', 'technique' => '对话', 'chapter' => 2],
        ]], 'protagonist_situation' => '灯塔见习守塔人', 'goal_ladder' => [['goal' => '保住灯塔', 'done_when' => '无人伤亡', 'tradeoff' => '得罪工头'], ['goal' => '找出纵火者', 'done_when' => '当众揭穿', 'tradeoff' => '离开港口']],
            'social_order' => SocialOrderTest::order(),
            'protagonist_advantages' => array_map(fn (string $edge): array => ['edge' => $edge, 'enables' => '提前把灯油款押给船主', 'cost' => '记忆差一个月，押金可能打水漂'], ['冬至前灯油要涨价，港务处会裁临时工', '供销社下月停卖白糖，黑市会缺货', '卤味方子用桂皮和老抽，这个镇还没人这么卤'])];
        $novel = $this->begin();
        $this->runQueuedJobs();
        $this->assertSame('done', $this->service()->progress($novel->refresh())['state'], $this->service()->progress($novel)['detail']);
        $before = $this->service()->review($novel->refresh())['setting'];
        $this->assertArrayHasKey('social_order', $before);
        $page = $this->page($novel)->set('data.answers.0', '不能。')->call('goTo', 'setting')->assertHasNoFormErrors()->assertSee('社会秩序');
        foreach (['characters', 'goals', 'tone', 'world'] as $part) {
            $page->call('goToPart', $part)->assertHasNoFormErrors()->assertSet('part', $part);
        }
        $this->assertSame(PlanningJson::hash($before), PlanningJson::hash($this->service()->review($novel->refresh())['setting']));

        $this->proposal = function (array $setting): array {
            $setting['social_order']['institutions'][0]['can'] = 'AI 改过的职权';
            $setting['protagonist_advantages'][0]['cost'] = 'AI 改过的代价';
            $setting['characters'][0]['tier'] = 'core';
            unset($setting['open_questions']);

            return $setting;
        };
        $page->callAction('reviseSetting', ['feedback' => '调整职权', 'accept' => true])->assertHasNoActionErrors();
        $this->runQueuedJobs();
        $log = CostLog::where('prompt_version', SettingRevisionService::VERSION)->sole();
        $this->assertArrayNotHasKey('_schema_validation', $log->raw_response);
        $page->call('refreshProgress')->assertSee('社会秩序 / 机构与身份 / 1 / 管得了什么')->assertSee('主角优势 / 1 / 代价')->assertSee('核心配角')
            ->call('adoptRevision')->call('goToPart', 'characters')->assertHasNoFormErrors()->call('goToPart', 'goals')->assertHasNoFormErrors();
        $this->assertNotNull(app(SettingRevisionService::class)->undoable($novel->refresh()));
    }

    public function test_setting_without_questions_opens_review_and_lock_needs_answers(): void
    {
        $novel = $this->begin();
        $this->runQueuedJobs();
        $this->assertThrows(fn () => $this->service()->lock($novel->refresh(), $this->author), ValidationException::class);
        $this->page($novel)->call('goTo', 'generate')->assertSet('step', 'generate')->call('backToCurrent')->assertSet('step', 'questions');

        $this->setting['open_questions'] = [];
        $other = $this->begin();
        $this->runQueuedJobs();
        $this->page($other)->assertSet('step', 'setting')->call('goTo', 'questions')->assertSee('没有待确认问题')->call('goTo', 'setting')->assertSet('step', 'setting');
    }

    public function test_restart_returns_a_draft_and_archives_the_old_preparation(): void
    {
        $novel = $this->begin();
        $this->page($novel)->callAction('restart')->assertNotified('还不能另起一份');
        $this->runQueuedJobs();
        $page = $this->page($novel)->callAction('restart');
        $draft = NovelDraft::sole();
        $page->assertRedirect(NovelResource::getUrl('guide', ['draft' => $draft->id]));
        $this->assertNotNull($novel->refresh()->archived_at);
        $this->assertSame(1, CostLog::where('novel_id', $novel->id)->count());
        Livewire::withQueryParams(['draft' => $draft->id])->test(GuidedCreateNovel::class)
            ->assertSet('data.premise_raw', $novel->premise_raw)->assertSet('data.target_chapters', 10)
            ->set('data.target_chapters', 30)->set('data.accept_setting_request', true)->call('create')->assertHasNoFormErrors();
        $this->assertSame(30, Novel::latest('id')->firstOrFail()->target_chapters);
    }

    public function test_shelf_and_workbench_lead_back_to_preparation_only_for_preparing_books(): void
    {
        $novel = $this->reviewed();
        $plain = app(CreateNovelService::class)->createAndStart([...B02SettingTest::input(), 'title' => '普通的书'])->novel;
        $this->runQueuedJobs();
        $url = NovelResource::getUrl('prepare', ['record' => $novel]);

        Livewire::test(ListNovels::class)->assertSee('筹备中')
            ->assertActionHasUrl(TestAction::make('resumePreparation')->table($novel), $url)
            ->assertActionHidden(TestAction::make('resumePreparation')->table($plain))
            ->assertActionVisible(TestAction::make('view')->table($plain))
            ->assertActionVisible(TestAction::make('copyInput')->table($novel));
        Livewire::test(ProductionOverview::class)->assertActionHasUrl(TestAction::make('open')->table($novel), $url);
        Livewire::test(ViewNovel::class, ['record' => $novel->id])->assertActionHasUrl('resumePreparation', $url)->assertActionDoesNotExist('confirmSetting');
        Livewire::test(ViewNovel::class, ['record' => $plain->id])->assertActionVisible('confirmSetting');
        Livewire::test(BlueprintVersions::class, ['record' => $novel->id])->assertActionHidden('confirm')->assertActionVisible('resumePreparation');
        Livewire::test(ViewNovelCosts::class, ['record' => $novel->id])->assertActionHasUrl('back', $url);
        Livewire::test(ViewNovelRun::class, ['record' => $novel->id])->assertActionVisible('resumePreparation');
        Livewire::test(ConfirmSettingVersion::class, ['record' => $novel->id])->assertRedirect($url);
        $this->page($plain)->assertRedirect(NovelResource::getUrl('view', ['record' => $plain]));
        $this->assertSame('等你确认设定', app(NovelProgressQuery::class)->for($plain->refresh())['headline']);
    }

    public function test_ai_revision_rounds_are_adopted_only_by_the_author(): void
    {
        $novel = $this->reviewed();
        $this->proposal = fn (array $setting): array => [...$setting, 'core_conflict' => 'AI 改过的核心矛盾。', 'tone' => [...$setting['tone'], 'pacing' => '不该生效的节奏']];
        $page = $this->page($novel)->call('goTo', 'setting')->set('data.setting.world.era', '作者手改的时代')
            ->callAction('reviseSetting', ['feedback' => '矛盾再尖锐一些', 'parts' => ['world', 'goals']])->assertHasActionErrors(['accept']);
        Queue::assertNotPushed(ReviseSettingJob::class);
        $page->setActionData(['accept' => true])->callMountedAction()->assertHasNoActionErrors()->assertSee('修改请求已排队');
        $revision = SettingRevision::sole();
        $this->assertSame('作者手改的时代', $revision->base_setting['world']['era']);
        $this->assertSame('来信不能改变已经发生的过去。', $revision->input['decisions'][0]['answer']);
        $this->assertThrows(fn () => $this->service()->lock($novel->refresh(), $this->author), ValidationException::class);
        $this->assertThrows(fn () => $this->service()->restart($novel->refresh(), $this->author), ValidationException::class);

        $this->runQueuedJobs();
        app(SettingRevisionService::class)->generate($revision->id);
        $log = CostLog::where('prompt_version', SettingRevisionService::VERSION)->sole();
        $this->assertSame(['world', 'core_conflict', 'preserved_details'], array_keys($log->request_parameters['prompt_audit']['response_schema']['properties']['setting']['properties']));
        $this->assertStringContainsString('修改意见', $log->request_parameters['prompt_audit']['system_prompt']);
        $this->assertSame('setting', NovelCostSummary::stageOf($log->prompt_version));
        $this->assertSame($this->setting['core_conflict'], $this->service()->review($novel->refresh())['setting']['core_conflict']);
        $this->assertStringContainsString('AI 修改稿', app(NovelProgressQuery::class)->for($novel)['headline']);

        $page->call('refreshProgress')->assertSee('AI 修改稿已生成')->assertSee('AI 改过的核心矛盾。')->assertDontSee('不该生效的节奏');
        $this->page($novel)->call('goTo', 'setting')->assertSee('AI 修改稿已生成')->call('adoptRevision')->assertNotified('已采纳修改稿')->assertSee('撤销上次采纳');
        $page->call('adoptRevision')->assertNotified('没有采纳');
        $this->assertSame('AI 改过的核心矛盾。', $this->service()->review($novel->refresh())['setting']['core_conflict']);

        // 第二轮在采纳后的设定上继续改，放弃后不影响第一轮。
        $this->proposal = fn (array $setting): array => [...$setting, 'tone' => [...$setting['tone'], 'pacing' => '第二轮节奏']];
        $page->callAction('reviseSetting', ['feedback' => '节奏快一点', 'accept' => true])->assertHasNoActionErrors();
        $second = SettingRevision::latest('id')->firstOrFail();
        $this->assertSame(['矛盾再尖锐一些'], $second->input['adopted_feedback']);
        $this->assertSame('AI 改过的核心矛盾。', $second->base_setting['core_conflict']);
        $this->runQueuedJobs();
        $page->call('refreshProgress')->callAction('discardRevision')->assertNotified('已放弃修改稿')->assertSee('修改记录（2）');
        $page->callAction('undoRevision')->assertNotified('已撤销上次采纳');
        $this->assertSame($this->setting['core_conflict'], $this->service()->review($novel->refresh())['setting']['core_conflict']);

        $page->callAction('reviseSetting', ['feedback' => '节奏再快一点', 'accept' => true]);
        $this->runQueuedJobs();
        $page->call('refreshProgress')->call('adoptRevision');
        $this->service()->lock($novel->refresh(), $this->author);
        $this->assertSame('第二轮节奏', $novel->settingConfirmations()->sole()->setting['tone']['pacing']);
        $this->assertThrows(fn () => app(SettingRevisionService::class)->start($novel->refresh(), $this->author, '再改', ['tone']), ValidationException::class);
    }

    public function test_ai_revision_failures_keep_the_setting_and_can_be_retried(): void
    {
        $novel = $this->reviewed();
        $revisions = app(SettingRevisionService::class);
        $page = $this->page($novel)->call('goTo', 'setting')->callAction('reviseSetting', ['feedback' => '改一下', 'accept' => true])
            ->call('cancelRevision')->assertNotified('已取消，请求没有发出');
        $this->runQueuedJobs();
        $this->assertSame(0, CostLog::where('prompt_version', SettingRevisionService::VERSION)->count());

        $this->proposal = fn (array $setting): array => $setting;
        $revisions->start($novel, $this->author, '改一下', ['tone']);
        $this->runQueuedJobs();
        $this->page($novel)->assertSee('AI 这次没有改动设定');

        $this->proposal = fn (array $setting): array => ['tone' => ['pov' => '']];
        $revisions->start($novel, $this->author, '改一下', ['tone']);
        $this->runQueuedJobs();
        $this->page($novel)->assertSee('修改稿没有生成')->assertSee('不符合设定要求');

        $this->fault = 'unknown';
        $revisions->start($novel, $this->author, '改一下', ['tone']);
        $this->runQueuedJobs();
        $this->fault = null;
        $this->assertThrows(fn () => $revisions->start($novel, $this->author, '改一下', ['tone']), ValidationException::class);
        $this->page($novel)->callAction('reviseSetting', ['accept' => true])->assertHasActionErrors(['confirm_unknown'])
            ->setActionData(['accept' => true, 'confirm_unknown' => true])->callMountedAction()->assertHasNoActionErrors();

        // 后台进程中途消失：留下的在途请求记为未知，不挡住之后的流程。
        $stale = $revisions->latest($novel);
        $stale->update(['status' => 'running', 'started_at' => now()]);
        $log = CostLog::factory()->create(['novel_id' => $novel->id, 'prompt_version' => SettingRevisionService::VERSION, 'status' => 'pending', 'started_at' => now()]);
        $this->travel(10)->minutes();
        $this->assertSame('failed', $revisions->latest($novel)->status);
        $this->assertSame('unknown', $log->refresh()->status);
        $this->assertFalse($this->service()->isBusy($novel->refresh()));
        $this->assertEquals($this->setting['tone'], $this->service()->review($novel)['setting']['tone']);
    }

    public function test_ai_revision_works_with_deepseek_and_grok(): void
    {
        config(['ai.providers.deepseek.key' => 'sk-deepseek-test-secret', 'ai.providers.deepseek.url' => 'https://api.deepseek.com/v1',
            'ai.providers.xai.key' => 'xai-grok-test-secret', 'ai.providers.xai.url' => 'https://api.x.ai/v1', 'ai.providers.xai.driver' => 'xai']);
        $novel = $this->reviewed();
        $revisions = app(SettingRevisionService::class);
        foreach (['deepseek' => 'deepseek-flash', 'xai' => 'grok-4.7'] as $provider => $model) {
            $novel->update(['generation_config' => StageModels::store($novel->generation_config, ['setting' => $model])]);
            $this->proposal = fn (array $setting): array => ['tone' => [...$setting['tone'], 'pacing' => $provider.' 的节奏']];
            $revisions->start($novel, $this->author, '换个节奏', ['tone']);
            $this->runQueuedJobs();
            $revision = $revisions->latest($novel);
            $this->assertSame('ready', $revision->status, (string) $revision->error);
            $log = CostLog::findOrFail($revision->cost_log_id);
            $this->assertSame($provider, $log->requested_provider);
            $revisions->adopt($novel, $revision->id);
        }
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'api.deepseek.com') && str_contains(json_encode($request->data(), JSON_UNESCAPED_UNICODE), '你是中文小说设定编辑'));
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'api.x.ai') && str_contains(json_encode($request->data(), JSON_UNESCAPED_UNICODE), '你是中文小说设定编辑'));
    }

    public function test_another_account_cannot_launch(): void
    {
        $novel = $this->ready();
        $this->actingAs(User::factory()->create());
        $this->page($novel)->call('goTo', 'launch')->assertSee('打开工作台')->set('data.accept', true)->call('launch')->assertNotified('没有开书');
        $this->assertSame(0, ChapterGenerationRun::count());
        $this->assertTrue($novel->refresh()->isPreparing());
    }
}
