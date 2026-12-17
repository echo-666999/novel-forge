<?php

namespace Tests\Feature;

use App\Filament\Resources\Novels\Pages\EntityLibrary;
use App\Models\CanonicalCommit;
use App\Models\Chapter;
use App\Models\EntityDefinitionVersion;
use App\Models\Novel;
use App\Models\StoryEntity;
use App\Models\StoryEvent;
use App\Models\User;
use App\Services\Pipeline\EntityDefinitions;
use App\Services\Pipeline\RecurringCharacters;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** 反复出场却没有人物卡的人物：统计出场章数、标出只有称呼的，作者补简卡后不再提示，简卡进入以后的上下文。 */
class RecurringCharactersTest extends TestCase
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
        DB::table('entity_definition_versions')->delete();
        B04ContentTest::clearFixtures();
        parent::tearDown();
    }

    public function test_report_and_add_card(): void
    {
        $commit = CanonicalCommit::factory()->create();
        $novel = Novel::findOrFail($commit->novel_id);
        $first = Chapter::findOrFail($commit->chapter_id);
        $first->update(['number' => 1, 'canonical_commit_id' => $commit->id]);
        // 夹具只需章号、"已提交"标记和事件：跳过正式版本与提交的复合外键，不构造完整提交链。
        DB::statement('PRAGMA foreign_keys = OFF');
        $chapters = [$first, ...array_map(fn (int $number): Chapter => Chapter::factory()->create(['novel_id' => $novel->id, 'number' => $number, 'canonical_commit_id' => $commit->id]), range(2, 4))];
        $entity = fn (string $name, string $kind): StoryEntity => StoryEntity::factory()->create(['novel_id' => $novel->id, 'name' => $name, 'normalized_name' => $name, 'origin' => ['kind' => $kind]]);
        $steward = $entity('方家管家', 'canonical_commit');
        $named = $entity('周德贵', 'canonical_commit');
        $hero = $entity('沈砚之', 'confirmed_setting');
        $once = $entity('小伙计', 'canonical_commit');
        // 管家在第1、3章是行动者，第2章是对象；周德贵三章；主角来自设定人物卡；小伙计只出场一章。
        $order = 0;
        $event = function (Chapter $chapter, StoryEntity $actor, array $targets = []) use ($commit, $novel, &$order): StoryEvent {
            $order++;

            return StoryEvent::factory()->create(['commit_id' => $commit->id, 'novel_id' => $novel->id, 'chapter_id' => $chapter->id, 'event_key' => 'event-'.$order, 'narrative_order' => $order,
                'actor_entity_id' => $actor->id, 'payload' => ['time_scope' => 'present', 'summary' => '隔离事件', 'target_refs' => array_map(fn (StoryEntity $target): string => 'entity-'.$target->id, $targets)]]);
        };
        $event($chapters[0], $steward);
        $event($chapters[1], $hero, [$steward]);
        $event($chapters[2], $steward);
        $event($chapters[2], $steward);
        foreach ([1, 2, 3] as $i) {
            $event($chapters[$i], $named);
            $event($chapters[$i], $hero);
        }
        $event($chapters[0], $once);
        DB::statement('PRAGMA foreign_keys = ON');
        $report = app(RecurringCharacters::class)->report($novel);
        $this->assertSame([['entity_id' => $steward->id, 'name' => '方家管家', 'chapters' => [1, 2, 3], 'title_only' => true], ['entity_id' => $named->id, 'name' => '周德贵', 'chapters' => [2, 3, 4], 'title_only' => false]], $report);

        $author = User::factory()->create();
        $this->actingAs($author);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(EntityLibrary::class, ['record' => $novel->id])->assertSee('反复出场、还没有人物卡')->assertSee('只有称呼，没有名字')->assertSee('出场3章：第1、2、3章')
            ->assertActionHidden('draftCard')
            ->callAction('addCard', ['entity_id' => $steward->id, 'real_name' => '周福', 'description' => '方员外的管家，替主子跑腿递话', 'desire' => '在方家站稳脚跟，给儿子谋个差事', 'quirks' => ['说话先赔笑'], 'voice_samples' => ['老爷吩咐的，小的哪敢不办。']])
            ->assertHasNoActionErrors()->assertNotified('人物简卡已保存并批准');
        $this->assertSame([$named->id], array_column(app(RecurringCharacters::class)->report($novel), 'entity_id'));
        $definition = app(EntityDefinitions::class)->effective($steward->fresh(), 5);
        $this->assertSame(['周福'], $definition['aliases']);
        $this->assertStringContainsString('欲望：在方家站稳脚跟', $definition['traits']);
        $this->assertStringContainsString('名字：周福（正文里称呼他时用这个名字', $definition['traits']);
        $this->assertSame($steward->id, app(EntityDefinitions::class)->context($novel->id, 5)[0]['entity_id']);
    }

    public function test_model_drafts_a_card_as_a_candidate(): void
    {
        config(['ai.providers.openai.key' => 'sk-card-draft', 'ai.providers.openai.url' => 'https://api.openai.com/v1']);
        Http::preventStrayRequests();
        $commit = CanonicalCommit::factory()->create();
        $novel = Novel::findOrFail($commit->novel_id);
        $novel->update(['budget_amount' => null, 'generation_config' => [...($novel->generation_config ?? []), 'character_card_draft' => RecurringCharacters::DRAFT_VERSION]]);
        $first = Chapter::findOrFail($commit->chapter_id);
        $first->update(['number' => 1, 'canonical_commit_id' => $commit->id]);
        DB::statement('PRAGMA foreign_keys = OFF');
        $chapters = [$first, ...array_map(fn (int $number): Chapter => Chapter::factory()->create(['novel_id' => $novel->id, 'number' => $number, 'canonical_commit_id' => $commit->id]), [2, 3])];
        $steward = StoryEntity::factory()->create(['novel_id' => $novel->id, 'name' => '方家管家', 'normalized_name' => '方家管家', 'origin' => ['kind' => 'canonical_commit']]);
        $order = 0;
        foreach ($chapters as $chapter) {
            $order++;
            StoryEvent::factory()->create(['commit_id' => $commit->id, 'novel_id' => $novel->id, 'chapter_id' => $chapter->id, 'event_key' => 'draft-'.$order, 'narrative_order' => $order,
                'actor_entity_id' => $steward->id, 'payload' => ['time_scope' => 'present', 'summary' => '隔离事件', 'target_refs' => []]]);
        }
        DB::statement('PRAGMA foreign_keys = ON');
        Http::fake(['https://api.openai.com/v1/responses' => Http::response(B02SettingTest::response(json_encode([
            'real_name' => '周福', 'description' => '方员外的管家，替主子跑腿递话', 'desire' => '在方家站稳脚跟', 'quirks' => ['说话先赔笑'], 'voice_samples' => ['老爷吩咐的，小的哪敢不办。'],
        ], JSON_UNESCAPED_UNICODE)))]);
        $this->actingAs(User::factory()->create());
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(EntityLibrary::class, ['record' => $novel->id])
            ->callAction('draftCard', ['entity_id' => $steward->id])
            ->assertHasNoActionErrors()->assertNotified('人物简卡草稿已保存');
        Http::assertSentCount(1);
        $version = EntityDefinitionVersion::query()->where('novel_id', $novel->id)->where('entity_id', $steward->id)->sole();
        $this->assertSame(['candidate', '模型起草人物简卡，待作者批准'], [$version->status, $version->reason]);
        $this->assertSame(['周福'], $version->definition['aliases']);
        $this->assertStringContainsString('欲望：在方家站稳脚跟', $version->definition['traits']);
        $this->assertSame([$steward->id], array_column(app(RecurringCharacters::class)->report($novel), 'entity_id'));
        $this->assertSame(0, EntityDefinitionVersion::query()->where('novel_id', $novel->id)->where('status', 'approved')->count());
    }
}
