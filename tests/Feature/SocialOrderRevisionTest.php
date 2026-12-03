<?php

namespace Tests\Feature;

use App\Filament\Resources\Novels\Pages\SocialOrderPlan;
use App\Models\NovelSettingConfirmation;
use App\Models\SocialOrderVersion;
use App\Models\User;
use App\Services\Pipeline\SocialOrder;
use App\Services\Pipeline\SocialOrderVersions;
use Database\Factories\NovelSettingConfirmationFactory;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;
use Tests\Unit\SocialOrderTest;

/** 社会秩序修订：大纲生成后也能改，另存新版本；之后新开始的大纲批次按新版本覆盖确认设定里的社会秩序。 */
class SocialOrderRevisionTest extends TestCase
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

    /** 页面显示确认设定里的社会秩序；修订另存新版本后改按修订版本显示，版本历史保留。 */
    public function test_page_shows_and_revises_social_order(): void
    {
        $confirmation = NovelSettingConfirmation::factory()->create(['setting' => [...NovelSettingConfirmationFactory::setting(), 'social_order' => SocialOrder::parse(SocialOrderTest::order())]]);
        $novel = $confirmation->novel;
        Livewire::test(SocialOrderPlan::class, ['record' => $novel->id])->assertSee('世界与社会秩序')->assertSee('来信只提供线索，调查必须由人物完成。')
            ->assertSee('当前取自确认设定')->assertSee('罐头厂后勤科长')->assertSee('施压渠道');
        $order = SocialOrderTest::order();
        $order['institutions'][1]['who'] = '工商所（工商行政管理所）';
        // 单字段的重复项在表单里按 ['norm' => 文字] 传入，保存时还原成文字列表。
        $form = [...$order, 'era_norms' => array_map(fn (string $norm): array => ['norm' => $norm], $order['era_norms'])];
        Livewire::test(SocialOrderPlan::class, ['record' => $novel->id])
            ->callAction('revise', ['social_order' => $form, 'reason' => '工商所写全称'])->assertHasNoActionErrors()->assertNotified('已保存修订版本 #1');
        $this->assertSame('工商所（工商行政管理所）', SocialOrderVersion::sole()->social_order['institutions'][1]['who']);
        Livewire::test(SocialOrderPlan::class, ['record' => $novel->id])->assertSee('当前是作者修订版本 #1')->assertSee('工商所（工商行政管理所）')->assertSee('工商所写全称');
        // 修订之后的大纲批次用修订版本覆盖确认设定里的社会秩序，并记下版本号；其余设定不变。
        $override = app(SocialOrderVersions::class)->outlineOverride($novel, ['confirmed_setting' => $confirmation->setting]);
        $this->assertSame(1, $override['social_order_version_id']);
        $this->assertSame('工商所（工商行政管理所）', $override['confirmed_setting']['social_order']['institutions'][1]['who']);
        $this->assertSame($confirmation->setting['world'], $override['confirmed_setting']['world']);
    }

    /** 没写原因、内容没变、基于旧版本保存都拒绝；没有社会秩序的旧书可以新建一份。 */
    public function test_save_guards_and_new_order_for_old_books(): void
    {
        $confirmation = NovelSettingConfirmation::factory()->create();
        $novel = $confirmation->novel;
        $service = app(SocialOrderVersions::class);
        $this->assertNull($service->current($novel));
        $this->assertSame([], $service->outlineOverride($novel, ['confirmed_setting' => $confirmation->setting]));
        Livewire::test(SocialOrderPlan::class, ['record' => $novel->id])->assertSee('本书还没有社会秩序')->assertActionHasLabel('revise', '新建社会秩序');
        $first = $service->save($novel, User::firstOrFail(), SocialOrderTest::order(), '旧书补上社会秩序', null);
        $this->assertSame($first->id, $service->current($novel)['version_id']);
        foreach ([
            fn () => $service->save($novel, User::firstOrFail(), SocialOrderTest::order(), ' ', $first->id),
            fn () => $service->save($novel, User::firstOrFail(), SocialOrderTest::order(), '没改', $first->id),
            fn () => $service->save($novel, User::firstOrFail(), [...SocialOrderTest::order(), 'era_norms' => ['一条', '两条', '三条']], '基于旧版本', null),
            fn () => $service->save($novel, User::firstOrFail(), [...SocialOrderTest::order(), 'era_norms' => ['只有一条']], '太少', $first->id),
        ] as $attempt) {
            $this->assertThrows($attempt, ValidationException::class);
        }
        $this->assertSame(1, SocialOrderVersion::count());
    }
}
