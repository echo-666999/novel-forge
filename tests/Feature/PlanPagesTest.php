<?php

namespace Tests\Feature;

use App\Enums\Stage;
use App\Enums\StageStatus;
use App\Filament\Resources\Novels\Pages\StoryStructurePlan;
use App\Filament\Resources\Novels\Pages\ViewForeshadows;
use App\Filament\Resources\Novels\Pages\ViewMasterOutline;
use App\Filament\Resources\Novels\Pages\ViewOutlinePlan;
use App\Models\Chapter;
use App\Models\Novel;
use App\Models\NovelOutlineChapter;
use App\Models\NovelOutlinePlan;
use App\Models\NovelSettingConfirmation;
use App\Models\NovelStage;
use App\Models\StorySummary;
use App\Models\User;
use App\Services\Pipeline\StoryStructure;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** 规划四个页面只改展示：章纲默认当前单元和下一单元，提醒挂到节点，线索健康度只留最近一批。 */
class PlanPagesTest extends TestCase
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
        parent::tearDown();
    }

    /** 写到第 10 章时，章纲只展开正在写的单元和下一单元；已写完的单元收成一行，更远的章名不出现。 */
    public function test_chapter_outline_defaults_to_the_current_unit_and_the_next(): void
    {
        ['novel' => $novel] = $this->book();

        $outline = Livewire::test(ViewOutlinePlan::class, ['record' => $novel->id]);
        $outline->assertSee('正在写的章名')->assertSee('下一个单元的章名')->assertSee('已写完 1 章。')
            ->assertDontSee('已写完的章名')->assertDontSee('更远的章名');
        $outline->set('unitFilter', '1')->assertSee('已写完的章名')->assertDontSee('正在写的章名');
        $outline->set('volumeFilter', '41')->assertSee('占位卷')->assertDontSee('正在写的章名')->assertDontSee('已写完的章名');
        Livewire::test(ViewOutlinePlan::class, ['record' => $novel->id])->set('display', 'list')
            ->assertSee('已写完的章名')->assertSee('更远的章名');
    }

    /** 卷与单元标出四种状态、落点和复盘，并把分卷提醒挂到单元；全书页不再堆这些提醒。线索页只显示最近一批。 */
    public function test_volume_page_files_reminders_and_thread_health_is_the_latest_batch(): void
    {
        ['novel' => $novel] = $this->book();

        Livewire::test(StoryStructurePlan::class, ['record' => $novel->id])
            ->assertSee('已完成')->assertSee('在写')->assertSee('已细化')->assertSee('只有粗纲')
            ->assertSee('落点：没写到')->assertSee('复盘：摊子已经支起来了。')
            ->assertSee('没有安排大兑现')->assertSee('已写完单元');
        Livewire::test(ViewMasterOutline::class, ['record' => $novel->id])
            ->assertDontSee('分卷提醒')->assertDontSee('没有安排大兑现')->assertDontSee('节奏提醒');
        Livewire::test(ViewForeshadows::class, ['record' => $novel->id])
            ->assertSee('线索健康度')->assertSee('灯塔旧案')->assertSee('正在写单元')
            ->assertDontSee('历史线索提醒不该出现');
    }

    /** 四单元加一个整卷占位，写完第一个单元。
     * @return array{novel: Novel}
     */
    private function book(): array
    {
        $confirmation = NovelSettingConfirmation::factory()->create();
        $novel = $confirmation->novel;
        $novel->update(['target_chapters' => 50]);
        $node = fn (string $title, int $start, int $end): array => ['title' => $title, 'start' => $start, 'end' => $end,
            'goal' => $title.'的目标', 'turning_point' => $title.'的转折', 'climax' => $title.'的高潮', 'ending_state' => $title.'的结束'];
        app(StoryStructure::class)->save($novel->id, auth()->user(), [
            [...$node('起摊卷', 1, 40), 'arcs' => [$node('已写完单元', 1, 10), $node('正在写单元', 11, 20), $node('下一单元', 21, 30), $node('更远单元', 31, 40)]],
            [...$node('占位卷', 41, 50), 'arcs' => [$node('整卷占位', 41, 50)]],
        ], true, '测试分卷', null);
        $novel->update(['chapters_done' => 10]);
        $plan = NovelOutlinePlan::factory()->create([
            'setting_confirmation_id' => $confirmation->id, 'novel_id' => $novel->id, 'target_chapters' => 50, 'status' => 'volume_ready', 'next_chapter' => 32,
            'roadmap' => ['threads' => [
                ['key' => 'A', 'name' => '摆摊谋生', 'type' => 'main', 'owner' => '林澈', 'goal' => '站稳'],
                ['key' => 'B', 'name' => '灯塔旧案', 'type' => 'antagonist', 'owner' => '工头', 'goal' => '被揭穿'],
            ]],
        ]);
        foreach ([[1, '已写完的章名'], [11, '正在写的章名'], [21, '下一个单元的章名'], [31, '更远的章名']] as [$number, $title]) {
            NovelOutlineChapter::factory()->create([
                'outline_plan_id' => $plan->id, 'chapter_number' => $number, 'title' => $title,
                'threads' => ['focus' => [$number === 11 ? 'B' : 'A'], 'pov' => '林澈', 'cutaways' => []],
            ]);
        }
        NovelStage::factory()->create([
            'novel_id' => $novel->id, 'stage' => Stage::Outline, 'status' => StageStatus::Completed,
            'input' => ['outline_plan_id' => $plan->id],
            'output' => ['data' => ['thread_issues' => ['历史线索提醒不该出现']]],
        ]);
        NovelStage::factory()->create([
            'novel_id' => $novel->id, 'stage' => Stage::Outline, 'status' => StageStatus::Completed,
            'input' => ['outline_plan_id' => $plan->id],
            'output' => ['data' => [
                'rhythm_issues' => ['第1至5章连续5章没有中兑现或大兑现'],
                'volume_issues' => ['第1卷「起摊卷」的单元「已写完单元」（第1至10章）没有安排大兑现'],
                'thread_issues' => ['「灯塔旧案」已经9章没有出现（到第11章）'],
            ]],
        ]);
        Chapter::factory()->create([
            'novel_id' => $novel->id, 'number' => 10,
            'progression_result' => ['milestone_review' => ['achievement' => 'missing', 'reason' => '执照没写到']],
        ]);
        StorySummary::factory()->create([
            'novel_id' => $novel->id, 'scope' => 'unit', 'start_chapter' => 1, 'end_chapter' => 10, 'ending_state' => '摊子已经支起来了。',
        ]);

        return ['novel' => $novel];
    }
}
