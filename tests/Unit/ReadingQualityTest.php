<?php

namespace Tests\Unit;

use App\Services\Pipeline\ReadingQuality;
use PHPUnit\Framework\TestCase;

/** 阅读体验分数：两维都偏低才重写一次，缺分或只低一维都不重写。 */
class ReadingQualityTest extends TestCase
{
    public function test_rewrite_needs_both_payoff_and_emotion_at_or_below_two(): void
    {
        $low = ['scores' => ['payoff' => 2, 'emotion' => 1], 'top_fix' => '把对峙写长'];
        $this->assertTrue(ReadingQuality::needsRewrite($low));
        $this->assertFalse(ReadingQuality::needsRewrite(['scores' => ['payoff' => 1, 'emotion' => 3], 'top_fix' => '']));
        $this->assertFalse(ReadingQuality::needsRewrite(['scores' => ['payoff' => 1], 'top_fix' => '']));
        $this->assertFalse(ReadingQuality::needsRewrite(null));
        $this->assertStringContainsString('爽感2、情绪1', ReadingQuality::rewriteFinding($low)['reason']);
        $this->assertStringContainsString('把对峙写长', ReadingQuality::rewriteFinding($low)['reason']);
        $this->assertStringContainsString('不改已有情节和事实', ReadingQuality::rewriteFinding($low)['reason']);
    }
}
