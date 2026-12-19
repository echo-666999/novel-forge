<?php

namespace Tests\Feature;

use App\Enums\NovelStatus;
use App\Enums\Stage;
use App\Enums\StageStatus;
use App\Models\CostLog;
use App\Models\Novel;
use App\Models\NovelStage;
use App\Models\User;
use App\Services\Ai\ProductionAssistant;
use Filament\Facades\Filament;
use Filament\Livewire\Topbar;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** 右上角 AI 助手停在当前页，并按这本书的生产状态回答。 */
class ProductionAssistantTest extends TestCase
{
    use DatabaseMigrations;

    /** 内存测试库执行全部业务迁移。 */
    protected function migrateFreshUsing(): array
    {
        return ['--path' => ['database/migrations', 'database/settings']];
    }

    /** 中文菜单和后台面板。 */
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        app()->setLocale('zh_CN');
        $this->actingAs(User::factory()->create());
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    /** 不可变历史只在内存测试库清理。 */
    protected function tearDown(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        parent::tearDown();
    }

    /** 个人资料下面是 AI 助手，当前页仍然打开，侧栏挂在这一页上。 */
    public function test_menu_item_opens_assistant_on_the_current_page(): void
    {
        $html = $this->get('/admin')->assertOk()->assertSee('生产总览')->assertSee('id="production-assistant"', false)->getContent();
        $profile = strpos($html, '个人资料');
        $action = strpos($html, "mountAction('productionAssistant'", $profile === false ? 0 : $profile);
        $theme = strpos($html, 'fi-theme-switcher', $profile === false ? 0 : $profile);
        $this->assertNotFalse($profile);
        $this->assertNotFalse($action);
        $this->assertNotFalse($theme);
        $this->assertLessThan($action, $profile);
        $this->assertLessThan($theme, $action);

        Livewire::test(Topbar::class)
            ->call('mountAction', 'productionAssistant')
            ->assertDispatched('open-modal', id: 'production-assistant')
            ->assertNoRedirect();
    }

    /** 未登录的页面不挂助手。 */
    public function test_guest_pages_do_not_mount_the_assistant(): void
    {
        auth()->logout();

        $this->get('/admin/login')->assertOk()->assertDontSee('production-assistant', false);
    }

    /** 提问带上当前书的失败状态，回答留在这一页的对话里。 */
    public function test_question_uses_the_open_novel_and_stays_in_the_panel(): void
    {
        $novel = Novel::factory()->create([
            'title' => '助手验收书',
            'status' => NovelStatus::Paused,
            'current_stage' => Stage::Outline,
            'chapters_done' => 0,
            'chapters_total' => 35,
        ]);
        NovelStage::factory()->create([
            'novel_id' => $novel->id,
            'stage' => Stage::Outline,
            'status' => StageStatus::Failed,
            'error_message' => '供应商请求结果无法确认，助手验收',
        ]);
        CostLog::factory()->create([
            'novel_id' => $novel->id,
            'status' => 'unknown',
            'error_category' => 'provider_connection',
            'error_message' => '供应商请求结果无法确认，助手验收',
            'requested_model' => 'grok-4.7',
        ]);
        $page = '/admin/novels/'.$novel->id.'/outline';
        $composed = app(ProductionAssistant::class)->compose('为什么停了', [], $page);
        $this->assertSame($novel->id, $composed['novel_id']);
        $this->assertStringContainsString('章纲', $composed['prompt']);
        $this->assertStringContainsString('助手验收书', $composed['prompt']);
        $this->assertStringContainsString('已暂停', $composed['prompt']);
        $this->assertStringContainsString('供应商请求结果无法确认，助手验收', $composed['prompt']);

        Livewire::test('production-assistant')
            ->set('draft', '为什么停了')
            ->call('ask', $page)
            ->assertSet('draft', '')
            ->assertSee('为什么停了')
            ->assertSee('A03 Fake Provider');

        $log = CostLog::query()->where('prompt_version', 'assistant-v1')->first();
        $this->assertNotNull($log);
        $this->assertNull($log->novel_id);
        $this->assertSame('fake', $log->mode);
        $this->assertSame(hash('sha256', $composed['prompt']), $log->prompt_hash);
        $this->assertSame('production-assistant', $log->request_parameters['purpose']);

        Livewire::test('production-assistant')->assertSee('为什么停了')->assertSee('A03 Fake Provider');
    }

    /** 空问题不调用模型。 */
    public function test_empty_question_is_rejected(): void
    {
        Livewire::test('production-assistant')->call('ask', '/admin')->assertHasErrors(['draft']);

        $this->assertSame(0, CostLog::query()->where('prompt_version', 'assistant-v1')->count());
    }
}
