<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** 再补八个内置题材包。已有同键不覆盖，已建书的冻结副本不受影响。 */
return new class extends Migration
{
    /** @var array<string, array{0: string, 1: string, 2: array<string, mixed>}> */
    private const GENRES = [
        'apocalypse' => ['末世', '秩序垮了之后，靠物资、判断和身边的人活下去', [
            'core_promise' => '秩序已经垮了，主角靠物资、判断和身边的人活下去，并给自己人留出一块能站住的地方。',
            'payoff_types' => [['name' => '活过一关', 'weight' => 30], ['name' => '物资到手', 'weight' => 25], ['name' => '护住同伴', 'weight' => 20], ['name' => '打脸抢夺者', 'weight' => 15], ['name' => '据点站住', 'weight' => 10]],
            'beat_template' => '灾变当前 → 抢到第一批物资 → 有人来抢或规则变了 → 付出代价守住 → 看见下一处能去的地方',
            'world_rules_hints' => '缺的东西、危险和据点规矩要具体；变强或活下来都要有代价，不能凭空刷新物资。',
            'archetypes' => ['一起逃的同伴', '占着物资的人', '还想维持旧规矩的人', '只顾自己的幸存者'],
            'taboos' => ['末世没有匮乏', '主角对谁都无私到底', '危险只在旁白里出现'],
            'default_style' => 'passionate',
            'opening_checklist' => ['灾变已经发生了什么', '主角手里还剩什么', '他必须马上护住的人'],
        ]],
        'interstellar' => ['星际', '在舰船和星球之间，靠见识和选择站稳', [
            'core_promise' => '在舰船、星球和远距离的规矩之间，主角用见识和选择站稳，并看见这套秩序真正的代价。',
            'payoff_types' => [['name' => '航路破局', 'weight' => 30], ['name' => '技术或情报得手', 'weight' => 25], ['name' => '身份抉择', 'weight' => 20], ['name' => '绝境求生', 'weight' => 15], ['name' => '阵营翻盘', 'weight' => 10]],
            'beat_template' => '离港或坠局 → 用已知规则应付第一关 → 航路或阵营比想象的更冷 → 付出代价破局 → 看见更大的星图',
            'world_rules_hints' => '只交代本章用得着的舰船、星球和规矩；跃迁、资源和职权要有限制。',
            'archetypes' => ['掌船的人', '比主角更懂星图的人', '被航路牵连的普通人', '不肯说全的知情者'],
            'taboos' => ['大段星系说明', '跃迁没有代价', '用地球口语硬套全部星际制度'],
            'default_style' => 'rigorous',
            'opening_checklist' => ['主角在哪艘船或哪颗星球上', '眼前马上要发生的航行或冲突', '他能用的技术和限制'],
        ]],
        'household' => ['宅斗', '在宅门里把人、脸面和日子一点点争回来', [
            'core_promise' => '在宅门和礼法里，主角把要护的人护住，也把被拿走的脸面和日子争回来。',
            'payoff_types' => [['name' => '当众翻盘', 'weight' => 30], ['name' => '看破算计', 'weight' => 25], ['name' => '盟友站过来', 'weight' => 20], ['name' => '护短', 'weight' => 15], ['name' => '掌家权松动', 'weight' => 10]],
            'beat_template' => '宅里施压 → 看破一条算计 → 小范围结盟 → 当众对质 → 家里的位子松动一点',
            'world_rules_hints' => '称谓、礼数、管事权和财产前后一致；斗争落在具体的人和一桩事上。',
            'archetypes' => ['掌家的长辈', '表面和气的对手', '嘴严的下人', '可以结盟的同辈'],
            'taboos' => ['宅里的人集体降智', '一场宴席讲完全部家族史', '胜利只靠外人空降'],
            'default_style' => 'classical',
            'opening_checklist' => ['主角在宅里的身份', '眼前这一桩被压的事', '他想护住的人'],
        ]],
        'palace' => ['宫斗', '在宫规和圣意之间，把人和位子都留住', [
            'core_promise' => '在宫规和圣意之间，主角靠眼色和取舍把要护的人留住，也让自己不被拿掉。',
            'payoff_types' => [['name' => '圣意转动', 'weight' => 25], ['name' => '当众反咬', 'weight' => 25], ['name' => '盟友到位', 'weight' => 20], ['name' => '看破栽赃', 'weight' => 20], ['name' => '位分上台阶', 'weight' => 10]],
            'beat_template' => '受宠或失势 → 一条假证据 → 找到能说话的人 → 当众翻过来 → 宫里的位子变一变',
            'world_rules_hints' => '位分、宫规和谁能见到谁先定清楚；圣意要有前因，不能只靠旁白宣布。',
            'archetypes' => ['掌事的宫人', '争位的对手', '可以传话的人', '不肯表态的上位者'],
            'taboos' => ['宫规用到时才发明', '人人说话像现代职场', '翻盘没有证据和见证'],
            'default_style' => 'classical',
            'opening_checklist' => ['主角的位分和眼前的风险', '这场争的是什么', '谁能把话带到上位者面前'],
        ]],
        'son_in_law' => ['赘婿', '入赘之后被人看轻，再凭本事把这口气翻过来', [
            'core_promise' => '主角入赘之后被人看轻，凭本事、眼光和一次次具体的事把这口气翻过来。',
            'payoff_types' => [['name' => '打脸', 'weight' => 30], ['name' => '本事见效', 'weight' => 25], ['name' => '护住妻子', 'weight' => 20], ['name' => '身份或资源揭晓', 'weight' => 15], ['name' => '岳家改口', 'weight' => 10]],
            'beat_template' => '当众被看轻 → 做成一件他们做不成的事 → 有人加码排挤 → 把结果摆到桌上 → 家里的态度松一口',
            'world_rules_hints' => '入赘的规矩、谁管钱、谁能开口，前后一致；翻身要看得见做成了什么。',
            'archetypes' => ['看轻他的岳家', '嘴硬的妻子', '帮腔的亲戚', '真正想抢家业的人'],
            'taboos' => ['长期只挨骂不还手', '身份一亮全部矛盾消失', '妻子没有自己的判断'],
            'default_style' => 'colloquial',
            'opening_checklist' => ['他为什么入赘、眼下被谁看轻', '他已经有的本事及其不被承认的原因', '他想先护住的人'],
        ]],
        'entertainment' => ['娱乐圈', '在镜头和合约里把作品和人一起站住', [
            'core_promise' => '在镜头、合约和舆论里，主角把一件作品做成，也把被人拿走的话语权拿回来。',
            'payoff_types' => [['name' => '作品见效', 'weight' => 30], ['name' => '舆论翻盘', 'weight' => 25], ['name' => '合约或资源到手', 'weight' => 20], ['name' => '当众打脸', 'weight' => 15], ['name' => '同行改口', 'weight' => 10]],
            'beat_template' => '被压资源或被带节奏 → 拿出一段真东西 → 对手加码 → 让观众或甲方看见结果 → 下一档资源松动',
            'world_rules_hints' => '合约、通告和舆论大致像业内即可；热度不能代替他把作品做完。',
            'archetypes' => ['压资源的人', '带节奏的账号', '肯帮忙的同行', '只看结果的甲方或观众'],
            'taboos' => ['热搜解决全部冲突', '作品过程全部跳过', '对手没有自己的利益'],
            'default_style' => 'humorous',
            'opening_checklist' => ['主角现在的位置和合约', '眼前被压的这一次曝光或作品', '他想证明的那一件事'],
        ]],
        'female_suspense' => ['悬疑女频', '异常或冤屈发生后，她靠证据和判断把真相挖出来', [
            'core_promise' => '异常或冤屈已经发生，主角靠证据、胆量和对人的判断把真相挖出来，并且不把结果让给别人。',
            'payoff_types' => [['name' => '线索反转', 'weight' => 30], ['name' => '真相揭开', 'weight' => 25], ['name' => '绝境脱身', 'weight' => 20], ['name' => '信任破裂', 'weight' => 15], ['name' => '自己做决定', 'weight' => 10]],
            'beat_template' => '异常入局 → 第一条假线索 → 有人要她别查 → 推翻原判断 → 她自己选择揭到哪一步',
            'world_rules_hints' => '线索必须能在正文里被看见或听到；危险和人情可以并存，真相不能靠旁白宣布。',
            'archetypes' => ['不肯说真话的亲近的人', '看起来最无害的人', '劝她停手的人', '被冤屈牵连的人'],
            'taboos' => ['真相没有前置线索', '她的判断全程被别人替代', '用惊吓代替证据'],
            'default_style' => 'rigorous',
            'opening_checklist' => ['已经发生的异常或冤屈', '她为什么必须自己查', '她眼下相信的第一条线索'],
        ]],
        'war_god' => ['战神', '曾经站在最高处的人回到低处，再把局面打回来', [
            'core_promise' => '主角曾经站在最高处，回到被人看不起的低处之后，靠判断和担责把局面一档一档打回来。',
            'payoff_types' => [['name' => '身份打脸', 'weight' => 30], ['name' => '一战镇场', 'weight' => 25], ['name' => '旧部或旧账', 'weight' => 20], ['name' => '护短', 'weight' => 15], ['name' => '重新掌权', 'weight' => 10]],
            'beat_template' => '被当成普通人 → 有人欺到眼前 → 露一手但留着底 → 旧账找上门 → 这一档的人再不敢轻视',
            'world_rules_hints' => '他过去的位置和现在的限制先说清；出手要有分寸，不能每一架都用尽全部实力。',
            'archetypes' => ['不长眼的本地人', '知道一点底细的旧人', '被他护住的家人', '真正还压在上面的对手'],
            'taboos' => ['开场就恢复全部权势', '打架没有过程', '回归之后世界没有任何反应'],
            'default_style' => 'passionate',
            'opening_checklist' => ['他过去是谁、现在落在哪里', '眼前谁在欺负他或他的人', '他选择还不完全暴露的理由'],
        ]],
    ];

    public function up(): void
    {
        $now = now();
        foreach (self::GENRES as $key => [$name, $description, $content]) {
            $exists = DB::table('story_presets')->where('kind', 'genre')->where('key', $key)->exists();
            if ($exists) {
                continue;
            }
            DB::table('story_presets')->insert([
                'kind' => 'genre',
                'key' => $key,
                'name' => $name,
                'description' => $description,
                'content' => json_encode($content, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'is_builtin' => true,
                'version' => 1,
                'priority' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('story_presets')->where('kind', 'genre')->where('is_builtin', true)->whereIn('key', array_keys(self::GENRES))->delete();
    }
};
