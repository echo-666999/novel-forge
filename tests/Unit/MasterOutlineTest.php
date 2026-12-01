<?php

namespace Tests\Unit;

use App\Services\Pipeline\MasterOutline;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** 全书大纲：分卷首尾衔接覆盖全书，弧不合格时整卷作为一个弧；缺总纲或分卷时整份不合格。 */
class MasterOutlineTest extends TestCase
{
    /** 一份合格的全书大纲。
     * @return array<string, mixed>
     */
    private function data(array $volumes): array
    {
        return ['whole_story_summary' => '主线', 'ending_direction' => '结局', 'protagonist_arc' => '成长', 'major_turning_points' => [['chapter_number' => 10, 'change' => '转折'], ['chapter_number' => 99, 'change' => '越界丢掉']], 'volumes' => $volumes];
    }

    /** 卷。 */
    private function volume(int $start, int $end, array $arcs = []): array
    {
        return ['title' => '卷'.$start, 'start' => $start, 'end' => $end, 'goal' => '目标', 'opponent' => '对手', 'climax' => '高潮', 'ending_state' => '卷末', 'arcs' => $arcs];
    }

    public function test_volumes_are_stitched_and_arcs_fall_back(): void
    {
        $arc = ['title' => '弧', 'start' => 1, 'end' => 12, 'goal' => 'g', 'turning_point' => 't', 'climax' => 'c', 'ending_state' => 'e'];
        $parsed = MasterOutline::parse(json_encode($this->data([$this->volume(18, 30), $this->volume(1, 15, [$arc, [...$arc, 'start' => 14, 'end' => 15], ['title' => '坏弧']])])), 40, false, false);
        $this->assertSame([[1, 15], [16, 40]], array_map(fn (array $volume): array => [$volume['start'], $volume['end']], $parsed['volumes']));
        $this->assertSame([[1, 12], [13, 15]], array_map(fn (array $arc): array => [$arc['start'], $arc['end']], $parsed['volumes'][0]['arcs']));
        $this->assertSame([[16, 40]], array_map(fn (array $arc): array => [$arc['start'], $arc['end']], $parsed['volumes'][1]['arcs']));
        $this->assertSame([10], array_column($parsed['roadmap']['major_turning_points'], 'chapter_number'));
        $this->assertSame(4, MasterOutline::volumeCount(120));
        $this->assertSame(1, MasterOutline::volumeCount(10));
        $this->assertSame(MasterOutline::MAX_VOLUMES, MasterOutline::volumeCount(1000));
    }

    public function test_missing_volumes_or_summary_is_rejected(): void
    {
        foreach ([$this->data([]), [...$this->data([$this->volume(1, 40)]), 'protagonist_arc' => ' ']] as $bad) {
            try {
                MasterOutline::parse(json_encode($bad), 40, false, false);
                $this->fail('应拒绝');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
