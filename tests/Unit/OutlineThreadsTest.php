<?php

namespace Tests\Unit;

use App\Services\Pipeline\OutlineThreads;
use PHPUnit\Framework\TestCase;

/** 多线编排：线索与章节字段宽松整理，本地检查只记提醒，正文指令写明线索、视角与短切镜头。 */
class OutlineThreadsTest extends TestCase
{
    /** 三条线索：主线、反派线、感情线。
     * @return list<array<string, string>>
     */
    private function threads(): array
    {
        return [['key' => 'A', 'name' => '卤菜起家', 'type' => 'main', 'owner' => '周小麦', 'goal' => '开成食品厂'],
            ['key' => 'B', 'name' => '钱有福卡货', 'type' => 'antagonist', 'owner' => '钱有福', 'goal' => '撤职退赔'],
            ['key' => 'C', 'name' => '与陆沉', 'type' => 'relationship', 'owner' => '陆沉', 'goal' => '定亲']];
    }

    /** 线索只保留合格条目，A 固定为主线；没有 A 时退回只有主线。 */
    public function test_parse_threads(): void
    {
        $threads = OutlineThreads::parseThreads([...$this->threads(), ['key' => 'B', 'name' => '重复', 'type' => 'sub', 'owner' => 'x', 'goal' => 'y'], ['key' => 'Z', 'name' => '越界', 'type' => 'sub', 'owner' => 'x', 'goal' => 'y'], 'bad']);
        $this->assertSame(['A', 'B', 'C'], array_column($threads, 'key'));
        $this->assertSame('卤菜起家', $threads[0]['name']);
        $this->assertSame(['A'], array_column(OutlineThreads::parseThreads([['key' => 'B', 'name' => '支线', 'type' => 'sub', 'owner' => 'x', 'goal' => 'y']]), 'key'));
        $this->assertSame(['A'], array_column(OutlineThreads::parseThreads(null), 'key'));
    }

    /** 章节字段：未知编号丢掉，没有主推线索时记为主线，视角为空时记为主角，短切镜头最多两个。 */
    public function test_parse_chapter(): void
    {
        $chapter = OutlineThreads::parseChapter(['focus' => ['Z', 'B', 'B', 'C', 'A'], 'pov' => ' 钱有福 ', 'cutaways' => [['thread' => 'C', 'content' => '陆沉在修收音机'], ['thread' => 'Z', 'content' => 'x'], ['thread' => 'A', 'content' => '第二个'], ['thread' => 'B', 'content' => '第三个']]], ['A', 'B', 'C'], '周小麦');
        $this->assertSame(['focus' => ['B', 'C'], 'pov' => '钱有福', 'cutaways' => [['thread' => 'C', 'content' => '陆沉在修收音机'], ['thread' => 'A', 'content' => '第二个']]], $chapter);
        $this->assertSame(['focus' => ['A'], 'pov' => '周小麦', 'cutaways' => []], OutlineThreads::parseChapter(null, ['A'], '周小麦'));
    }

    /** 主线独占超过四章、支线断档超过八章、非主角视角占比越界都记提醒；只报本批起的问题，每条线每批一次。 */
    public function test_issues(): void
    {
        $chapter = fn (int $number, array $focus, string $pov = '周小麦', array $cutaways = []): array => ['chapter_number' => $number, 'threads' => ['focus' => $focus, 'pov' => $pov, 'cutaways' => $cutaways]];
        $chapters = [$chapter(1, ['A', 'B']), $chapter(2, ['C']), ...array_map(fn (int $n): array => $chapter($n, ['A']), range(3, 12))];
        $issues = OutlineThreads::issues($chapters, $this->threads(), 1, '周小麦');
        $this->assertContains('第3至7章连续5章只推主线，没有别的线插进来', $issues);
        $this->assertContains('「钱有福卡货」已经9章没有出现（到第10章）', $issues);
        $this->assertContains('「与陆沉」已经9章没有出现（到第11章）', $issues);
        $this->assertCount(3, $issues);
        $this->assertSame([], OutlineThreads::issues($chapters, $this->threads(), 13, '周小麦'));
        // 短切镜头也算出场：每三章带一下反派线和感情线，就没有断档提醒。
        $mixed = array_map(fn (int $n): array => $chapter($n, ['A'], $n % 5 === 0 ? '钱有福' : '周小麦', $n % 3 === 0 ? [['thread' => 'B', 'content' => 'x'], ['thread' => 'C', 'content' => 'y']] : []), range(1, 20));
        $this->assertSame([], OutlineThreads::issues($mixed, $this->threads(), 1, '周小麦'));
        $allProtagonist = array_map(fn (int $n): array => $chapter($n, $n % 2 === 0 ? ['A', 'B'] : ['C']), range(1, 20));
        $this->assertSame(['近20章里非主角视角占0%，建议在10%至30%之间'], OutlineThreads::issues($allProtagonist, $this->threads(), 1, '周小麦'));
    }

    /** 作者为弧标了在走的线索时，主推线索不在其中记提醒；正文指令写明本弧在走的线索。 */
    public function test_arc_threads(): void
    {
        $chapters = [['chapter_number' => 6, 'threads' => ['focus' => ['C'], 'pov' => '周小麦', 'cutaways' => []]], ['chapter_number' => 7, 'threads' => ['focus' => ['A', 'C'], 'pov' => '周小麦', 'cutaways' => []]]];
        $issues = OutlineThreads::issues($chapters, $this->threads(), 6, '周小麦', [['title' => '摆摊立足', 'start' => 6, 'end' => 10, 'threads_in_play' => ['A', 'B']]]);
        $this->assertSame(['第6章主推「与陆沉」，不在作者为「摆摊立足」标的线索里'], $issues);
        $text = OutlineThreads::chapterInstructions(['focus' => ['A'], 'pov' => '周小麦', 'cutaways' => []], $this->threads(), '周小麦', 'draft', ['A', 'B']);
        $this->assertStringContainsString('作者为本弧安排在走的线索是「卤菜起家」、「钱有福卡货」，其他线索不展开。', $text);
    }

    /** 正文指令：主推与兼顾线索用名称，非主角视角写明跟着谁走，短切镜头细纲单独排场景、首稿写成短场景。 */
    public function test_chapter_instructions(): void
    {
        $plan = ['focus' => ['B', 'A'], 'pov' => '钱有福', 'cutaways' => [['thread' => 'C', 'content' => '陆沉在修收音机，听说厂门口出事。']]];
        $fine = OutlineThreads::chapterInstructions($plan, $this->threads(), '周小麦', 'fine');
        $this->assertStringContainsString('本章线索：主推「钱有福卡货」，兼顾「卤菜起家」。', $fine);
        $this->assertStringContainsString('本章视角人物是钱有福', $fine);
        $this->assertStringContainsString('短切镜头（「与陆沉」）：陆沉在修收音机，听说厂门口出事。', $fine);
        $this->assertStringContainsString('单独排一个场景', $fine);
        $this->assertStringContainsString('二百到六百字的独立短场景', OutlineThreads::chapterInstructions($plan, $this->threads(), '周小麦', 'draft'));
        $this->assertStringNotContainsString('视角人物', OutlineThreads::chapterInstructions([...$plan, 'pov' => '周小麦'], $this->threads(), '周小麦', 'draft'));
        $this->assertSame('周小麦', OutlineThreads::protagonist(['characters' => [['name' => '钱有福', 'tier' => 'antagonist'], ['name' => '周小麦', 'tier' => 'protagonist']]]));
        $this->assertSame('林澈', OutlineThreads::protagonist(['characters' => [['name' => '林澈']]]));
    }
}
