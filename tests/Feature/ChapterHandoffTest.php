<?php

namespace Tests\Feature;

use App\Models\ChapterGenerationRun;
use App\Models\ChapterProgressionCheck;
use App\Models\ChapterVersion;
use App\Services\Pipeline\ChapterHandoff;
use App\Services\Pipeline\EmotionPalette;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

/** 章末交接：只取上一章正式版本检查时记下的交接，下一章指令先接住上一章到期的约定。 */
class ChapterHandoffTest extends TestCase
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
        B04ContentTest::clearFixtures();
        parent::tearDown();
    }

    /** 只认正式版本的检查结果；没有正式版本、没有交接或第1章时为空。 */
    public function test_previous_reads_formal_version_check(): void
    {
        $run = ChapterGenerationRun::factory()->create();
        $chapter = $run->chapter;
        $chapter->update(['number' => 1]);
        $novel = $chapter->novel;
        $formal = ChapterVersion::factory()->create(['run_id' => $run->id]);
        $draft = ChapterVersion::factory()->create(['run_id' => $run->id]);
        $handoff = ['story_time' => '重生后第一天夜里', 'location' => '自家灶间', 'open_promises' => [['who' => '钱有福', 'when' => '明天', 'what' => '叫周小麦去后勤科', 'planned' => true]]];
        ChapterProgressionCheck::factory()->create(['version_id' => $formal->id, 'result' => ['points' => [], 'handoff' => $handoff]]);
        ChapterProgressionCheck::factory()->create(['version_id' => $draft->id, 'result' => ['points' => [], 'handoff' => [...$handoff, 'story_time' => '候选稿']]]);
        $this->assertNull(ChapterHandoff::previous($novel, 2));
        $chapter->update(['formal_version_id' => $formal->id]);
        $this->assertSame(['chapter_number' => 1, ...$handoff], ChapterHandoff::previous($novel, 2));
        $this->assertNull(ChapterHandoff::previous($novel, 1));
        $this->assertNull(ChapterHandoff::previous($novel, 3));

        $text = ChapterHandoff::planInstructions(ChapterHandoff::previous($novel, 2), 'draft');
        $this->assertStringContainsString('上一章（第1章）结束时：故事时间重生后第一天夜里，人物在自家灶间。上一章留下的约定：钱有福：明天，叫周小麦去后勤科。', $text);
        $this->assertStringContainsString('本章开头先交代结果', $text);
        $this->assertStringContainsString('细纲第一个场景的time', ChapterHandoff::planInstructions(null, 'fine'));
    }

    /** 前几章正式版本记下的小动作按人物和动作合并，标出章号；下一章指令要求避开。 */
    public function test_recent_gestures_are_merged_and_fed_forward(): void
    {
        $versions = [];
        foreach ([1, 2, 3] as $number) {
            $run = ChapterGenerationRun::factory()->create();
            $run->chapter->update(['number' => $number, 'novel_id' => $versions === [] ? $run->chapter->novel_id : $versions[1]->chapter->novel_id]);
            $versions[$number] = ChapterVersion::factory()->create(['run_id' => $run->id]);
            $run->chapter->update(['formal_version_id' => $versions[$number]->id]);
            $gestures = $number === 2 ? [['who' => '沈砚之', 'gesture' => '挠耳朵']] : [['who' => '方员外', 'gesture' => '捻茶盖刮浮沫']];
            ChapterProgressionCheck::factory()->create(['version_id' => $versions[$number]->id, 'result' => ['points' => [], 'handoff' => ['story_time' => '午后', 'location' => '县衙', 'open_promises' => [], 'gestures' => $gestures]]]);
        }
        $novel = $versions[1]->chapter->novel;
        $recent = ChapterHandoff::recentGestures($novel, 4);
        $this->assertSame([['who' => '方员外', 'gesture' => '捻茶盖刮浮沫', 'chapters' => [1, 3]], ['who' => '沈砚之', 'gesture' => '挠耳朵', 'chapters' => [2]]], $recent);
        $this->assertSame([], ChapterHandoff::recentGestures($novel, 1));
        $text = ChapterHandoff::gestureInstructions($recent);
        $this->assertStringContainsString('方员外·捻茶盖刮浮沫（第1、3章）；沈砚之·挠耳朵（第2章）', $text);
        $this->assertStringContainsString('本章不要再写这些动作', $text);
        $this->assertSame('', ChapterHandoff::gestureInstructions([]));
    }

    /** 情绪提醒取上一章正式版本检查记下的情绪：只有一种情绪时提醒换色；没有记录不提醒。 */
    public function test_emotion_reminders_read_formal_checks(): void
    {
        $run = ChapterGenerationRun::factory()->create();
        $run->chapter->update(['number' => 1]);
        $version = ChapterVersion::factory()->create(['run_id' => $run->id]);
        $run->chapter->update(['formal_version_id' => $version->id]);
        $novel = $run->chapter->novel;
        $this->assertSame([], EmotionPalette::reminders($novel, 2));
        ChapterProgressionCheck::factory()->create(['version_id' => $version->id, 'result' => ['points' => [], 'emotions' => [['who' => '沈砚之', 'emotion' => 'fear', 'outward' => false]]]]);
        $this->assertSame(['上一章情绪单一（只有惧），本章换一种情绪色彩，至少写出两种情绪的起伏'], EmotionPalette::reminders($novel, 2));
    }

    /** 第三版交接：上一章记了人物住处与所在时，本章指令写出谁住哪、在哪，出现在别人住处要写来由；时间说法以本章当天为准。 */
    public function test_whereabouts_are_fed_forward(): void
    {
        $previous = ['chapter_number' => 10, 'story_time' => '分家当天傍晚', 'location' => '新屋', 'open_promises' => [],
            'whereabouts' => [['who' => '周老实', 'lives_at' => '周家老宅', 'now_at' => '周家老宅'], ['who' => '周小麦', 'lives_at' => '镇口新屋', 'now_at' => '镇口新屋']]];
        $text = ChapterHandoff::planInstructions($previous, 'draft', true);
        $this->assertStringContainsString('周老实住周家老宅，当时在周家老宅；周小麦住镇口新屋', $text);
        $this->assertStringContainsString('要写出他为什么在那儿、怎么来的', $text);
        $this->assertStringContainsString('过了一夜，前一天说的"明天"就成了"今天"', $text);
        $this->assertStringNotContainsString('过了一夜', ChapterHandoff::planInstructions($previous, 'draft'));
        $parsed = ChapterHandoff::parse([...$previous, 'whereabouts' => [...$previous['whereabouts'], ['who' => '', 'lives_at' => 'x', 'now_at' => 'y']]], true, true);
        $this->assertCount(2, $parsed['whereabouts']);
    }

    /** 交接结构不合格时抛出，由检查记为未检查；约定最多保留五条。 */
    public function test_parse(): void
    {
        $promise = ['who' => '甲', 'when' => '明天', 'what' => '见面', 'planned' => false];
        $this->assertCount(ChapterHandoff::MAX_PROMISES, ChapterHandoff::parse(['story_time' => '傍晚', 'location' => '厂门口', 'open_promises' => array_fill(0, 7, $promise)])['open_promises']);
        $this->expectException(InvalidArgumentException::class);
        ChapterHandoff::parse(['story_time' => '傍晚', 'location' => '厂门口', 'open_promises' => [[...$promise, 'planned' => 'no']]]);
    }
}
