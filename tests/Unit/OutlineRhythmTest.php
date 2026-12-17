<?php

namespace Tests\Unit;

use App\Services\Pipeline\OutlineRhythm;
use App\Services\Pipeline\OutlineSchema;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tests\Feature\B03OutlineTest;

/** 爽点节奏：类型来源、结构校验、节奏提醒与正文要求。 */
class OutlineRhythmTest extends TestCase
{
    /** 有题材包时用题材包的爽点类型并补上笑点与危机解除，没有时用默认列表。 */
    public function test_config_takes_payoff_types_from_genre_pack(): void
    {
        $this->assertSame(OutlineRhythm::DEFAULT_TYPES, OutlineRhythm::config([])['payoff_types']);
        $types = OutlineRhythm::config(['story_profile' => ['genre' => ['content' => ['payoff_types' => [['name' => '打脸仇人', 'weight' => 30], ['name' => '笑点', 'weight' => 5]]]]]])['payoff_types'];
        $this->assertSame(['打脸仇人', '笑点', '危机解除'], $types);
        $this->assertNull(OutlineRhythm::frozen(['payoff_rhythm' => ['version' => 'old', 'payoff_types' => []]]));
    }

    /** 类型不在冻结列表或缺字段时整批不合格；模型多给的无用字段丢掉，不算不合格。 */
    public function test_parse_rejects_unknown_values(): void
    {
        $rhythm = OutlineRhythm::config([]);
        $valid = ['payoff' => ['type' => '打脸', 'size' => 'medium', 'description' => ' 当众打脸 '], 'emotional_peak' => '她笑了', 'hook_type' => 'crisis'];
        $this->assertSame('当众打脸', OutlineRhythm::parse($valid, $rhythm, 1)['payoff']['description']);
        $this->assertSame(OutlineRhythm::parse($valid, $rhythm, 1), OutlineRhythm::parse([...$valid, 'extra' => 1, 'payoff' => [...$valid['payoff'], 'size_note' => '']], $rhythm, 1));
        foreach ([[...$valid, 'hook_type' => 'cliff'], ['payoff' => ['type' => '打脸', 'size' => 'medium'], 'emotional_peak' => '她笑了', 'hook_type' => 'crisis'], ['payoff' => [...$valid['payoff'], 'type' => '修仙'], 'emotional_peak' => '', 'hook_type' => 'crisis']] as $bad) {
            try {
                OutlineRhythm::parse($bad, $rhythm, 3);
                $this->fail('应拒绝');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('第3章', $exception->getMessage());
            }
        }
    }

    /** 只报告本批起的问题：没有兑现且没有情绪峰值、无兑现超过三成。 */
    public function test_issues_report_only_current_batch(): void
    {
        $chapter = fn (int $number, string $type, string $size, string $hook, string $peak = '有'): array => ['chapter_number' => $number,
            'rhythm' => ['payoff' => ['type' => $type, 'size' => $size, 'description' => ''], 'emotional_peak' => $peak, 'hook_type' => $hook]];
        $chapters = [$chapter(1, '打脸', 'medium', 'crisis'), $chapter(2, 'none', 'small', 'twist', ''), $chapter(3, 'none', 'small', 'crisis'), $chapter(4, '甜', 'large', 'emotion')];
        $issues = OutlineRhythm::issues($chapters, 2);
        $this->assertContains('第2章既没有兑现点也没有情绪最高点', $issues);
        $this->assertContains('本批3章里有2章没有兑现点，超过三成', $issues);
        $this->assertSame([], OutlineRhythm::issues($chapters, 5));
    }

    /** 正文要求写出兑现场面与情绪峰值；没有兑现点时只写情绪与钩子。 */
    public function test_chapter_instructions(): void
    {
        $text = OutlineRhythm::chapterInstructions(['payoff' => ['type' => '打脸', 'size' => 'medium', 'description' => '她当众念出账单。'], 'emotional_peak' => '继母拍大腿哭', 'hook_type' => 'twist']);
        $this->assertStringContainsString('本章兑现点（中兑现·打脸）：她当众念出账单。', $text);
        $this->assertStringContainsString('本章情绪最高点：继母拍大腿哭。', $text);
        $this->assertStringContainsString('章末钩子类型：反转。', $text);
        $this->assertStringNotContainsString('兑现点', OutlineRhythm::chapterInstructions(['payoff' => ['type' => 'none', 'size' => 'small', 'description' => ''], 'emotional_peak' => '', 'hook_type' => 'crisis']));
    }

    /** 兑现点检查结论：引用解析为原文，未知段落或未知结论被拒绝（由检查步骤记为未检查）。 */
    public function test_parse_review(): void
    {
        $anchors = ['p1' => ['paragraph' => 1, 'text' => '她把账本拍在桌上。']];
        $review = OutlineRhythm::parseReview(['delivery' => 'delivered', 'reason' => ' 写足了 ', 'evidence_ids' => ['p1']], $anchors);
        $this->assertSame(['delivered', '写足了', '她把账本拍在桌上。'], [$review['delivery'], $review['reason'], $review['evidence'][0]['quote']]);
        foreach ([['delivery' => 'great', 'reason' => '', 'evidence_ids' => []], ['delivery' => 'missing', 'reason' => '', 'evidence_ids' => ['p9']], null] as $bad) {
            try {
                OutlineRhythm::parseReview($bad, $anchors);
                $this->fail('应拒绝');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** 主要转折间隔超过二十五章（含开篇和结尾两端）记提醒。 */
    public function test_turning_point_gaps(): void
    {
        $roadmap = ['major_turning_points' => [['chapter_number' => 10, 'change' => 'a'], ['chapter_number' => 60, 'change' => 'b'], ['chapter_number' => 80, 'change' => 'c']]];
        $this->assertSame(['全书走向第11至60章之间50章没有主要转折，宏观目标容易拖太久，建议在中间安排一次目标达成或改变', '全书走向第81至120章之间40章没有主要转折，宏观目标容易拖太久，建议在中间安排一次目标达成或改变'],
            OutlineRhythm::turningPointIssues($roadmap, 120));
        $this->assertCount(1, OutlineRhythm::turningPointIssues($roadmap, 100));
        $this->assertSame([], OutlineRhythm::turningPointIssues(['major_turning_points' => [['chapter_number' => 20], ['chapter_number' => 40]]], 60));
    }

    /** 推进点口径第二版：冻结的计划接受兑现与情绪立场两种变化类型，旧计划仍拒绝。 */
    public function test_reader_change_types(): void
    {
        $batch = B03OutlineTest::batch(1, 10, 10, false);
        $batch['chapters'][0]['progression_points'][0]['change_type'] = 'payoff';
        $this->assertSame('payoff', OutlineSchema::parse(json_encode($batch), 1, 10, 10, readerPoints: true)['chapters'][0]['progression_points'][0]['change_type']);
        $this->expectException(InvalidArgumentException::class);
        OutlineSchema::parse(json_encode($batch), 1, 10, 10);
    }

    /** 新计划带手段列表：不在列表里的手段记为空；连续十章同一手段超过三章时提醒一次；正文要求写明本章手段。 */
    public function test_devices_are_parsed_checked_and_fed_to_chapters(): void
    {
        $rhythm = OutlineRhythm::config([]);
        $this->assertSame(OutlineRhythm::DEFAULT_DEVICES, $rhythm['devices']);
        $valid = ['payoff' => ['type' => '打脸', 'size' => 'medium', 'description' => '当众打脸'], 'emotional_peak' => '她笑了', 'hook_type' => 'crisis'];
        $this->assertSame('算账', OutlineRhythm::parse([...$valid, 'device' => '算账'], $rhythm, 1)['device']);
        $this->assertSame('', OutlineRhythm::parse([...$valid, 'device' => '修仙'], $rhythm, 1)['device']);
        $this->assertArrayNotHasKey('device', OutlineRhythm::parse($valid, ['version' => OutlineRhythm::VERSION, 'payoff_types' => OutlineRhythm::DEFAULT_TYPES], 1));
        $hooks = array_keys(OutlineRhythm::HOOK_TYPES);
        $chapters = array_map(fn (int $number): array => ['chapter_number' => $number, 'rhythm' => [...$valid, 'hook_type' => $hooks[$number % 5], 'device' => $number % 2 === 0 ? '算账' : '人情']], range(1, 10));
        $issues = array_values(array_filter(OutlineRhythm::issues($chapters, 1), fn (string $issue): bool => str_contains($issue, '手段')));
        $this->assertSame(['第1至7章有4章靠「人情」解决冲突，超过3章，换别的手段', '第1至8章有4章靠「算账」解决冲突，超过3章，换别的手段'], $issues);
        $this->assertStringContainsString('本章主角主要靠「算账」解决冲突', OutlineRhythm::chapterInstructions([...$valid, 'device' => '算账']));
        $this->assertStringContainsString('device写本章主角主要靠什么解决冲突', OutlineRhythm::instructions($rhythm));
    }

    /** 铺垫起点只在新书节奏配置里出现：间隔超过十五章记提醒，填错或旧计划都不当不合格。 */
    public function test_setup_chapter_is_optional_and_only_reminds(): void
    {
        $rhythm = OutlineRhythm::config([], true);
        $this->assertSame(OutlineRhythm::PAYOFF_GAP_CHAPTERS, $rhythm['setup_gap']);
        $this->assertArrayNotHasKey('setup_gap', OutlineRhythm::config([]));
        $valid = ['payoff' => ['type' => '打脸', 'size' => 'small', 'description' => '当众打脸', 'setup_chapter' => 1], 'emotional_peak' => '她笑了', 'hook_type' => 'crisis'];
        $this->assertSame(1, OutlineRhythm::parse($valid, $rhythm, 20)['payoff']['setup_chapter']);
        $this->assertArrayNotHasKey('setup_chapter', OutlineRhythm::parse($valid, OutlineRhythm::config([]), 20)['payoff']);
        $late = $valid;
        $late['payoff']['setup_chapter'] = 20;
        $this->assertArrayNotHasKey('setup_chapter', OutlineRhythm::parse($late, $rhythm, 20)['payoff']);
        $chapter = ['chapter_number' => 20, 'rhythm' => OutlineRhythm::parse($valid, $rhythm, 20)];
        $this->assertSame(['第20章的兑现从第1章铺垫，隔了19章，超过15章'], OutlineRhythm::issues([$chapter], 20));
        $this->assertStringContainsString('setup_chapter', OutlineRhythm::instructions($rhythm));
        $this->assertStringNotContainsString('setup_chapter', OutlineRhythm::instructions(OutlineRhythm::config([])));
    }
}
