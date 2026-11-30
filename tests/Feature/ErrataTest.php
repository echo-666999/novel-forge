<?php

namespace Tests\Feature;

use App\Filament\Resources\Novels\Pages\ManageErrata;
use App\Models\Chapter;
use App\Models\Erratum;
use App\Models\Novel;
use App\Models\User;
use App\Services\Ai\ChapterGenerationAgent;
use App\Services\Ai\TextRequestOptions;
use App\Services\Pipeline\ErrataLedger;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** 勘误表：登记后从下一章起进入新运行，细纲、正文、修订和检查按勘误为准；撤回后不再带入。 */
class ErrataTest extends TestCase
{
    use DatabaseMigrations;

    /** 设置迁移与配置迁移使用同一隔离数据库。 */
    protected function migrateFreshUsing(): array
    {
        return ['--path' => ['database/migrations', 'database/settings']];
    }

    /** 清除内存夹具，避免保护性回滚删除真实历史。 */
    protected function tearDown(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        DB::table('errata')->delete();
        B04ContentTest::clearFixtures();
        parent::tearDown();
    }

    public function test_record_context_and_withdraw(): void
    {
        $novel = Novel::factory()->create();
        Chapter::factory()->create(['novel_id' => $novel->id, 'number' => 1, 'title' => '账上三十七贯']);
        Chapter::factory()->create(['novel_id' => $novel->id, 'number' => 2, 'title' => '茶铺']);
        $this->actingAs(User::factory()->create());
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $page = Livewire::test(ManageErrata::class, ['record' => $novel->id])->assertSee('尚无勘误')
            ->callAction('record', ['source_chapter' => 1, 'written' => '县衙账上只剩三十七贯。', 'correction' => '实际只有二十七贯，三十七贯里有十贯是虚账。'])
            ->assertHasNoActionErrors()->assertNotified('勘误已登记');
        $erratum = Erratum::sole();
        $this->assertSame(3, $erratum->effective_from);
        $page->assertSee('第3章起')->assertSee('生效中');
        $this->assertSame([], app(ErrataLedger::class)->context($novel, 2));
        $context = app(ErrataLedger::class)->context($novel, 3);
        $this->assertSame('实际只有二十七贯，三十七贯里有十贯是虚账。', $context[0]['correction']);
        $draft = ErrataLedger::instructions($context, 'draft');
        $this->assertStringContainsString('作者勘误（优先于前文原文）：第1章写的“县衙账上只剩三十七贯”，以后按“实际只有二十七贯，三十七贯里有十贯是虚账”算。', $draft);
        $this->assertStringContainsString('正文按勘误写不算与前文冲突', ErrataLedger::instructions($context, 'check'));
        // 正文请求的系统指令带上勘误。
        $options = TextRequestOptions::executionChapter('check', 0.7, ['chapter_number' => 3, 'anchors' => [], 'rules' => [], 'findings' => [], 'errata' => $context]);
        $this->assertStringContainsString('作者勘误（优先于前文原文）', (new ChapterGenerationAgent($options))->instructions());
        $page->callTableAction('withdraw', $erratum)->assertNotified('勘误已撤回');
        $this->assertSame([], app(ErrataLedger::class)->context($novel, 3));
        // 不存在的章不能登记。
        Livewire::test(ManageErrata::class, ['record' => $novel->id])->callAction('record', ['source_chapter' => 9, 'written' => 'x', 'correction' => 'y']);
        $this->assertSame(1, Erratum::count());
    }
}
