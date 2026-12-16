<?php

namespace Tests\Unit;

use App\Services\Pipeline\StorySummaries;
use PHPUnit\Framework\TestCase;

/** 单元与卷摘要的指令：按输入顺序写，结束时已办完的事不再写成未办。 */
class StorySummaryInstructionsTest extends TestCase
{
    /** 单元按章号顺序，卷按单元顺序；结束处境和未了事项不得加强语气或保留已办完的事。 */
    public function test_instructions_keep_order_and_only_unfinished_items(): void
    {
        $unit = StorySummaries::instructions('unit');
        $this->assertStringContainsString('不得把较小章号的事挪到较大章号之后', $unit);
        $this->assertStringContainsString('优先写清最后一章的结果，前面每一章最多一句', $unit);
        $this->assertStringContainsString('单元最后一章', $unit);
        $this->assertStringContainsString('以输入的最后一章（卷则是最后一个单元）为准', $unit);
        $this->assertStringContainsString('总本钱、赊账和另一笔欠款不要并成同一笔', $unit);
        $this->assertStringContainsString('不得写成已经办成或已经掌握', $unit);
        $this->assertStringContainsString('正文与规划不同时以正文为准', $unit);

        $volume = StorySummaries::instructions('volume');
        $this->assertStringContainsString('不得把前面单元的事挪到后面单元之后', $volume);
        $this->assertStringContainsString('卷最后一个单元', $volume);
        $this->assertStringNotContainsString('chapters的number', $volume);
    }

    /** 请求正文把同一条约束放在冻结输入旁边。 */
    public function test_prompt_repeats_the_ending_constraint_beside_the_input(): void
    {
        $prompt = StorySummaries::prompt(
            ['scope' => 'unit', 'start' => 1, 'end' => 2, 'title' => '开端'],
            ['chapters' => [['number' => 1, 'events' => ['先发生']], ['number' => 2, 'events' => ['后发生']]]],
        );

        $this->assertStringContainsString('按输入顺序写', $prompt);
        $this->assertStringContainsString('已经办完的不要再写成未办', $prompt);
        $this->assertStringContainsString('未了事项以最后一章为准', $prompt);
        $this->assertStringContainsString('不要既写已经交上或已经拿到，又写还要去交、还要去递', $prompt);
        $json = strpos($prompt, '冻结输入 JSON：');
        $this->assertNotFalse($json);
        $this->assertLessThan($json, strpos($prompt, '已经办完的不要再写成未办'));
        $this->assertStringContainsString('"number":1', $prompt);
        $this->assertLessThan(strpos($prompt, '"number":2'), strpos($prompt, '"number":1'));
    }

    /** 未了事项再对照范围末尾，不把已经办完的事从前面章节里捡回来。 */
    public function test_prompt_repeats_the_closing_chapters_after_the_input(): void
    {
        $prompt = StorySummaries::prompt(
            ['scope' => 'unit', 'start' => 1, 'end' => 4, 'title' => '开端'],
            ['chapters' => [
                ['number' => 1, 'events' => ['先发生']],
                ['number' => 2, 'events' => ['接着发生']],
                ['number' => 3, 'events' => ['材料已交']],
                ['number' => 4, 'events' => ['拿到回执']],
            ]],
        );
        $closing = strpos($prompt, '未了事项若与这些事冲突');
        $this->assertNotFalse($closing);
        $tail = substr($prompt, $closing);
        $this->assertStringContainsString('"number":2', $tail);
        $this->assertStringContainsString('"number":4', $tail);
        $this->assertStringNotContainsString('"number":1', $tail);
    }
}
