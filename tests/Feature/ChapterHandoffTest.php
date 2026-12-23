<?php

namespace Tests\Feature;

use App\Models\ChapterGenerationRun;
use App\Models\ChapterProgressionCheck;
use App\Models\ChapterVersion;
use App\Services\Pipeline\ChapterHandoff;
use App\Services\Pipeline\ContentExecutionContract;
use App\Services\Pipeline\ContentSchema;
use App\Services\Pipeline\EmotionPalette;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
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

    /** 正式稿修订换了正式版本、新版本没有推进检查时，下一章仍取该章最近一次记下的交接。 */
    public function test_previous_falls_back_when_formal_revision_has_no_check(): void
    {
        $run = ChapterGenerationRun::factory()->create();
        $chapter = $run->chapter;
        $chapter->update(['number' => 1]);
        $checked = ChapterVersion::factory()->create(['run_id' => $run->id]);
        $revised = ChapterVersion::factory()->create(['run_id' => $run->id]);
        $handoff = ['story_time' => '重生当晚入夜', 'location' => '堂屋', 'open_promises' => [['who' => '刘桂芬', 'when' => '明早', 'what' => '交清五百块并去厂里办手续', 'planned' => true]]];
        ChapterProgressionCheck::factory()->create(['version_id' => $checked->id, 'result' => ['points' => [], 'handoff' => $handoff]]);
        $chapter->update(['formal_version_id' => $revised->id]);

        $this->assertSame(['chapter_number' => 1, ...$handoff], ChapterHandoff::previous($chapter->novel, 2));
        $this->assertSame('堂屋', ChapterHandoff::recordedHandoff($chapter->fresh())['location']);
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
        $review = ChapterHandoff::reviewInstructions(true, true, $previous);
        $this->assertStringContainsString('上一章（第10章）结束时：故事时间分家当天傍晚', $review);
        $this->assertStringContainsString('不得再把上一章约定的那件明早或明天的事说成"明早""明天"', $review);
        $this->assertStringContainsString('写入continuity_issues，type为time_order', $review);
        $parsed = ChapterHandoff::parse([...$previous, 'whereabouts' => [...$previous['whereabouts'], ['who' => '', 'lives_at' => 'x', 'now_at' => 'y']]], true, true);
        $this->assertCount(2, $parsed['whereabouts']);
    }

    /** 上一章约定明早，本章天亮后仍说明早，检查记为时序倒退；夜里说明早或回忆昨夜的话不算。 */
    public function test_stale_morning_after_dawn_is_time_order(): void
    {
        $previous = ['chapter_number' => 1, 'story_time' => '重生当晚入夜', 'location' => '堂屋', 'open_promises' => [['who' => '刘桂芬', 'when' => '明早', 'what' => '交钱办手续', 'planned' => true]]];
        $night = "外头还是黑的。\n明早去厂里，我跟你一道。";
        $nightAnchors = ContentSchema::anchors($night);
        $this->assertNull(ChapterHandoff::staleMorningIssue($night, $nightAnchors, $previous, null, ['story_time' => '后半夜', 'location' => '灶间', 'open_promises' => $previous['open_promises']]));

        $dawn = "外头还是黑的。\n天边刚泛青灰，她推门进来。\n明早厂里办手续，钱不到，名额不卖。\n天已经亮透了。";
        $dawnAnchors = ContentSchema::anchors($dawn);
        $issue = ChapterHandoff::staleMorningIssue($dawn, $dawnAnchors, $previous, null, ['story_time' => '第二天清晨', 'location' => '灶间', 'open_promises' => [['who' => '刘桂芬', 'when' => '明早', 'what' => '办手续', 'planned' => true]]]);
        $this->assertSame('time_order', $issue['type']);
        $this->assertContains('p2', $issue['evidence_ids']);
        $this->assertContains('p3', $issue['evidence_ids']);

        $quoted = "天已经亮透了。\n她想起昨夜那句明早给钱。";
        $this->assertNull(ChapterHandoff::staleMorningIssue($quoted, ContentSchema::anchors($quoted), $previous, null, ['story_time' => '第二天清晨', 'location' => '灶间', 'open_promises' => []]));
        $this->assertNull(ChapterHandoff::staleMorningIssue($dawn, $dawnAnchors, null, null, null));
        $fromEnding = ChapterHandoff::staleMorningIssue($dawn, $dawnAnchors, null, '行，明早我给钱！', null);
        $this->assertSame('time_order', $fromEnding['type']);
    }

    /** 交接结构不合格时抛出，由检查记为未检查；约定最多保留五条。 */
    public function test_parse(): void
    {
        $promise = ['who' => '甲', 'when' => '明天', 'what' => '见面', 'planned' => false];
        $this->assertCount(ChapterHandoff::MAX_PROMISES, ChapterHandoff::parse(['story_time' => '傍晚', 'location' => '厂门口', 'open_promises' => array_fill(0, 7, $promise)])['open_promises']);
        $this->expectException(InvalidArgumentException::class);
        ChapterHandoff::parse(['story_time' => '傍晚', 'location' => '厂门口', 'open_promises' => [[...$promise, 'planned' => 'no']]]);
    }

    /** 上一章正式版本停在半截场面时，下一章冻结地点、上一问和比末两段更长的结尾；没有正式版本或没有上一问则为空。 */
    public function test_unfinished_opening_reads_the_formal_ending(): void
    {
        $run = ChapterGenerationRun::factory()->create();
        $run->chapter->update(['number' => 1]);
        $novel = $run->chapter->novel;
        $lines = [];
        for ($i = 1; $i <= 10; $i++) {
            $lines[] = '第'.$i.'段：周小麦把卤方按在胸口。';
        }
        $lines[2] = '第三段标记：手伸进包袱。';
        $body = implode("\n", $lines);
        $version = ChapterVersion::factory()->create(['run_id' => $run->id, 'body' => $body, 'body_hash' => hash('sha256', $body), 'character_count' => ContentSchema::count($body)]);
        $handoff = ['story_time' => '后半夜', 'location' => '周小麦床边', 'open_promises' => []];
        ChapterProgressionCheck::factory()->create(['version_id' => $version->id, 'result' => ['points' => [], 'handoff' => $handoff]]);
        $this->assertNull(ChapterHandoff::unfinishedOpening($novel, 2));
        $this->assertNull(ChapterHandoff::unfinishedOpening($novel, 1));
        $run->chapter->update(['formal_version_id' => $version->id]);
        $this->assertNull(ChapterHandoff::unfinishedOpening($novel, 2));
        $run->update(['plan_data' => ['hook_transition' => ['next_question' => '卤方能不能护住？']]]);
        $opening = ChapterHandoff::unfinishedOpening($novel->fresh(), 2);
        $this->assertSame(1, $opening['chapter_number']);
        $this->assertSame('周小麦床边', $opening['location']);
        $this->assertSame('后半夜', $opening['story_time']);
        $this->assertSame('卤方能不能护住？', $opening['question']);
        $this->assertStringContainsString('第三段标记：手伸进包袱。', $opening['ending']);
        $this->assertStringNotContainsString('第1段', $opening['ending']);
        $this->assertStringNotContainsString('第2段', $opening['ending']);

        $long = str_repeat('甲', 900).'床边收束。';
        $longVersion = ChapterVersion::factory()->create(['run_id' => $run->id, 'body' => $long, 'body_hash' => hash('sha256', $long), 'character_count' => ContentSchema::count($long)]);
        $run->chapter->update(['formal_version_id' => $longVersion->id]);
        ChapterProgressionCheck::factory()->create(['version_id' => $longVersion->id, 'result' => ['points' => [], 'handoff' => $handoff]]);
        $capped = ChapterHandoff::unfinishedOpening($novel->fresh(), 2);
        $this->assertSame(ChapterHandoff::ENDING_LIMIT, mb_strlen($capped['ending']));
        $this->assertStringEndsWith('床边收束。', $capped['ending']);

        $fallbackBody = "灯亮了。\n她还站着。";
        $fallback = ChapterGenerationRun::factory()->create(['snapshot' => ['source_chapter' => ['hook' => '章纲里的下一问']]]);
        $fallback->chapter->update(['number' => 1]);
        $fallbackVersion = ChapterVersion::factory()->create(['run_id' => $fallback->id, 'body' => $fallbackBody, 'body_hash' => hash('sha256', $fallbackBody), 'character_count' => ContentSchema::count($fallbackBody)]);
        $fallback->chapter->update(['formal_version_id' => $fallbackVersion->id]);
        ChapterProgressionCheck::factory()->create(['version_id' => $fallbackVersion->id, 'result' => ['points' => [], 'handoff' => ['story_time' => '夜里', 'location' => '床边', 'open_promises' => []]]]);
        $this->assertSame('章纲里的下一问', ChapterHandoff::unfinishedOpening($fallback->chapter->novel, 2)['question']);

        $blank = ChapterGenerationRun::factory()->create();
        $blank->update(['plan_data' => ['hook_transition' => ['next_question' => '没有地点']]]);
        $blank->chapter->update(['number' => 1]);
        $blankVersion = ChapterVersion::factory()->create(['run_id' => $blank->id, 'body' => $fallbackBody, 'body_hash' => hash('sha256', $fallbackBody), 'character_count' => ContentSchema::count($fallbackBody)]);
        $blank->chapter->update(['formal_version_id' => $blankVersion->id]);
        ChapterProgressionCheck::factory()->create(['version_id' => $blankVersion->id, 'result' => ['points' => [], 'handoff' => ['story_time' => '夜里', 'location' => '', 'open_promises' => []]]]);
        $this->assertNull(ChapterHandoff::unfinishedOpening($blank->chapter->novel, 2));
    }

    /** 细纲第一场地点必须与冻结地点逐字相同，action 要写出当场结果。 */
    public function test_opening_scene_must_stay_at_the_previous_location(): void
    {
        $opening = ['location' => '周小麦床边', 'question' => '卤方能不能护住？'];
        ChapterHandoff::assertOpeningScene(['place' => ' 周小麦床边 ', 'action' => str_repeat('演', ChapterHandoff::OPENING_ACTION_MIN)], $opening);
        try {
            ChapterHandoff::assertOpeningScene(['place' => '厂门口早点摊', 'action' => str_repeat('演', 30)], $opening);
            $this->fail('地点不符仍通过了');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringStartsWith(ChapterHandoff::BRIDGE_ERROR, $exception->getMessage());
            $this->assertStringContainsString('周小麦床边', $exception->getMessage());
            $this->assertStringContainsString('厂门口早点摊', $exception->getMessage());
        }
        $this->expectExceptionMessage('不能只在time里交代');
        ChapterHandoff::assertOpeningScene(['place' => '周小麦床边', 'action' => '她回屋了'], $opening);
    }

    /** 已保存细纲第一场对不上未完场面时，整章重写要能识别出来。 */
    public function test_opening_scene_alignment_detects_a_mismatched_first_place(): void
    {
        $opening = ['location' => '周小麦床边', 'question' => '卤方能不能护住？'];
        $aligned = ['scenes' => [['place' => '周小麦床边', 'action' => str_repeat('演', ChapterHandoff::OPENING_ACTION_MIN)]]];
        $elsewhere = ['scenes' => [['place' => '灶间', 'action' => str_repeat('演', ChapterHandoff::OPENING_ACTION_MIN)]]];
        $this->assertTrue(ChapterHandoff::openingSceneAligned($aligned, $opening));
        $this->assertFalse(ChapterHandoff::openingSceneAligned($elsewhere, $opening));
        $this->assertFalse(ChapterHandoff::openingSceneAligned(null, $opening));
    }

    /** 检查只有在前八段给出当场结果才算接住；细纲、首稿和检查指令带上地点与上一问，检查结构只在冻结后出现。 */
    public function test_bridge_issue_requires_the_opening_on_the_page(): void
    {
        $opening = ['chapter_number' => 1, 'location' => '周小麦床边', 'story_time' => '后半夜', 'question' => '卤方能不能护住？', 'ending' => '灯亮了。她还站着。'];
        $anchors = ['p1' => ['paragraph' => 1, 'text' => '灯还亮着。'], 'p9' => ['paragraph' => 9, 'text' => '早点摊前。']];
        $body = "灯还亮着。\n二。\n三。\n四。\n五。\n六。\n七。\n八。\n早点摊前。";
        $this->assertNull(ChapterHandoff::bridgeIssue(['met' => true, 'reason' => '接住了', 'evidence_ids' => ['p1', 'p9']], $anchors, $body, $opening));
        $late = ChapterHandoff::bridgeIssue(['met' => true, 'reason' => '接住了', 'evidence_ids' => ['p9']], $anchors, $body, $opening);
        $this->assertSame('dropped_opening', $late['type']);
        $this->assertSame(['p1'], $late['evidence_ids']);
        $this->assertStringContainsString('证据不在正文前8段', $late['reason']);
        $missed = ChapterHandoff::bridgeIssue(['met' => false, 'reason' => '换到了摊前', 'evidence_ids' => ['p1']], $anchors, $body, $opening);
        $this->assertStringContainsString('换到了摊前', $missed['reason']);
        $this->assertStringContainsString('卤方能不能护住？', $missed['reason']);
        $garbage = ChapterHandoff::bridgeIssue('no', $anchors, $body, $opening);
        $this->assertSame('dropped_opening', $garbage['type']);
        $this->assertSame('灯还亮着。', $garbage['evidence'][0]['quote']);

        foreach (['fine', 'draft', 'check'] as $step) {
            $text = $step === 'draft'
                ? ContentExecutionContract::draftWriting(['unfinished_opening' => $opening])
                : ContentExecutionContract::outputInstructions($step, $step === 'fine' ? ['scene_range' => ['min' => 2, 'max' => 4], 'unfinished_opening' => $opening] : ['unfinished_opening' => $opening]);
            $this->assertStringContainsString('周小麦床边', $text);
            $this->assertStringContainsString('卤方能不能护住？', $text);
        }
        $this->assertStringNotContainsString('灯亮了。她还站着。', ContentExecutionContract::draftWriting(['unfinished_opening' => $opening, 'draft_repair_slot' => 'scene_2']));
        $context = ['anchors' => $anchors, 'rules' => ['rule-1' => '不改过去'], 'findings' => ['whole-chapter' => ['type' => 'whole_chapter', 'reason' => '核对']]];
        $this->assertArrayNotHasKey('opening_bridge', ContentExecutionContract::schema(new JsonSchemaTypeFactory, 'check', $context));
        $this->assertArrayHasKey('opening_bridge', ContentExecutionContract::schema(new JsonSchemaTypeFactory, 'check', [...$context, 'unfinished_opening' => $opening]));
    }
}
