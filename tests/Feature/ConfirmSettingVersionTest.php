<?php

namespace Tests\Feature;

use App\Enums\GenerationMode;
use App\Enums\NovelStatus;
use App\Enums\Stage;
use App\Enums\StageStatus;
use App\Filament\Resources\Novels\NovelResource;
use App\Filament\Resources\Novels\Pages\ConfirmSettingVersion;
use App\Filament\Resources\Novels\Pages\ViewNovel;
use App\Models\Novel;
use App\Models\NovelStage;
use App\Models\User;
use Database\Factories\NovelSettingConfirmationFactory;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** 设定确认改到独立页面：入口是链接，保存另存确认版本，不调用模型。 */
class ConfirmSettingVersionTest extends TestCase
{
    use DatabaseMigrations;

    /** 只运行项目迁移与设置迁移，跳过 SQLite 不支持的扩展迁移。
     * @return array{'--path': list<string>}
     */
    protected function migrateFreshUsing(): array
    {
        return ['--path' => ['database/migrations', 'database/settings']];
    }

    /** 后台资源页依赖当前面板。 */
    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create());
        Http::preventStrayRequests();
    }

    /** 确认记录和真实设定小说会阻止迁移回滚，只清理已确认的内存库。 */
    protected function tearDown(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        B04ContentTest::clearFixtures();
        parent::tearDown();
    }

    /** 未确认候选可以从概览进入确认页，页面带出候选和覆盖提醒，保存后另存一版。 */
    public function test_confirm_page_saves_reviewed_candidate_without_calling_a_model(): void
    {
        $novel = $this->novelWithCandidate();
        $url = NovelResource::getUrl('confirmSetting', ['record' => $novel]);

        Livewire::test(ViewNovel::class, ['record' => $novel->id])
            ->assertActionVisible('confirmSetting')
            ->assertActionHasUrl('confirmSetting', $url);

        $page = Livewire::test(ConfirmSettingVersion::class, ['record' => $novel->id])
            ->assertSee('审阅并保存确认版本')
            ->assertSee('尚未登记覆盖矩阵，不能据此认定无缺失。')
            ->assertSee('修订设定候选');
        // 人物姓名在表单状态里，文本框不会把已填值写进页面 HTML。
        $this->assertContains('林澈', array_column($page->instance()->data['setting']['characters'] ?? [], 'name'));
        $page->fillForm(['setting.world.background' => '作者修订后的灯塔背景', 'acknowledged' => true])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('设定版本已确认')
            ->assertRedirect(NovelResource::getUrl('blueprints', ['record' => $novel]));

        $confirmation = $novel->settingConfirmations()->sole();
        $this->assertSame('作者修订后的灯塔背景', $confirmation->setting['world']['background']);
        $this->assertSame('守灯人调查失踪旧案。', NovelStage::query()->where('novel_id', $novel->id)->sole()->output['data']['setting']['world']['background']);
        Http::assertNothingSent();
    }

    /** 没有完成的真实设定时不能打开确认页。 */
    public function test_confirm_page_rejects_novel_without_candidate(): void
    {
        $novel = Novel::factory()->create(['generation_mode' => GenerationMode::SettingReal, 'status' => NovelStatus::Paused]);

        Livewire::test(ConfirmSettingVersion::class, ['record' => $novel->id])->assertForbidden();
    }

    /** 建立待确认候选。 */
    private function novelWithCandidate(): Novel
    {
        $novel = Novel::factory()->create(['generation_mode' => GenerationMode::SettingReal, 'status' => NovelStatus::Paused, 'current_stage' => Stage::Outline, 'execution_count' => 1]);
        NovelStage::factory()->create(['novel_id' => $novel->id, 'stage' => Stage::Setting, 'status' => StageStatus::Completed, 'execution_count' => 1,
            'input' => ['simulation' => false], 'output' => ['simulation' => false, 'stage' => 'setting', 'data' => ['setting' => NovelSettingConfirmationFactory::setting(), 'fixture' => true]]]);

        return $novel;
    }
}
