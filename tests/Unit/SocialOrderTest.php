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
        // 设定指令写明分工：时代常理和机构职权只进社会秩序，世界规则只写本书特有的规则。
        $this->assertStringContainsString('world.rules只写本书特有的规则', SocialOrder::settingInstructions());
    }

    /** 时代资料以资料为准：同名（名称互相包含）的机构被覆盖，资料里有、设定里没有的补上；常理资料在前；称谓以资料为准；不用的词取并集。 */
    public function test_merge_reference_prefers_era_data(): void
    {
        $order = SocialOrder::parse([...self::order(), 'institutions' => [
            ['who' => '镇供销社', 'can' => '审批个体户开业', 'cannot' => '不能干涉厂内事务', 'channel' => '审批盖章'],
            ['who' => '罐头厂后勤科长', 'can' => '管厂里物资', 'cannot' => '管不了厂外', 'channel' => '卡原料'],
            ['who' => '街道干部', 'can' => '维持治安', 'cannot' => '不管厂里', 'channel' => '找派出所'],
        ]]);
        $era = ['era_norms' => ['个体户摆摊要到工商所领执照。'], 'institutions' => [
            ['who' => '供销社', 'can' => '收购农副产品、卖日用品。', 'cannot' => '没有审批、检查、处罚个体户的权力。', 'channel' => ''],
            ['who' => '工商所', 'can' => '发营业执照。', 'cannot' => '不管家务事。', 'channel' => '上门检查。'],
        ], 'address' => [['say' => '后妈', 'avoid' => '继母'], ['say' => '爸', 'avoid' => '父亲']], 'avoid_words' => ['大佬'], 'money_measure' => '块、毛、分'];
        $merged = SocialOrder::mergeReference($order, $era);
        $this->assertSame(['供销社', '罐头厂后勤科长', '街道干部', '工商所'], array_column($merged['institutions'], 'who'));
        $this->assertSame('没有审批、检查、处罚个体户的权力。', $merged['institutions'][0]['cannot']);
        $this->assertSame('审批盖章', $merged['institutions'][0]['channel']);
        $this->assertSame('个体户摆摊要到工商所领执照。', $merged['era_norms'][0]);
        $this->assertSame(['继母', '父亲'], array_column($merged['language']['address'], 'avoid'));
        $this->assertSame(['大佬', '几文'], $merged['language']['avoid_words']);
        $this->assertSame('块、毛、分', $merged['language']['money_measure']);
        $this->assertSame($merged, SocialOrder::parse($merged));
        $this->assertSame('供销社', SocialOrder::mergeReference(null, $era)['institutions'][0]['who']);
    }
}
