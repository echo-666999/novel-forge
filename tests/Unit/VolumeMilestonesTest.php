<?php

namespace Tests\Unit;

use App\Services\Pipeline\VolumeMilestones;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** 卷与弧的落点：大纲批次的本地提醒、正文的落点判定与检查结果整理。 */
class VolumeMilestonesTest extends TestCase
{
    /** 本批内结束的弧没有大兑现、本批写到卷末而最后三章没有中兑现以上时提醒；有大兑现或未写到弧末时不提醒。 */
    public function test_outline_issues_for_arc_and_volume_end(): void
    {
        $plan = ['volume_number' => 1, 'current_volume' => ['title' => '穷主簿', 'start' => 1, 'end' => 10, 'ending_state' => '保住主簿之位。', 'arcs' => [
            ['title' => '清旧账', 'start' => 1, 'end' => 5, 'climax' => '当堂对账。'],
            ['title' => '保官位', 'start' => 6, 'end' => 10, 'climax' => '上官改口'],
        ]]];
        $chapters = array_map(fn (int $number): array => ['chapter_number' => $number, 'rhythm' => ['payoff' => ['type' => '打脸', 'size' => 'small']]], range(1, 10));
        $issues = VolumeMilestones::outlineIssues($chapters, $plan, 1, 10);
        $this->assertSame([
            '第1卷「穷主簿」的弧「清旧账」（第1至5章）没有安排大兑现，弧高潮「当堂对账」落空',
            '第1卷「穷主簿」的弧「保官位」（第6至10章）没有安排大兑现，弧高潮「上官改口」落空',
            '第1卷「穷主簿」最后3章（第8至10章）没有中兑现或大兑现，卷末处境「保住主簿之位」容易写不到位',
        ], $issues);

        $chapters[2]['rhythm']['payoff']['size'] = 'large';
        $chapters[8]['rhythm']['payoff']['size'] = 'large';
        $this->assertSame([], VolumeMilestones::outlineIssues($chapters, $plan, 1, 10));
        // 本批没写到弧末，不判断；本卷前批章纲缺失时也不判断，避免误报。
        $this->assertSame([], VolumeMilestones::outlineIssues(array_slice($chapters, 0, 4), $plan, 1, 4));
        $this->assertSame([], VolumeMilestones::outlineIssues(array_slice($chapters, 5), $plan, 6, 10));
        // 兑现类型为 none 时尺寸不算数。
        $chapters[8]['rhythm']['payoff']['type'] = 'none';
        $this->assertCount(2, VolumeMilestones::outlineIssues($chapters, $plan, 6, 10));
        $this->assertSame([], VolumeMilestones::outlineIssues($chapters, [], 1, 10));
    }

    /** 卷末优先按卷算，其次弧末；中间章节和缺少结束状态时不算。 */
    public function test_milestone_prefers_volume(): void
    {
        $structure = ['volume' => ['title' => '卷一', 'end' => 10, 'ending_state' => '卷末处境'], 'arc' => ['title' => '弧二', 'end' => 10, 'ending_state' => '弧末处境']];
        $this->assertSame(['scope' => 'volume', 'title' => '卷一', 'ending_state' => '卷末处境'], VolumeMilestones::milestone($structure, 10));
        $structure['volume']['end'] = 20;
        $this->assertSame('arc', VolumeMilestones::milestone($structure, 10)['scope']);
        $this->assertNull(VolumeMilestones::milestone($structure, 9));
        $this->assertNull(VolumeMilestones::milestone(null, 10));
        $structure['arc']['ending_state'] = ' ';
        $this->assertNull(VolumeMilestones::milestone($structure, 10));
    }

    /** 检查结果宽松整理：多余字段与未知段落丢掉；结论不在允许范围时报错，由调用方记为未检查。 */
    public function test_parse_review(): void
    {
        $anchors = ['p1' => ['paragraph' => 1, 'text' => '他把印信交了回来。']];
        $review = VolumeMilestones::parseReview(['achievement' => 'reached', 'reason' => ' 写到了 ', 'evidence_ids' => ['p1', 'p1', 'p9', 3], 'extra' => true], $anchors);
        $this->assertSame(['achievement' => 'reached', 'reason' => '写到了', 'evidence' => [['paragraph' => 1, 'quote' => '他把印信交了回来。']]], $review);
        $this->expectException(InvalidArgumentException::class);
        VolumeMilestones::parseReview(['achievement' => 'done', 'reason' => ''], $anchors);
    }
}
