<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** 在现有题材包与文风表上补内置项。已有同键不覆盖，已建书的冻结副本不受影响。 */
return new class extends Migration
{
    /** @var array<string, array{0: string, 1: string, 2: array<string, mixed>}> */
    private const GENRES = [
        'xianxia' => ['仙侠', '宗门与长生里，靠心性与机缘一步步登高', [
            'core_promise' => '从外门或凡俗起步，凭心性和机缘在宗门与长生路上登高，把压在头上的人一个个翻过去。',
            'payoff_types' => [['name' => '突破境界', 'weight' => 30], ['name' => '打脸', 'weight' => 25], ['name' => '奇遇', 'weight' => 20], ['name' => '护短', 'weight' => 15], ['name' => '身份揭晓', 'weight' => 10]],
            'beat_template' => '受轻视 → 机缘与第一次反击 → 宗门或秘境更大的麻烦 → 越级成名 → 进入更高的地图',
            'world_rules_hints' => '境界、代价和宗门规矩先定清楚；越级要有理由；仙凡差距写在具体本事上。',
            'archetypes' => ['嚣张的天才弟子', '护短的师长', '心机同门', '神秘的引路人', '一路同行的伙伴'],
            'taboos' => ['境界前后矛盾', '无代价碾压', '只报功法名字不写效果'],
            'default_style' => 'passionate',
            'opening_checklist' => ['主角的出身和眼下的处境', '当下用得着的境界或规矩', '主角的机缘及其代价', '主角最想要什么'],
        ]],
        'urban' => ['都市', '在当代城里凭本事把日子和面子都挣回来', [
            'core_promise' => '在当代城市里，主角凭本事、眼光和人情把日子过起来，让看不起他的人闭嘴。',
            'payoff_types' => [['name' => '打脸', 'weight' => 25], ['name' => '搞钱', 'weight' => 25], ['name' => '身份逆袭', 'weight' => 20], ['name' => '护短', 'weight' => 15], ['name' => '感情升温', 'weight' => 15]],
            'beat_template' => '受压 → 小胜露一手 → 更大的局找上门 → 借势翻盘 → 站上新台阶',
            'world_rules_hints' => '职业、物价和城市规矩大致像当代即可；冲突来自人，不来自流程说明。',
            'archetypes' => ['看不起主角的上司或亲戚', '肯帮忙的朋友', '有城府的对手', '嘴硬心软的家人'],
            'taboos' => ['主角圣母长期不反击', '用公司流程代替冲突', '无代价的金手指'],
            'default_style' => 'colloquial',
            'opening_checklist' => ['主角的职业、家境和眼下的难处', '这座城市里他想改变什么', '他手里的本事或机会及其局限'],
        ]],
        'scifi' => ['科幻', '在技术改变生活的世界里，用见识和选择站稳', [
            'core_promise' => '在技术已经改变生活的世界里，主角用见识和选择站稳脚跟，并看见这套技术真正的代价。',
            'payoff_types' => [['name' => '技术破局', 'weight' => 30], ['name' => '真相揭开', 'weight' => 25], ['name' => '智斗', 'weight' => 20], ['name' => '身份抉择', 'weight' => 15], ['name' => '绝境求生', 'weight' => 10]],
            'beat_template' => '异常出现 → 用已知技术应付第一关 → 规则比想象的更冷 → 付出代价破局 → 看见更大的系统',
            'world_rules_hints' => '只交代本章用得着的技术；能力要有成本、限制和会被模仿的可能。',
            'archetypes' => ['掌握规则的机构', '比主角更懂技术的人', '被技术改变的普通人', '不肯说全的知情者'],
            'taboos' => ['大段设定说明', '技术没有代价', '用现代说教代替人物选择'],
            'default_style' => 'rigorous',
            'opening_checklist' => ['这个世界和眼下有什么不同', '主角是谁、眼前马上要发生什么', '他能用的技术及其限制'],
        ]],
        'suspense' => ['悬疑灵异', '异常发生后，靠证据和胆量把真相挖出来', [
            'core_promise' => '异常已经发生，主角靠证据、胆量和对人的判断把真相挖出来，并为此付出代价。',
            'payoff_types' => [['name' => '线索反转', 'weight' => 30], ['name' => '绝境求生', 'weight' => 25], ['name' => '真相揭开', 'weight' => 25], ['name' => '信任破裂', 'weight' => 10], ['name' => '规则利用', 'weight' => 10]],
            'beat_template' => '异常入局 → 第一条假线索 → 代价出现 → 推翻原判断 → 看见更深的一层',
            'world_rules_hints' => '灵异或异常规则要前后一致；线索必须能在正文里被人物看见或听到。',
            'archetypes' => ['不肯说真话的知情者', '看起来最无害的人', '被吓坏的同伴', '规则本身'],
            'taboos' => ['凶手或真相没有前置线索', '靠旁白直接揭晓', '规则随用随改'],
            'default_style' => 'rigorous',
            'opening_checklist' => ['异常是什么、已经伤到谁', '主角为什么必须查', '他眼下相信的第一条线索'],
        ]],
        'game' => ['游戏', '在能升级的规则里变强，并把规则用出花样', [
            'core_promise' => '主角进入一套能看见成长的规则，靠操作、信息和取舍变强，并把规则玩出别人想不到的用法。',
            'payoff_types' => [['name' => '升级', 'weight' => 25], ['name' => '操作打脸', 'weight' => 25], ['name' => '隐藏机制', 'weight' => 20], ['name' => '组队', 'weight' => 15], ['name' => '排名跃升', 'weight' => 15]],
            'beat_template' => '入局吃亏 → 摸清一条规则 → 用规则小胜 → 规则升级或对手变强 → 打出新的用法',
            'world_rules_hints' => '数值和技能只写本章用到的；升级要有成本；胜负要能看见。',
            'archetypes' => ['排名更高的对手', '讲解规则的人', '想抱大腿的队友', '隐藏机制的知情者'],
            'taboos' => ['数值前后矛盾', '无代价满级', '只报面板不写行动'],
            'default_style' => 'shuangwen',
            'opening_checklist' => ['主角怎么进入这套规则', '眼下能用的能力和限制', '第一场必须赢或必须活下来的局面'],
        ]],
        'military' => ['军事', '在队伍和战场里，靠判断和担责把人带出去', [
            'core_promise' => '在队伍和战场里，主角靠判断、纪律和担责把身边的人带出去，并打赢眼前这一仗。',
            'payoff_types' => [['name' => '战术得手', 'weight' => 30], ['name' => '护住同伴', 'weight' => 25], ['name' => '临阵决断', 'weight' => 20], ['name' => '打脸轻敌者', 'weight' => 15], ['name' => '晋职', 'weight' => 10]],
            'beat_template' => '受命 → 情报不全仍要行动 → 伤亡或失误 → 改判断 → 打完眼前这一仗',
            'world_rules_hints' => '军衔、命令和地形前后一致即可；少写条令，多写这一仗里谁做什么。',
            'archetypes' => ['严苛的上级', '嘴硬的老兵', '第一次上阵的新兵', '轻敌的对手'],
            'taboos' => ['战争没有伤亡和代价', '主角一人包办全队', '大段讲解编制'],
            'default_style' => 'passionate',
            'opening_checklist' => ['主角的身份和这支队伍', '眼前的任务和限制', '他必须护住的人'],
        ]],
        'ancient_romance' => ['古言', '在礼法和家族里，把心事和局面一起挣出来', [
            'core_promise' => '在礼法和家族的压力下，主角把想护的人护住，也把自己的日子挣出来。',
            'payoff_types' => [['name' => '心动', 'weight' => 25], ['name' => '打脸', 'weight' => 25], ['name' => '家族翻盘', 'weight' => 20], ['name' => '身份揭晓', 'weight' => 15], ['name' => '护短', 'weight' => 15]],
            'beat_template' => '礼法施压 → 小范围心动或结盟 → 家族或朝堂的麻烦 → 当众翻盘 → 关系更近一步',
            'world_rules_hints' => '称谓、礼数和家族权力前后一致；感情写在选择和细节里。',
            'archetypes' => ['掌家的长辈', '表面和气的对手', '嘴硬的意中人', '忠心的贴身人'],
            'taboos' => ['古人集体降智', '现代口语和说教', '感情只靠身份压制'],
            'default_style' => 'classical',
            'opening_checklist' => ['主角的身份和家族处境', '眼前这场礼法或婚事压力', '他想护住的人'],
        ]],
        'modern_romance' => ['现言', '在当代生活里，心动和各自的难处一起往前走', [
            'core_promise' => '在当代生活里，两个人带着各自的难处靠近，心动要落在具体的选择上。',
            'payoff_types' => [['name' => '心动', 'weight' => 30], ['name' => '误会解开', 'weight' => 20], ['name' => '护短', 'weight' => 20], ['name' => '事业小胜', 'weight' => 15], ['name' => '公开关系', 'weight' => 15]],
            'beat_template' => '相遇或再遇 → 小细节心动 → 各自的难处撞上 → 一方做出选择 → 关系往前一步',
            'world_rules_hints' => '职业、城市和消费水平大致像当代；感情不靠霸道台词。',
            'archetypes' => ['嘴硬的对方', '看热闹的朋友', '制造压力的家人或同事', '真心帮忙的人'],
            'taboos' => ['油腻台词', '一方失去判断力', '用误会拖完全书却不加新信息'],
            'default_style' => 'sweet',
            'opening_checklist' => ['两人各自的生活和难处', '这次相遇发生在哪里', '眼前让他们必须打交道的事'],
        ]],
        'quick_transmigration' => ['快穿', '一个个小世界里完成任务，人也跟着变', [
            'core_promise' => '主角进入一个个小世界完成任务，每次都要在当地活成一个人，并带走真正的变化。',
            'payoff_types' => [['name' => '任务完成', 'weight' => 25], ['name' => '身份反差', 'weight' => 25], ['name' => '打脸', 'weight' => 20], ['name' => '改写悲剧', 'weight' => 20], ['name' => '世界间呼应', 'weight' => 10]],
            'beat_template' => '进入新身份 → 摸清任务和当地规矩 → 第一次改命 → 任务反噬或加码 → 完成并留下后果',
            'world_rules_hints' => '每个世界的规矩单独成立；任务目标、失败代价和能带回什么先说清。',
            'archetypes' => ['原身的仇人', '原身亏欠的人', '发布任务的存在', '不按原剧情走的变数'],
            'taboos' => ['世界之间的规矩互相打架', '任务没有失败代价', '当地人只为配合主角而存在'],
            'default_style' => 'humorous',
            'opening_checklist' => ['这次是谁、任务是什么', '失败会怎样', '原身留下的第一个麻烦'],
        ]],
        'heroine' => ['女强', '靠自己的判断和本事，把局从别人手里拿回来', [
            'core_promise' => '主角靠自己的判断和本事把局拿回来，不靠别人施舍，也不把胜利让出去。',
            'payoff_types' => [['name' => '独立破局', 'weight' => 30], ['name' => '打脸', 'weight' => 25], ['name' => '事业或权势上台阶', 'weight' => 20], ['name' => '护短', 'weight' => 15], ['name' => '关系中保持主动', 'weight' => 10]],
            'beat_template' => '被安排 → 看破局面 → 自己出手 → 反扑 → 把结果握在自己手里',
            'world_rules_hints' => '她的本事要看得见、有成本；帮手可以有，关键决定必须是她做的。',
            'archetypes' => ['想替她做主的人', '轻视她的对手', '愿意配合但不越权的伙伴', '旧账的债权人'],
            'taboos' => ['胜利落到别人头上', '为了被爱放弃判断', '无代价的光环'],
            'default_style' => 'passionate',
            'opening_checklist' => ['主角被谁安排、她自己想要什么', '她已经有的本事', '眼前必须自己做的决定'],
        ]],
        'system' => ['系统流', '系统给任务和奖励，主角把规则用出自己的用法', [
            'core_promise' => '系统发布任务、发放奖励，主角在规则里找空子，把奖励变成自己的活法。',
            'payoff_types' => [['name' => '任务奖励', 'weight' => 30], ['name' => '规则取巧', 'weight' => 25], ['name' => '打脸', 'weight' => 20], ['name' => '升级', 'weight' => 15], ['name' => '系统反噬', 'weight' => 10]],
            'beat_template' => '任务下达 → 按字面会吃亏 → 找到规则缝隙 → 完成并触发代价 → 奖励改变下一步',
            'world_rules_hints' => '系统提示要短；奖励、惩罚和冷却先定清楚，不能临时加面板。',
            'archetypes' => ['只发任务的系统', '被任务牵连的人', '想抢奖励的对手', '教主角吃亏的旧经验'],
            'taboos' => ['系统替主角做决定', '奖励没有代价', '大段面板说明'],
            'default_style' => 'shuangwen',
            'opening_checklist' => ['系统是什么、第一次任务是什么', '完成和失败分别得到什么', '主角为什么不得不接'],
        ]],
        'farming' => ['种田', '从一口饭、一块地开始，把日子过成自己的', [
            'core_promise' => '从一口饭、一块地或一门手艺开始，主角把日子过红火，也把身边人的日子带起来。',
            'payoff_types' => [['name' => '收获', 'weight' => 25], ['name' => '手艺见效', 'weight' => 25], ['name' => '打脸轻视者', 'weight' => 20], ['name' => '邻里人情', 'weight' => 15], ['name' => '家业上台阶', 'weight' => 15]],
            'beat_template' => '家底见底 → 做成第一件实事 → 有人眼红或使绊 → 靠手艺和人情翻过去 → 日子宽一寸',
            'world_rules_hints' => '吃食、农时、物价和人手要具体；致富有周期，不能一夜暴富还毫无代价。',
            'archetypes' => ['需要养活的家人', '爱占便宜的邻居', '肯换工的伙伴', '看得起手艺的买家'],
            'taboos' => ['生产过程全部跳过', '主角圣母到自己吃亏还不还手', '只有致富没有生活'],
            'default_style' => 'colloquial',
            'opening_checklist' => ['家底和眼下最缺的东西', '主角会的手艺或手里的第一块资源', '他想先改变的一件小事'],
        ]],
        'rules_horror' => ['规则怪谈', '遵守写下来的规则才能活，规则本身也在说谎', [
            'core_promise' => '主角必须遵守一组写下来的规则才能活，而规则本身会漏、会骗，得靠观察改自己的判断。',
            'payoff_types' => [['name' => '规则破解', 'weight' => 35], ['name' => '绝境求生', 'weight' => 25], ['name' => '同伴取舍', 'weight' => 20], ['name' => '真相揭开', 'weight' => 20]],
            'beat_template' => '读到规则 → 有人违规遭殃 → 发现规则有漏洞或谎言 → 付出代价验证 → 活过这一轮',
            'world_rules_hints' => '规则条文要少而具体；违规的后果必须在正文里发生过或被亲眼看见。',
            'archetypes' => ['念规则的人', '已经违规的人', '假装懂规则的人', '规则没有提到的东西'],
            'taboos' => ['规则事后改写', '靠旁白解释恐怖', '无人付出代价'],
            'default_style' => 'rigorous',
            'opening_checklist' => ['这组规则写了什么', '已经有人怎么违规', '主角眼下必须做的一个选择'],
        ]],
        'infinite' => ['无限流', '一场场副本里活下来，并把线索带回主世界', [
            'core_promise' => '主角在一场场副本里活下来，带走线索和代价，主世界因此慢慢改变。',
            'payoff_types' => [['name' => '副本通关', 'weight' => 30], ['name' => '团队取舍', 'weight' => 25], ['name' => '隐藏条件', 'weight' => 20], ['name' => '主世界呼应', 'weight' => 15], ['name' => '实力增长', 'weight' => 10]],
            'beat_template' => '进入副本 → 误会通关条件 → 有人付出代价 → 找到真条件 → 带回主世界的后果',
            'world_rules_hints' => '副本目标、死亡规则和奖励分开写清；主世界的时间与伤势要延续。',
            'archetypes' => ['老练的队友', '只顾自己的人', '发布副本的存在', '主世界里被牵连的人'],
            'taboos' => ['副本规则临时改', '死亡没有后果', '主世界像没发生过'],
            'default_style' => 'passionate',
            'opening_checklist' => ['这场副本的目标和死亡规则', '主角与队友各自想活成什么样', '主世界里他放不下的事'],
        ]],
        'checkin' => ['签到流', '签到得到好处，但好处会把更大的麻烦招来', [
            'core_promise' => '主角按规则签到获得好处，每一次好处都会招来新的麻烦，得自己消化。',
            'payoff_types' => [['name' => '签到奖励', 'weight' => 30], ['name' => '意外收获', 'weight' => 25], ['name' => '打脸', 'weight' => 20], ['name' => '奖励的代价', 'weight' => 15], ['name' => '连续签到的门槛', 'weight' => 10]],
            'beat_template' => '签到 → 奖励好用 → 有人盯上或奖励失控 → 用奖励解决眼前的事 → 下一次签到更难',
            'world_rules_hints' => '签到地点、频率和断签后果先定；奖励要具体，不能只报一个名字。',
            'archetypes' => ['想抢奖励的人', '被奖励牵连的普通人', '提醒风险的人', '签到规则本身'],
            'taboos' => ['奖励无限且无事发生', '签到规则说到用时才补', '只写获得不写使用'],
            'default_style' => 'shuangwen',
            'opening_checklist' => ['在哪里签到、多久一次', '第一次拿到什么', '这个好处立刻带来的麻烦'],
        ]],
        'space' => ['随身空间', '别人看不见的一方空间，用来过活，也带来秘密', [
            'core_promise' => '主角有一方别人看不见的空间，能用来储物、种活或躲灾，但秘密本身就是风险。',
            'payoff_types' => [['name' => '空间解困', 'weight' => 30], ['name' => '物资翻身', 'weight' => 25], ['name' => '秘密险些暴露', 'weight' => 20], ['name' => '打脸', 'weight' => 15], ['name' => '空间升级', 'weight' => 10]],
            'beat_template' => '靠空间渡过眼前的难 → 生活变好被人注意 → 秘密险些露馅 → 用空间外的本事圆过去 → 空间或日子再进一步',
            'world_rules_hints' => '空间多大、能放什么、进出有没有代价，先定清楚；不能当着人面无故变出东西还不解释。',
            'archetypes' => ['眼尖的邻居', '需要养活的家人', '追查异常的人', '可以信任的那一个'],
            'taboos' => ['空间没有限制', '秘密永远不会被怀疑', '只靠空间不写人物'],
            'default_style' => 'colloquial',
            'opening_checklist' => ['空间能做什么、不能做什么', '主角为什么需要它', '谁最可能发现异常'],
        ]],
        'livestream' => ['直播流', '镜头前的表现会换成钱和麻烦，镜头后的人还得自己过', [
            'core_promise' => '主角在镜头前把一件事做成看点，换成钱和人气，镜头后的麻烦也得自己接住。',
            'payoff_types' => [['name' => '场观和收入', 'weight' => 25], ['name' => '当场打脸', 'weight' => 25], ['name' => '人设翻车与圆回来', 'weight' => 20], ['name' => '线下后果', 'weight' => 20], ['name' => '对手互撕', 'weight' => 10]],
            'beat_template' => '开播 → 一个看点成立 → 弹幕或对手带节奏 → 镜头后付出代价 → 下一场更难',
            'world_rules_hints' => '平台规则、收入和封禁大致合理即可；弹幕不能代替人物把事做完。',
            'archetypes' => ['带节奏的观众', '抢热度的同行', '帮他控场的朋友', '被拍进镜头的普通人'],
            'taboos' => ['收入没有平台规矩', '镜头前的胜利不影响现实', '全章只有弹幕没有行动'],
            'default_style' => 'humorous',
            'opening_checklist' => ['播什么、靠什么留住人', '他现在缺的钱或机会', '这场直播立刻惹上的麻烦'],
        ]],
        'upgrade' => ['升级流', '每一次变强都看得见，也都要付代价', [
            'core_promise' => '主角的变强要看得见：突破、技能或资源上台阶，每一次上台阶都要付代价。',
            'payoff_types' => [['name' => '突破', 'weight' => 35], ['name' => '资源争夺', 'weight' => 25], ['name' => '越级', 'weight' => 20], ['name' => '打脸', 'weight' => 20]],
            'beat_template' => '卡住 → 找到突破的条件 → 有人来抢 → 付出代价突破 → 立刻遇上更高的一档',
            'world_rules_hints' => '等级和突破条件先写清本章用到的部分；变强要改变他能做成的事。',
            'archetypes' => ['同阶对手', '掌握资源的人', '催他变强的人', '更高一档的门槛'],
            'taboos' => ['突破没有条件', '等级数字与表现对不上', '变强后世界没有反应'],
            'default_style' => 'shuangwen',
            'opening_checklist' => ['他现在哪一档、差什么', '突破要付出什么', '谁在抢同一份资源'],
        ]],
        'invincible' => ['无敌流', '实力已经够用，看的是他怎么把局面处理漂亮', [
            'core_promise' => '主角的实力已经够用，爽点在于他怎么把局面处理漂亮，而不是忽然不够打。',
            'payoff_types' => [['name' => '碾压', 'weight' => 30], ['name' => '装完就被打脸', 'weight' => 25], ['name' => '护短', 'weight' => 20], ['name' => '揭晓身份', 'weight' => 15], ['name' => '给对方留余地', 'weight' => 10]],
            'beat_template' => '有人挑衅 → 主角留一手 → 对方加码 → 一次解决 → 引出真正值得他动手的事',
            'world_rules_hints' => '无敌是对眼前这一档而言；更有意思的压力来自身份、人情和他选择动手的尺度。',
            'archetypes' => ['不长眼的挑衅者', '知道他底细的人', '被他护住的人', '真正需要认真对待的对手'],
            'taboos' => ['为了制造危机临时削弱', '碾压没有具体过程', '主角对谁都同样出手'],
            'default_style' => 'passionate',
            'opening_checklist' => ['他强在哪里、眼前这档人为什么不知', '他选择不动手的理由', '这次仍值得他管的事'],
        ]],
    ];

    /** @var array<string, array{0: string, 1: string, 2: array<string, mixed>}> */
    private const STYLES = [
        'shuangwen' => ['爽文风', '节奏快，小胜密，压抑不久就兑现', [
            'narrator_attitude' => '站在主角这边的说书人，替读者等着看对方吃瘪',
            'sentence_rhythm' => '短句推进，铺垫宜短，兑现处一口气说完',
            'dialogue_share' => '30%–45%',
            'humor_level' => 'low',
            'humor_devices' => ['反差'],
            'emotion_expression' => '外放，憋屈和痛快都写清楚',
            'vocabulary' => '口语、动词密；少形容词堆砌',
            'banned_words' => ['空气凝固', '嘴角上扬', '眼底闪过'],
            'samples' => ['对方把话撂下的时候，他还没接。等那人说完，他把东西放回桌上，只问了一句：还有吗。'],
            'draft_fragment' => '',
        ]],
        'plain' => ['小白文', '句子直，事情清楚，读者不用猜', [
            'narrator_attitude' => '把事情讲明白的人，不绕、不卖弄',
            'sentence_rhythm' => '一句一件事，少从句，段落短',
            'dialogue_share' => '35%–50%',
            'humor_level' => 'low',
            'humor_devices' => [],
            'emotion_expression' => '直接说出人物高兴、着急或生气',
            'vocabulary' => '常用词，少成语和比喻',
            'banned_words' => ['空气凝固', '宛如', '不禁'],
            'samples' => ['他听完就去了仓库。门是锁着的，钥匙在王婶那里。他把事情说了一遍，王婶把钥匙给了他。'],
            'draft_fragment' => '',
        ]],
        'seasoned' => ['老白文', '看着平，信息和算计都藏在平常话里', [
            'narrator_attitude' => '见过事的旁观者，不替人物下结论',
            'sentence_rhythm' => '句子不花，长短随说话的人；关键信息放在句尾',
            'dialogue_share' => '30%–45%',
            'humor_level' => 'low',
            'humor_devices' => ['冷幽默'],
            'emotion_expression' => '克制，情绪藏在选择和停顿里',
            'vocabulary' => '生活用语，少抒情',
            'banned_words' => ['空气凝固', '心中一凛', '深吸一口气'],
            'samples' => ['账本他只翻了两页，就把笔放下了。来人还在笑，他已经知道这笔钱不该出现在这个月。'],
            'draft_fragment' => '',
        ]],
        'plain_narration' => ['白描风', '只写看见的动作和物件，少解释心情', [
            'narrator_attitude' => '只记录看见和听见的，少解释',
            'sentence_rhythm' => '短句，名词和动词为主',
            'dialogue_share' => '25%–40%',
            'humor_level' => 'none',
            'humor_devices' => [],
            'emotion_expression' => '不直说心情，用动作和停顿',
            'vocabulary' => '具体物件和动作，少形容词',
            'banned_words' => ['空气凝固', '仿佛', '内心'],
            'samples' => ['她把碗放在灶台上。水还是温的。门外有人叫她的名字，她没应，先把灶门关上。'],
            'draft_fragment' => '',
        ]],
        'ornate' => ['华丽风', '句子有修饰，但仍要能读懂谁在做什么', [
            'narrator_attitude' => '肯花笔墨的说书人，修饰服务于场面',
            'sentence_rhythm' => '长短句相间，场面可以铺，动作落下要干脆',
            'dialogue_share' => '25%–40%',
            'humor_level' => 'none',
            'humor_devices' => [],
            'emotion_expression' => '外放但有分寸，不连用三个比喻说同一件事',
            'vocabulary' => '有色彩和器物，避免生造词',
            'banned_words' => ['空气凝固', '眸光', '薄唇'],
            'samples' => ['灯笼一盏盏亮起来，雨丝挂在穗子上。她走到阶前停住，袖口的水滴到青石上，才开口叫那个人的名字。'],
            'draft_fragment' => '',
        ]],
        'literary' => ['文青风', '留意气味、光线和没说完的话', [
            'narrator_attitude' => '留意细节的叙述者，允许停一下',
            'sentence_rhythm' => '可以有稍长的句子，一段里仍要有事情发生',
            'dialogue_share' => '25%–40%',
            'humor_level' => 'low',
            'humor_devices' => ['冷幽默'],
            'emotion_expression' => '含蓄，把感觉放在物件和没说完的半句里',
            'vocabulary' => '具体的感官词，少空泛的美好',
            'banned_words' => ['空气凝固', '岁月静好', '眼底闪过'],
            'samples' => ['面包是早上剩下的，边已经硬了。他把硬边掰给她，自己吃中间那一块，谁都没提昨天的事。'],
            'draft_fragment' => '',
        ]],
        'strategic' => ['高智布局风', '先把信息和算计摆出来，再看谁先露破绽', [
            'narrator_attitude' => '把双方知道什么讲清楚的旁观者',
            'sentence_rhythm' => '信息用短句给清，布局处可以稍长',
            'dialogue_share' => '35%–50%',
            'humor_level' => 'low',
            'humor_devices' => ['机锋'],
            'emotion_expression' => '克制，胜负感来自信息差而不是感叹',
            'vocabulary' => '准确，少比喻',
            'banned_words' => ['空气凝固', '高深莫测', '一切尽在掌握'],
            'samples' => ['他让对方先报价。对方报完，他才把昨天那张已经签过字的纸推过去。房间里安静了一下。'],
            'draft_fragment' => '',
        ]],
        'chuunibyou' => ['中二风', '口吻张扬，但动作和后果仍然落地', [
            'narrator_attitude' => '跟着主角一起把场面说大的叙述者',
            'sentence_rhythm' => '宣言可以长，结果用短句收回来',
            'dialogue_share' => '30%–45%',
            'humor_level' => 'mid',
            'humor_devices' => ['夸张', '反差'],
            'emotion_expression' => '外放，张扬之后要有具体动作',
            'vocabulary' => '允许有仪式感的说法，紧跟着写实际发生了什么',
            'banned_words' => ['空气凝固', '邪魅一笑'],
            'samples' => ['他把外套一甩，说今天到此为止。风没接住那件外套，外套落在泥里。他弯腰捡起来，才继续往前走。'],
            'draft_fragment' => '',
        ]],
    ];

    public function up(): void
    {
        $now = now();
        foreach (['style' => self::STYLES, 'genre' => self::GENRES] as $kind => $presets) {
            foreach ($presets as $key => [$name, $description, $content]) {
                $exists = DB::table('story_presets')->where('kind', $kind)->where('key', $key)->exists();
                if ($exists) {
                    continue;
                }
                DB::table('story_presets')->insert([
                    'kind' => $kind,
                    'key' => $key,
                    'name' => $name,
                    'description' => $description,
                    'content' => json_encode($content, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'is_builtin' => true,
                    'version' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('story_presets')->where('is_builtin', true)->where(function ($query): void {
            $query->where(function ($genres): void {
                $genres->where('kind', 'genre')->whereIn('key', array_keys(self::GENRES));
            })->orWhere(function ($styles): void {
                $styles->where('kind', 'style')->whereIn('key', array_keys(self::STYLES));
            });
        })->delete();
    }
};
