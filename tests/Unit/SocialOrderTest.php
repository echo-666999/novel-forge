<?php

namespace Tests\Unit;

use App\Services\Pipeline\SocialOrder;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** 社会秩序：宽松整理、条数下限与并入检查规则目录。 */
class SocialOrderTest extends TestCase
{
    /** 测试夹具：三条常理、三个职权。
     * @return array<string, mixed>
     */
    public static function order(): array
    {
        return [
            'era_norms' => ['分家多是兄弟分灶，父母通常留在老宅或跟一个儿子过。', '个体户要到工商所领执照。', '国营厂的人事由厂里定。'],
            'institutions' => [
                ['who' => '罐头厂后勤科长', 'can' => '管厂里的原料、劳保用品和食堂。', 'cannot' => '管不了厂外的个体户，不能罚款或没收摊子。', 'channel' => '托熟人向工商所举报，或卡厂里的原料。'],
                ['who' => '工商所', 'can' => '发执照、查无照经营。', 'cannot' => '不管家务事。', 'channel' => '按规定上门检查。'],
                ['who' => '街道居委会', 'can' => '调解邻里、开证明。', 'cannot' => '不能罚款。', 'channel' => '找家长谈话。'],
            ],
            'language' => ['address' => [['say' => '后妈', 'avoid' => '继母']], 'avoid_words' => ['几文'], 'money_measure' => '元角分，斤两'],
        ];
    }

    /** 文字去空白、空项丢掉、多余字段丢掉；常理或职权不足三条时整份不合格。 */
    public function test_parse_is_lenient_but_requires_minimums(): void
    {
        $order = self::order();
        $order['era_norms'][] = '  ';
        $order['institutions'][] = ['who' => '派出所', 'can' => '', 'cannot' => 'x', 'channel' => 'y'];
        $order['institutions'][0]['extra'] = 1;
        $parsed = SocialOrder::parse($order);
        $this->assertCount(3, $parsed['era_norms']);
        $this->assertCount(3, $parsed['institutions']);
        $this->assertSame(['who', 'can', 'cannot', 'channel'], array_keys($parsed['institutions'][0]));
        $this->assertSame([['say' => '后妈', 'avoid' => '继母']], $parsed['language']['address']);
        $this->expectException(InvalidArgumentException::class);
        SocialOrder::parse([...$order, 'era_norms' => ['只有一条']]);
    }

    /** 职权边界与常理并入规则目录；没有社会秩序的设定不加规则。 */
    public function test_rules_join_the_catalog(): void
    {
        $rules = SocialOrder::rules(['social_order' => SocialOrder::parse(self::order())]);
        $this->assertSame('罐头厂后勤科长——职权内：管厂里的原料、劳保用品和食堂；职权外：管不了厂外的个体户，不能罚款或没收摊子；施压渠道：托熟人向工商所举报，或卡厂里的原料。', $rules['social-1']);
        $this->assertSame('分家多是兄弟分灶，父母通常留在老宅或跟一个儿子过。', $rules['norm-1']);
        $this->assertSame([], SocialOrder::rules(['world' => []]));
    }
}
