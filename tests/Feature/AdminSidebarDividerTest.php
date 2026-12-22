<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageGeneralSettings;
use App\Filament\Pages\ProductionOverview;
use App\Filament\Resources\Novels\NovelResource;
use App\Models\Novel;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 应用侧栏右侧竖线画在后台每一页，不只画在带书页导航的工作台。 */
class AdminSidebarDividerTest extends TestCase
{
    use DatabaseMigrations;

    /** 只运行项目迁移与设置迁移，跳过 SQLite 不支持的扩展迁移。
     * @return array{'--path': list<string>}
     */
    protected function migrateFreshUsing(): array
    {
        return ['--path' => ['database/migrations', 'database/settings']];
    }

    /** 后台页面依赖当前面板，并禁止意外外发。 */
    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create());
        Http::preventStrayRequests();
    }

    /** 生产总览、通用设置和小说详情都带上同一条侧栏竖线样式。 */
    public function test_every_admin_page_draws_the_sidebar_divider(): void
    {
        $novel = Novel::factory()->create();
        $pages = [
            ProductionOverview::getUrl(),
            ManageGeneralSettings::getUrl(),
            NovelResource::getUrl('index'),
            NovelResource::getUrl('view', ['record' => $novel]),
        ];

        foreach ($pages as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('class="fi-main', $html);
            $this->assertStringContainsString('.fi-main {', $html);
            $this->assertStringContainsString('border-inline-start: 1px solid #c5ced9;', $html);
            $this->assertStringContainsString('.dark .fi-main {', $html);
            $this->assertStringNotContainsString('.fi-main:has(.fi-page-has-sub-navigation-start)', $html);
        }
    }

    /** 登录页没有应用侧栏，页面主体不用 fi-main。 */
    public function test_login_page_has_no_sidebar_main(): void
    {
        auth()->logout();

        $this->get('/admin/login')->assertOk()
            ->assertSee('fi-simple-main', false)
            ->assertDontSee('class="fi-main', false);
    }
}
