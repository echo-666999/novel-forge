<?php

namespace Tests\Feature;

use App\Filament\Resources\Novels\Pages\GuidedCreateNovel;
use App\Models\CostLog;
use App\Models\NovelDraft;
use App\Models\User;
use App\Services\Ai\GuidedFieldDraft;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** 引导建书里按已填内容起草一个输入框，并写回这一项。 */
class GuidedFieldDraftTest extends TestCase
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
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Http::assertNothingSent();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        parent::tearDown();
    }

    public function test_generate_fills_only_the_chosen_field_and_saves_the_draft(): void
    {
        $page = Livewire::test(GuidedCreateNovel::class)
            ->set('data.title', '归舟录')
            ->set('data.guide.idea', '守灯人每晚收到未来的来信。')
            ->set('data.guide.situation', '守着一座旧灯塔。')
            ->assertActionVisible(TestAction::make('generateField_protagonist')->schemaComponent(true))
            ->callAction(TestAction::make('generateField_protagonist')->schemaComponent(true))
            ->assertNotified('已填入「主角是谁」');

        $filled = '{"ok":true,"message":"A03 Fake Provider"}';
        $page->assertSet('data.guide.protagonist', $filled)
            ->assertSet('data.guide.idea', '守灯人每晚收到未来的来信。')
            ->assertSet('data.guide.situation', '守着一座旧灯塔。');
        $this->assertStringContainsString('【主角】', (string) $page->get('data.premise_raw'));
        $this->assertSame($filled, data_get(NovelDraft::query()->sole()->answers, 'guide.protagonist'));
        $log = CostLog::query()->sole();
        $this->assertSame(GuidedFieldDraft::VERSION, $log->prompt_version);
        $this->assertNull($log->novel_id);
        $prompt = app(GuidedFieldDraft::class)->prompt('protagonist', (array) $page->get('data'));
        $this->assertStringContainsString('请只起草「主角是谁」', $prompt);
        $this->assertStringContainsString('守灯人每晚收到未来的来信。', $prompt);
    }

    public function test_generate_needs_an_idea_and_skips_advantage_when_it_does_not_apply(): void
    {
        Livewire::test(GuidedCreateNovel::class)
            ->set('data.title', '归舟录')
            ->call('generateField', 'protagonist')
            ->assertNotified('没有生成')
            ->assertSet('data.guide.protagonist', null);
        $this->assertSame(0, CostLog::query()->count());

        Livewire::test(GuidedCreateNovel::class)
            ->set('data.title', '归舟录')
            ->set('data.guide.idea', '守灯人每晚收到未来的来信。')
            ->call('generateField', 'advantage')
            ->assertNotified('没有生成');
        $this->assertSame(0, CostLog::query()->count());
    }

    public function test_generate_replaces_existing_text_and_can_draft_a_brief_field(): void
    {
        $page = Livewire::test(GuidedCreateNovel::class)
            ->set('data.title', '归舟录')
            ->set('data.guide.idea', '守灯人每晚收到未来的来信。')
            ->set('data.guide.protagonist', '原来的主角。');
        $this->assertStringContainsString('原来的主角。', app(GuidedFieldDraft::class)->prompt('protagonist', (array) $page->get('data')));
        $page->call('generateField', 'protagonist')
            ->assertSet('data.guide.protagonist', '{"ok":true,"message":"A03 Fake Provider"}');

        $page->call('generateField', 'ending_preference')
            ->assertSet('data.creative_brief.ending_preference', '{"ok":true,"message":"A03 Fake Provider"}')
            ->assertSet('data.guide.protagonist', '{"ok":true,"message":"A03 Fake Provider"}');
        $this->assertSame(2, CostLog::query()->count());
    }
}
