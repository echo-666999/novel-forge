<?php

namespace Tests\Feature;

use App\Enums\GenerationMode;
use App\Filament\Pages\ProductionOverview;
use App\Filament\Resources\Novels\NovelResource;
use App\Filament\Resources\Novels\Pages\GuidedCreateNovel;
use App\Filament\Resources\Novels\Pages\ListNovels;
use App\Jobs\RunSettingJob;
use App\Models\CostLog;
use App\Models\Novel;
use App\Models\NovelDraft;
use App\Models\ProductionRun;
use App\Models\User;
use App\Services\Ai\PremiseAssistant;
use App\Services\Pipeline\GuidedPremise;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/** 引导建书：分步填写、草稿续填、预览创意、助手接入，确认后沿用原有建书流程并进入筹备。 */
class GuidedNovelCreationTest extends TestCase
{
    use DatabaseMigrations;

    private User $author;

    /** @return array<string, mixed> */
    protected function migrateFreshUsing(): array
    {
        return ['--path' => ['database/migrations', 'database/settings']];
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.env' => 'local']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->author = User::factory()->create();
        $this->actingAs($this->author);
        Queue::fake();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Http::assertNothingSent();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        DB::table('novels')->update(['generation_mode' => 'simulation', 'creative_brief' => null]);
        DB::table('production_runs')->delete();
        parent::tearDown();
    }

    private function started(): Testable
    {
        return Livewire::test(GuidedCreateNovel::class)
            ->set('data.title', '归舟录')
            ->set('data.guide.idea', '守灯人每晚收到未来的来信。');
    }

    public function test_create_entries_open_the_guide_and_keep_quick_create(): void
    {
        foreach ([ListNovels::class, ProductionOverview::class] as $page) {
            Livewire::test($page)->assertActionHasUrl('create', NovelResource::getUrl('guide'))
                ->assertActionHasUrl('quickCreate', NovelResource::getUrl('create'));
        }
        $this->get('/admin/novels/guide')->assertOk()->assertSee('引导建书')->assertSee('主角与开篇');
        $this->assertSame(0, NovelDraft::query()->count());
    }

    public function test_first_step_requires_title_and_idea(): void
    {
        Livewire::test(GuidedCreateNovel::class)->goToNextWizardStep()
            ->assertHasFormErrors(['title' => 'required', 'guide.idea' => 'required'])
            ->assertSet('step', 'idea')
            ->call('create')->assertNotified('还有内容需要补全');
        $this->assertSame(0, NovelDraft::query()->count());
    }

    public function test_answers_become_the_premise_and_creation_removes_the_draft(): void
    {
        $page = $this->started()->goToNextWizardStep()->assertHasNoFormErrors()->assertSet('step', 'opening')
            ->set('data.guide.protagonist', '阿禾，二十岁的守灯人。')
            ->set('data.guide.characters', "老周，师父\n小满，妹妹")
            ->set('data.creative_brief.ending_preference', '开放式结局')
            ->set('data.target_chapters', 12);
        for ($i = 0; $i < 5; $i++) {
            $page->goToNextWizardStep()->assertHasNoFormErrors();
        }
        $expected = "【故事想法】\n守灯人每晚收到未来的来信。\n\n【主角】\n阿禾，二十岁的守灯人。\n\n【关键人物】\n老周，师父\n小满，妹妹";
        $page->assertSet('step', 'launch')->assertSet('data.premise_raw', $expected)->assertSee('交给 AI 起草：开篇处境');
        $this->assertSame(0, Novel::query()->count());
        $this->assertSame(0, CostLog::query()->count());
        Queue::assertNothingPushed();

        $page->call('create')->assertHasFormErrors(['accept_setting_request']);
        $this->assertSame(0, Novel::query()->count());
        $page->set('data.accept_setting_request', true)->call('create')->assertHasNoFormErrors()->assertNotified('已开始生成设定');
        $novel = Novel::query()->sole();
        $page->assertRedirect(NovelResource::getUrl('prepare', ['record' => $novel]));
        $this->assertTrue($novel->isPreparing());
        $this->assertSame($this->author->id, $novel->preparation->user_id);
        $this->assertSame('阿禾，二十岁的守灯人。', $novel->preparation->draft['answers']['guide']['protagonist']);
        $this->assertSame($expected, $novel->preparation->draft['composed_premise']);
        $this->assertSame($expected, $novel->premise_raw);
        $this->assertSame(['ending_preference' => '开放式结局'], $novel->creative_brief);
        $this->assertSame(12, $novel->target_chapters);
        $this->assertSame(GenerationMode::SettingReal, $novel->generation_mode);
        $this->assertSame(0, NovelDraft::query()->count());
        Queue::assertPushed(RunSettingJob::class, 1);
    }

    public function test_draft_resumes_at_saved_step_with_defaults_kept(): void
    {
        $this->started()->goToNextWizardStep()->set('data.guide.pressure', '灯油只够三天。')->set('data.style_intensity', 2);
        $draft = NovelDraft::query()->sole();
        $this->assertSame('opening', $draft->step);
        $this->assertSame('归舟录', $draft->title);

        $page = Livewire::withQueryParams(['draft' => $draft->id])->test(GuidedCreateNovel::class)
            ->assertSet('step', 'opening')->assertSet('data.guide.pressure', '灯油只够三天。')
            ->assertSet('data.budget_currency', 'CNY');
        $this->assertSame(2, $page->instance()->getStartStep());
        $this->get('/admin/novels/guide?draft='.$draft->id)->assertOk()->assertSee('startStep: 2', false);
        $page->goToWizardStep(3)->assertSet('step', 'conflict');
        $this->assertSame('conflict', $draft->refresh()->step);
        $this->assertSame(1, NovelDraft::query()->count());
    }

    public function test_drafts_are_private_and_can_be_deleted_from_the_shelf(): void
    {
        $other = NovelDraft::factory()->create(['title' => '别人的草稿']);
        Livewire::test(ListNovels::class)->assertActionHidden('resumeDraft')->call('deleteDraft', $other->id);
        $this->assertModelExists($other);
        $this->get('/admin/novels/guide?draft='.$other->id)->assertNotFound();

        $mine = NovelDraft::factory()->for($this->author, 'user')->create();
        Livewire::test(ListNovels::class)->mountAction('resumeDraft')
            ->assertMountedActionModalSee(['归舟录', '停在「故事想法」'])
            ->assertMountedActionModalDontSee('别人的草稿')
            ->call('deleteDraft', $mine->id)->assertNotified('草稿已删除');
        $this->assertModelMissing($mine);
    }

    public function test_edited_preview_survives_later_answer_changes(): void
    {
        $page = $this->started()->set('data.premise_raw', '我自己改写的一版。')->set('data.guide.desire', '找到师父。')
            ->assertSet('data.premise_raw', '我自己改写的一版。')->assertSee('前面的填写改过了');
        $page->callAction(TestAction::make('recomposePremise')->schemaComponent(true))
            ->assertSet('data.premise_raw', "【故事想法】\n守灯人每晚收到未来的来信。\n\n【主角的目标】\n找到师父。");
    }

    public function test_pasted_premise_skips_split_steps_and_is_saved_verbatim(): void
    {
        $premise = "  守灯人每晚收到未来的来信。\n她必须找到师父。";
        $page = Livewire::test(GuidedCreateNovel::class)->set('data.title', '归舟录')
            ->set('data.guide.mode', GuidedPremise::PASTE)->set('data.guide.pasted', $premise)
            ->goToNextWizardStep()->assertHasNoFormErrors()->assertSet('step', 'readers');
        $page->set('data.accept_setting_request', true)->call('create')->assertHasNoFormErrors();
        $this->assertSame($premise, Novel::query()->sole()->premise_raw);
    }

    public function test_advantage_question_only_for_rebirth_or_transmigration(): void
    {
        $page = $this->started()->assertFormFieldHidden('guide.advantage');
        $page->set('data.story_elements', ['rebirth'])->assertFormFieldVisible('guide.advantage')
            ->set('data.guide.advantage', '记得三年后粮价大涨。');
        $this->assertStringContainsString('【主角优势】', $page->get('data.premise_raw'));
        $page->set('data.story_elements', [])->assertFormFieldHidden('guide.advantage');
        $this->assertStringNotContainsString('【主角优势】', $page->get('data.premise_raw'));
    }

    public function test_assistant_receives_answers_and_writes_back_to_preview(): void
    {
        $page = $this->started()->assertActionVisible(TestAction::make('openAssistant_idea')->schemaComponent(true))->call('openPremiseAssistant');
        $owner = NovelDraft::query()->sole()->client_key;
        $page->assertDispatched('open-premise-assistant', content: '守灯人每晚收到未来的来信。', owner: $owner)
            ->assertNotDispatched('open-modal');

        session(['premise-assistant.'.$this->author->id => [['role' => 'user', 'text' => '上一本书']]]);
        $assistant = Livewire::test('production-assistant')->dispatch('open-premise-assistant', content: '守灯人', owner: $owner)
            ->assertSet('mode', 'premise')->assertSet('draft', '守灯人')->assertSet('messages', [])
            ->assertDispatched('open-modal', id: 'production-assistant');
        $turns = [['role' => 'user', 'text' => '守灯人'], ['role' => 'assistant', 'text' => "【原始创意】\n整理后的创意。\n【原始创意结束】"]];
        $assistant->set('messages', $turns)->set('draft', '')->dispatch('open-premise-assistant', content: '守灯人', owner: $owner)
            ->assertSet('messages', $turns)->assertSet('draft', '');
        $this->assertSame(0, CostLog::query()->count());

        session([PremiseAssistant::draftSessionKey() => '整理后的创意。']);
        $page->dispatch('premise-draft-accepted', premise: '整理后的创意。')->assertSet('data.premise_raw', '整理后的创意。');
        $this->assertNull(PremiseAssistant::storedDraft());
        $page->set('data.accept_setting_request', true)->call('create')->assertHasNoFormErrors();
        $this->assertSame('整理后的创意。', Novel::query()->sole()->premise_raw);
    }

    public function test_stored_assistant_draft_prefills_paste_mode(): void
    {
        session([PremiseAssistant::draftSessionKey() => '助手整理稿。']);
        Livewire::test(GuidedCreateNovel::class)->assertSet('data.guide.mode', GuidedPremise::PASTE)
            ->assertSet('data.guide.pasted', '助手整理稿。')->assertSet('data.premise_raw', '助手整理稿。');
    }

    /** 旧草稿里的自动生产方式不再直接启动；没确认时保留草稿。 */
    public function test_production_mode_waits_for_launch_and_unconfirmed_keeps_draft(): void
    {
        $draft = NovelDraft::factory()->for($this->author, 'user')->create(['answers' => ['title' => '归舟录', 'guide' => ['mode' => 'guided', 'idea' => '守灯人。'], 'production_mode' => 'auto_first']]);
        $page = Livewire::withQueryParams(['draft' => $draft->id])->test(GuidedCreateNovel::class)
            ->assertFormFieldDoesNotExist('production_mode')->assertFormFieldDoesNotExist('review_strictness')
            ->assertSee('本次生成')->assertDontSee('生产安排')
            ->call('create')->assertHasFormErrors(['accept_setting_request']);
        $this->assertSame(1, NovelDraft::query()->count());
        $page->set('data.accept_setting_request', true)->call('create')->assertHasNoFormErrors();
        $this->assertSame(0, ProductionRun::query()->count());
        $this->assertSame(0, NovelDraft::query()->count());
    }

    /** 另一个保存请求先建好草稿时，这一页沿用同一份。 */
    public function test_concurrent_first_saves_share_one_draft(): void
    {
        $page = Livewire::test(GuidedCreateNovel::class);
        $key = $page->get('assistantKey');
        $draft = NovelDraft::factory()->create(['user_id' => $this->author->id, 'client_key' => $key]);
        $page->set('data.title', '同一份草稿')->assertSet('draftId', $draft->id);
        $this->assertSame('同一份草稿', NovelDraft::query()->sole()->title);
        Livewire::withQueryParams(['draft' => $draft->id])->test(GuidedCreateNovel::class)->assertSet('assistantKey', $key);

        Livewire::test('production-assistant')->call('switchMode', 'premise')->set('draft', '守灯人')->call('ask', '/admin/novels/guide?draft='.$draft->id);
        $this->assertSame($key, session(PremiseAssistant::ownerSessionKey()));
    }

    public function test_same_draft_cannot_create_twice(): void
    {
        $first = $this->started();
        $second = Livewire::withQueryParams(['draft' => NovelDraft::query()->sole()->id])->test(GuidedCreateNovel::class);
        $first->set('data.accept_setting_request', true)->call('create')->assertHasNoFormErrors();
        $second->set('data.accept_setting_request', true)->call('create')->assertNotified('小说未创建');
        $this->assertSame(1, Novel::query()->count());
    }
}
