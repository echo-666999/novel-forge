<?php

namespace Tests\Unit;

use App\Services\Ai\OutlineGenerationAgent;
use App\Services\Ai\SettingDecisionAgent;
use App\Services\Ai\SettingGenerationAgent;
use App\Services\Ai\TextRequestOptions;
use App\Services\Pipeline\ContentExecutionContract;
use App\Services\Pipeline\OpeningBrief;
use App\Services\Pipeline\OutlineSchema;
use App\Services\Pipeline\ProtagonistAdvantage;
use App\Services\Pipeline\SettingSchema;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** 主角优势只加在重生或穿越的新书上：旧设定仍能解析，没有标记的请求不带新指令。 */
class ProtagonistAdvantageTest extends TestCase
{
    /** 一张合格的优势卡。
     * @return array{edge: string, enables: string, cost: string}
     */
    private function card(string $edge = '1992年三月猪肉要涨价，厂里裁临时工'): array
    {
        return ['edge' => $edge, 'enables' => '提前把肉款押给屠户', 'cost' => '记忆差一个月，押金可能打水漂'];
    }

    /** @return list<array{edge: string, enables: string, cost: string}> */
    private function cards(): array
    {
        return [$this->card(), $this->card('供销社下月停卖白糖，黑市会缺货'), $this->card('卤味方子用桂皮和老抽，这个镇还没人这么卤')];
    }

    /** 旧设定没有优势字段时原样通过；有字段时按卡片校验。 */
    public function test_old_setting_parses_and_new_cards_are_optional(): void
    {
        $setting = ['world' => ['era' => '1984', 'background' => '小镇', 'rules' => ['记忆会失准']], 'characters' => [['name' => '周小麦', 'role' => '女主', 'goal' => '护家', 'personality' => '泼辣', 'speech_style' => '账要算清楚', 'abilities' => '卤方', 'limitations' => '没本钱']],
            'tone' => ['narrative_style' => '口语', 'pov' => '第三人称', 'pacing' => '快'], 'core_conflict' => '继母夺名额', 'preserved_details' => ['卤方'], 'open_questions' => []];
        $parsed = SettingSchema::parse(json_encode($setting, JSON_UNESCAPED_UNICODE));
        $this->assertArrayNotHasKey('protagonist_advantages', $parsed);
        $this->assertSame([], ProtagonistAdvantage::cards($parsed));

        $withCards = SettingSchema::parse(json_encode([...$setting, 'protagonist_advantages' => $this->cards()], JSON_UNESCAPED_UNICODE));
        $this->assertSame($this->cards(), $withCards['protagonist_advantages']);
        $this->assertSame([], OpeningBrief::chapterItems($withCards, 4));
    }

    /** 笼统的「了解未来」、过短和重复的卡片不通过。 */
    public function test_parse_rejects_vague_or_duplicate_cards(): void
    {
        foreach ([
            [$this->card('了解未来'), $this->cards()[1], $this->cards()[2]],
            [$this->card('猪肉涨价'), $this->cards()[1], $this->cards()[2]],
            [$this->card(), $this->card(), $this->cards()[2]],
        ] as $cards) {
            try {
                ProtagonistAdvantage::parse($cards);
                $this->fail('不合格优势卡应被拒绝');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** 主题材、叠加元素或创意原文点明重生穿越才打开；普通题材不打开。 */
    public function test_applies_only_to_rebirth_or_transmigration(): void
    {
        $this->assertTrue(ProtagonistAdvantage::applies(['genre' => ['key' => 'rebirth', 'name' => '重生']], null));
        $this->assertTrue(ProtagonistAdvantage::applies(['genre' => ['key' => 'history', 'name' => '历史'], 'elements' => [['key' => 'transmigration', 'name' => '穿越']]], null));
        $this->assertTrue(ProtagonistAdvantage::applies(null, '穿到八零年代摆摊'));
        $this->assertFalse(ProtagonistAdvantage::applies(['genre' => ['key' => 'era', 'name' => '年代']], '守灯人每晚收到未来的来信。'));
        $this->assertFalse(ProtagonistAdvantage::frozen(null));
        $this->assertFalse(ProtagonistAdvantage::frozen(['story_foundation' => 'c-story-foundation-v1']));
        $this->assertTrue(ProtagonistAdvantage::frozen(['protagonist_advantage' => ProtagonistAdvantage::VERSION]));
    }

    /** 设定结构与指令随标记增减；正文协议固定文本不改。 */
    public function test_schema_and_instructions_follow_the_flag(): void
    {
        $properties = fn (bool $advantage): array => array_keys((new JsonSchemaTypeFactory)->object(SettingSchema::schema(new JsonSchemaTypeFactory, true, true, false, $advantage))->toArray()['properties']);
        $this->assertNotContains('protagonist_advantages', $properties(false));
        $this->assertContains('protagonist_advantages', $properties(true));

        $plain = new SettingGenerationAgent(TextRequestOptions::setting(0.7, true));
        $this->assertStringNotContainsString('主角优势', $plain->instructions());
        $flagged = new SettingGenerationAgent(TextRequestOptions::setting(0.7, true)->withProtagonistAdvantage(true));
        $this->assertStringContainsString('不能只写「了解未来」', $flagged->instructions());
        $this->assertStringContainsString('不另起一套爽点', $flagged->instructions());
        $decision = (new SettingDecisionAgent(TextRequestOptions::decision()->withProtagonistAdvantage(true)))->instructions();
        $this->assertStringContainsString('不要新增待答问题', $decision);

        $outline = new OutlineGenerationAgent(TextRequestOptions::setting(0.7, true));
        $this->assertStringNotContainsString('advantage_uses', $outline->instructions());
        $planned = new OutlineGenerationAgent(TextRequestOptions::setting(0.7, true)->withProtagonistAdvantage(true, ['1992年三月猪肉要涨价，厂里裁临时工']));
        $this->assertStringContainsString('advantage_uses', $planned->instructions());
        $this->assertStringContainsString('同一张后面的章节还要再填', $planned->instructions());
        $this->assertStringNotContainsString('全书只用一次', $planned->instructions());
        $this->assertStringContainsString('不是全书只用一次', $flagged->instructions());

        $this->assertStringNotContainsString('主角优势', ContentExecutionContract::instructions('draft'));
        $this->assertStringNotContainsString('主角优势', ContentExecutionContract::instructions('check'));
        $this->assertStringNotContainsString('主角优势', ContentExecutionContract::draftWriting([]));
        $this->assertStringNotContainsString('主角优势', ContentExecutionContract::outputInstructions('fine', ['scene_range' => ['min' => 2, 'max' => 4]]));
    }

    /** 同一张优势可以在很多章再用，第1章也能用；写到最后仍有卡一次都没安排过才不通过。 */
    public function test_outline_reuses_a_card_whenever_the_scene_matches(): void
    {
        $edges = array_column($this->cards(), 'edge');
        $chapter = fn (int $number, array $uses): array => ['chapter_number' => $number, 'title' => '卤摊上的第'.$number.'笔', 'summary' => '主角按旧消息进货。', 'objective' => '卖掉这一锅', 'conflict' => '肉价不对', 'hook' => '供销社的人来问',
            'progression_points' => [['change_type' => 'decision', 'subject' => '周小麦', 'before' => '还按市价进肉', 'action' => '改按三月的行情进货', 'after' => '低价囤下猪肉', 'verification' => '正文写出进货和价钱']],
            'advantage_uses' => $uses];
        $batch = ['chapters' => [$chapter(2, [$edges[0], $edges[2]]), $chapter(3, [])], 'handoff' => ['continuity_summary' => '肉已经囤下。', 'open_threads' => ['糖还没买']]];
        $parsed = OutlineSchema::parse(json_encode($batch, JSON_UNESCAPED_UNICODE), 2, 3, 8, advantageEdges: $edges);
        $this->assertSame([$edges[0], $edges[2]], $parsed['chapters'][0]['advantage_uses']);
        $this->assertArrayNotHasKey('advantage_uses', $parsed['chapters'][1]);

        $plain = $batch;
        unset($plain['chapters'][0]['advantage_uses'], $plain['chapters'][1]['advantage_uses']);
        $this->assertArrayNotHasKey('advantage_uses', OutlineSchema::parse(json_encode($plain, JSON_UNESCAPED_UNICODE), 2, 3, 8)['chapters'][0]);

        $unknown = $batch;
        $unknown['chapters'][0]['advantage_uses'] = ['知道未来'];
        try {
            OutlineSchema::parse(json_encode($unknown, JSON_UNESCAPED_UNICODE), 2, 3, 8, advantageEdges: $edges);
            $this->fail('设定里没有的优势应被拒绝');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('不在设定卡片里', $exception->getMessage());
        }
        $duplicate = $batch;
        $duplicate['chapters'][0]['advantage_uses'] = [$edges[0], $edges[0]];
        try {
            OutlineSchema::parse(json_encode($duplicate, JSON_UNESCAPED_UNICODE), 2, 3, 8, advantageEdges: $edges);
            $this->fail('同一章重复的优势应被拒绝');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('在同一章里重复了', $exception->getMessage());
        }

        $this->assertSame([], ProtagonistAdvantage::assignmentProblems($edges, [], $parsed['chapters'], 5));
        $this->assertSame([], ProtagonistAdvantage::assignmentProblems($edges, [], [$chapter(1, [$edges[0]])], 9));
        $this->assertSame([], ProtagonistAdvantage::assignmentProblems($edges, [2 => [$edges[0]]], [$chapter(4, [$edges[0]])], 6));
        $this->assertSame([], ProtagonistAdvantage::assignmentProblems($edges, [2 => $edges[0]], [$chapter(8, [$edges[1], $edges[2]])], 0));
        $this->assertStringContainsString('还有没安排过的优势', implode('；', ProtagonistAdvantage::assignmentProblems($edges, [], $parsed['chapters'], 0)));
    }

    /** 正文按本章点名的优势做选择；用上过的仍留着，没写到才补写，失手的不再当真。 */
    public function test_chapter_instructions_and_review_keep_a_miss(): void
    {
        $card = $this->card();
        $craft = $this->cards()[2];
        $draft = ContentExecutionContract::draftWriting(['advantage_card' => [$card, $craft]]);
        $this->assertStringContainsString('1992年三月猪肉要涨价', $draft);
        $this->assertStringContainsString($craft['edge'], $draft);
        $this->assertStringContainsString('后面的章节碰到还要再用', $draft);
        $this->assertStringContainsString('只写「我重生了」', $draft);
        $this->assertStringNotContainsString('1992年三月猪肉要涨价', ContentExecutionContract::draftWriting(['advantage_card' => $card, 'draft_repair_slot' => 'scene_1']));
        $hold = ProtagonistAdvantage::holdInstructions(['remaining' => [$card['edge']], 'broken' => ['供销社下月停卖白糖，黑市会缺货']], false);
        $this->assertStringContainsString('趋吉避凶', $hold);
        $this->assertStringContainsString('不要重新解释', $hold);
        $this->assertStringNotContainsString('不要在本章用掉', $hold);
        $this->assertStringNotContainsString('不要重新解释', ProtagonistAdvantage::holdInstructions(['remaining' => [$card['edge']], 'broken' => []], true));
        $this->assertStringContainsString('开篇交代照旧写来历', ProtagonistAdvantage::holdInstructions(['remaining' => [$card['edge']], 'broken' => []], true));

        $spent = ProtagonistAdvantage::parseReview(['coverage' => 'spent', 'reason' => '先按涨价进了肉', 'evidence_ids' => ['p1', 'p9']], $card, ['p1' => '段落']);
        $this->assertSame(['edge' => $card['edge'], 'coverage' => 'spent', 'reason' => '先按涨价进了肉', 'evidence' => ['p1']], $spent);
        $this->assertSame([], ProtagonistAdvantage::revisionFindings($spent));
        $missing = ProtagonistAdvantage::parseReview(['coverage' => 'missing', 'reason' => '没写', 'evidence_ids' => []], $card, []);
        $this->assertSame('protagonist_advantage', ProtagonistAdvantage::revisionFindings($missing)[0]['type']);
        $named = ['edge' => $card['edge'], 'coverage' => 'named_only', 'reason' => '只说重生了', 'evidence' => []];
        $this->assertStringContainsString('只说重生或穿越不算用掉', ProtagonistAdvantage::revisionFindings($named)[0]['reason']);
        $this->assertSame([], ProtagonistAdvantage::revisionFindings(['edge' => $card['edge'], 'coverage' => 'broken', 'reason' => '涨价晚了一个月', 'evidence' => []]));
        $reviews = ProtagonistAdvantage::parseReviews([
            ['edge' => $craft['edge'], 'coverage' => 'missing', 'reason' => '做了菜却没写出前世手艺', 'evidence_ids' => []],
            ['edge' => $card['edge'], 'coverage' => 'spent', 'reason' => '先按涨价进了肉', 'evidence_ids' => ['p1']],
        ], [$card, $craft], ['p1' => '段落']);
        $this->assertSame([$card['edge'], $craft['edge']], array_column($reviews, 'edge'));
        $this->assertSame('protagonist_advantage', ProtagonistAdvantage::revisionFindings($reviews)[0]['type']);

        $state = ProtagonistAdvantage::assess($this->cards(), [$spent, ['edge' => $this->cards()[1]['edge'], 'coverage' => 'broken'], ['edge' => $card['edge'], 'coverage' => 'spent']]);
        $this->assertSame([$card['edge'], $craft['edge']], $state['remaining']);
        $this->assertSame([$this->cards()[1]['edge']], $state['broken']);
        $this->assertSame([$card, $craft], ProtagonistAdvantage::chapterCards(['protagonist_advantages' => $this->cards()], [$card['edge'], $craft['edge']]));
        $this->assertSame($card, ProtagonistAdvantage::chapterCard(['protagonist_advantages' => $this->cards()], $card['edge']));
        $this->assertNull(ProtagonistAdvantage::chapterCard(['protagonist_advantages' => $this->cards()], ''));
    }
}
