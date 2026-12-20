<?php

namespace Tests\Feature;

use App\Services\Ai\RequestMargin;
use App\Settings\GeneralSettings;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Tests\TestCase;

/** 请求余量：默认上浮 20%，顶到步骤天花板后不再增加，章节空位在默认比例下仍是 1。 */
class RequestMarginTest extends TestCase
{
    use DatabaseMigrations;

    /** 只迁移项目表和设置。
     * @return array<string, mixed>
     */
    protected function migrateFreshUsing(): array
    {
        return ['--path' => ['database/migrations', 'database/settings']];
    }

    /** 0.2 时 4096 升到 4916，已顶满的上限不动；章节基准 2 和 3 的空位仍是 1。 */
    public function test_default_margin_raises_tokens_without_passing_the_ceiling(): void
    {
        $this->assertSame(0.2, RequestMargin::ratio());
        $this->assertSame(4916, RequestMargin::tokens(4096, 8192));
        $this->assertSame(8192, RequestMargin::tokens(8192, 8192));
        $this->assertSame(32768, RequestMargin::tokens(32768, 32768));
        $this->assertSame(1, RequestMargin::spare(2));
        $this->assertSame(1, RequestMargin::spare(3));
    }

    /** 调高比例后空位和 Token 跟着变；超出 0～1 时退回 20%。 */
    public function test_ratio_changes_spare_and_falls_back_outside_the_range(): void
    {
        $settings = app(GeneralSettings::class);
        $settings->request_margin_ratio = 0.5;
        $settings->save();
        app()->forgetInstance(GeneralSettings::class);
        $this->assertSame(2, RequestMargin::spare(3));
        $this->assertSame(6144, RequestMargin::tokens(4096, 8192));

        $settings = app(GeneralSettings::class);
        $settings->request_margin_ratio = 1.5;
        $settings->save();
        app()->forgetInstance(GeneralSettings::class);
        $this->assertSame(0.2, RequestMargin::ratio());
        $this->assertSame(4916, RequestMargin::tokens(4096, 8192));
    }
}
