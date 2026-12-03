<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** 内置时代资料：设定里"社会秩序"的事实依据。作者可在"题材与文风"后台修改、停用或另建。 */
return new class extends Migration
{
    /** 内置时代资料：标识 => [名称, 说明, 内容]。 */
    private const ERAS = [
        'cn_1980s_town' => ['1980年代中国小镇', '改革开放初期（约1980—1986年）的县城与乡镇：个体户刚放开，国营单位为主，票证逐步取消。', [
            'era_norms' => [
                '个体户刚放开不久，做小买卖的人常被看不起，也有人眼红；摆摊要到工商所领营业执照。',
                '国营单位的正式工是铁饭碗；子女可以顶替父母进厂（"顶替""接班"），转正名额由厂里定，很难得。',
                '分家多是兄弟之间分灶分屋，父母一般留在老宅或跟一个儿子过；没出嫁的女儿一般跟着父母住。',
                '家里大事由父亲或长辈拍板，亲戚、邻居会来说和；家丑不外扬，但镇上闲话传得很快。',
                '买粮、在外面吃饭还要粮票；肉、油等副食的票证正在逐步取消。',
                '住房多由单位分配，工资按级别发，普通工人一个月三四十块钱。',
                '结婚讲究彩礼和"三转一响"（自行车、缝纫机、手表、收音机）。',
                '遇到纠纷先找单位领导或居委会调解，打官司的人很少。',
            ],
            'institutions' => [
                ['who' => '工商所', 'can' => '给个体户发营业执照，查无照经营和投机倒把，可以罚款、没收货物。', 'cannot' => '管不了国营厂的内部事务，也不管家务事。', 'channel' => '按规定上门检查，接到举报就来查。'],
                ['who' => '税务所', 'can' => '给个体户登记纳税、收营业税。', 'cannot' => '不发执照，不能没收摊子。', 'channel' => '上门查账、催缴税款。'],
                ['who' => '卫生防疫站', 'can' => '食品摊要办卫生许可证，从业的人要体检；查卫生不合格可以责令整改。', 'cannot' => '不管执照和价格。', 'channel' => '卫生检查。'],
                ['who' => '派出所', 'can' => '管户口和治安，处理打架、偷盗。', 'cannot' => '不管买卖、执照和家里分家的事。', 'channel' => '有人报警才出面。'],
                ['who' => '镇政府', 'can' => '管全镇的事，定集市和摆摊的地方。', 'cannot' => '一般不直接管某一个摊子的买卖。', 'channel' => '开会、发通知，让工商所等部门去办。'],
                ['who' => '居委会', 'can' => '调解邻里和家庭纠纷，开户口、身份之类的证明。', 'cannot' => '不能罚款、没收东西，也不能决定分家。', 'channel' => '上门做工作，或者向当事人的单位反映。'],
                ['who' => '国营厂的厂长和科室干部', 'can' => '管本厂的人事、生产、物资和厂门以内的地方。', 'cannot' => '管不了厂外的个体户和镇上的事。', 'channel' => '在厂里卡物资、给本厂职工穿小鞋，或者托关系向工商所、税务所举报。'],
                ['who' => '供销社', 'can' => '收购农副产品、卖日用品，个体户可以从这里批发进货。', 'cannot' => '没有审批、检查、处罚个体户的权力。', 'channel' => '不卖货给你，或者抬价。'],
                ['who' => '国营饭店经理', 'can' => '管饭店的经营、员工和后厨。', 'cannot' => '管不了外面的个体户。', 'channel' => '不卖原料给你，或者在行里说闲话。'],
                ['who' => '家族长辈', 'can' => '分家时做见证，说和家里的矛盾。', 'cannot' => '没有强制力。', 'channel' => '在家族里说话，用辈分压人。'],
            ],
            'address' => [
                ['say' => '后妈', 'avoid' => '继母'],
                ['say' => '爸、爹', 'avoid' => '父亲'],
                ['say' => '同志、师傅', 'avoid' => '先生、女士'],
                ['say' => '摊主、个体户', 'avoid' => '老板'],
            ],
            'avoid_words' => ['几文', '两银子', '大佬', '打工人', '内卷'],
            'money_measure' => '钱说块、毛、分（书面写元、角、分）；称重说斤、两；长度说尺、寸。',
        ]],
    ];

    public function up(): void
    {
        $now = now();
        foreach (self::ERAS as $key => [$name, $description, $content]) {
            if (DB::table('story_presets')->where('kind', 'era')->where('key', $key)->exists()) {
                continue;
            }
            DB::table('story_presets')->insert(['kind' => 'era', 'key' => $key, 'name' => $name, 'description' => $description,
                'content' => json_encode($content, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'is_builtin' => true, 'version' => 1, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        DB::table('story_presets')->where('kind', 'era')->whereIn('key', array_keys(self::ERAS))->where('is_builtin', true)->delete();
    }
};
