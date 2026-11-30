<?php

namespace Tests\Unit;

use App\Services\Pipeline\EmotionPalette;
use PHPUnit\Framework\TestCase;

/** 情绪调色：检查记录宽松整理，本地判断情绪单一和长期不外放，提醒写进下一章细纲与首稿。 */
class EmotionPaletteTest extends TestCase
{
    /** 不合格条目丢掉，最多六条。 */
    public function test_parse(): void
    {
        $entry = ['who' => '沈砚之', 'emotion' => 'anger', 'outward' => true];
        $parsed = EmotionPalette::parse([$entry, ['who' => '', 'emotion' => 'joy', 'outward' => true], ['who' => '韩知白', 'emotion' => 'bored', 'outward' => false], ...array_fill(0, 7, $entry)]);
        $this->assertCount(EmotionPalette::MAX_ENTRIES, $parsed);
        $this->assertSame([], EmotionPalette::parse('bad'));
        $this->assertSame('沈砚之怒（外放）、韩知白惧', EmotionPalette::summary([$entry, ['who' => '韩知白', 'emotion' => 'fear', 'outward' => false]]));
    }

    /** 上一章只有一种情绪提醒换色；连续五章都有记录且没有外放的喜怒哀惧惊时提醒外放；记录不全不提醒。 */
    public function test_assess(): void
    {
        $quiet = [['who' => '沈砚之', 'emotion' => 'fear', 'outward' => false], ['who' => '方员外', 'emotion' => 'other', 'outward' => true]];
        $records = array_fill_keys(range(1, 5), $quiet);
        $this->assertSame(['近5章没有一处外放的喜怒哀惧惊，本章至少让一个人物把情绪外放出来（笑出声、拍桌子、掉眼泪、吓一跳），写出身体反应和旁人的反应'], EmotionPalette::assess($records, 6));
        $records[5] = [['who' => '沈砚之', 'emotion' => 'joy', 'outward' => true]];
        $this->assertSame(['上一章情绪单一（只有喜），本章换一种情绪色彩，至少写出两种情绪的起伏'], EmotionPalette::assess($records, 6));
        unset($records[2]);
        $records[5] = $quiet;
        $this->assertSame([], EmotionPalette::assess($records, 6));
        $this->assertSame([], EmotionPalette::assess([], 2));
        $this->assertStringContainsString('情绪调色：上一章', EmotionPalette::planInstructions(['上一章情绪单一（只有喜）']));
        $this->assertSame('', EmotionPalette::planInstructions([]));
    }
}
