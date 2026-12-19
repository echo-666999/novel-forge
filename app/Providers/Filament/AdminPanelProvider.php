<?php

namespace App\Providers\Filament;

use Andreia\FilamentNordTheme\FilamentNordThemePlugin;
use App\Filament\Auth\EditProfile;
use App\Filament\Pages\ProductionOverview;
use Filament\Actions\Action;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Tables\View\TablesRenderHook;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/** 私有后台面板，注册登录、账户安全及业务导航；生产总览即后台首页。 */
class AdminPanelProvider extends PanelProvider
{
    /** 会话认证中间件用于密码变更和撤销其他设备后的凭据失效。 */
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->brandName(config('app.name'))
            // 矢量图标随主色绘制；不支持SVG的浏览器回退到根目录favicon.ico。
            ->favicon(asset('favicon.svg'))
            ->login()
            ->profile(EditProfile::class)
            // 个人资料下面打开当前页的生产助手，不离开正在看的页面。
            ->userMenuItems([
                'profile' => fn (Action $action): Action => $action->sort(-2),
                Action::make('productionAssistant')->label('AI助手')->icon('heroicon-o-sparkles')->sort(-1)
                    ->action(function (object $livewire): void {
                        $livewire->dispatch('open-modal', id: 'production-assistant');
                    }),
            ])
            // Nord 极光色板：霜蓝主色、雪灰背景、极夜深色。中文仍用系统黑体，不改回 Inter。
            ->plugin(FilamentNordThemePlugin::make())
            // 中文界面用系统黑体，拉丁字母和汉字同一套字形；不再加载只含拉丁字母的 Inter。
            ->font('PingFang SC', provider: LocalFontProvider::class)
            ->serifFont('Songti SC', provider: LocalFontProvider::class)
            // PRD 22.1 导航分组：创作 → 生产与质量 → 配置与运维。
            ->navigationGroups(['创作工作台', '生产与质量', '配置与运维'])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            // 单本小说子导航的“更多”分组默认收起。
            ->renderHook(PanelsRenderHook::PAGE_SUB_NAVIGATION_SIDEBAR_AFTER, fn (): string => view('filament.resources.novels.partials.sub-navigation-more')->render())
            // 首页“最近的书”表格：标题与搜索、筛选工具栏同排，窄屏自动换行。
            ->renderHook(TablesRenderHook::HEADER_BEFORE, fn (): string => view('filament.partials.inline-table-toolbar')->render(), scopes: ProductionOverview::class)
            // 字号、行距和区块间距。样式放在 Filament 主题之后，才能盖过各页写死的字号。
            ->renderHook(PanelsRenderHook::STYLES_AFTER, fn (): string => view('filament.partials.type-scale')->render())
            // 放在正文之前，页面脚本才能挂上这个侧栏；侧栏本身盖在当前页上。
            ->renderHook(PanelsRenderHook::BODY_START, function (): string {
                if (auth()->guest()) {
                    return '';
                }

                return Blade::render('<livewire:production-assistant />');
            })
            // ->sidebarWidth('sm')
            // 超宽屏不再把每一块拉到窗口边缘；表格和章纲在 1536px 内仍够用。
            ->maxContentWidth('screen-2xl')
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
