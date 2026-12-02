<?php

namespace App\Services\Pipeline;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/**
 * 多线编排：新大纲计划冻结 config.outline_threads。首批 roadmap 定义三至六条线索（主线、支线、反派线、感情或家庭线），
 * 每章标出主推线索、兼顾线索、视角人物和可选的短切镜头。程序本地检查主线独占过久、支线断档和非主角视角占比，
 * 只记提醒并交给下一批补上，不让批次失败；正文细纲与首稿按本章线索、视角和短切镜头写。
 */
final class OutlineThreads
{
    public const VERSION = 'c-outline-threads-v1';

    /** 线索编号固定为 A 至 F，A 是主线。 */
    public const KEYS = ['A', 'B', 'C', 'D', 'E', 'F'];

    public const TYPES = ['main' => '主线', 'sub' => '支线', 'antagonist' => '反派线', 'relationship' => '感情/家庭线'];

    /** 主线连续独占的章数上限。 */
    public const MAIN_STREAK = 4;

    /** 任一支线断档的章数上限。 */
    public const GAP_LIMIT = 8;

    /** 非主角视角章节占比的建议区间（累计至少二十章后才检查）。 */
    public const POV_MIN = 0.1;

    public const POV_MAX = 0.3;

    public const POV_MIN_CHAPTERS = 20;

    /** 默认线索：首批没给出合格线索时只有一条主线，章节字段照常整理。 */
    private const FALLBACK = [['key' => 'A', 'name' => '主线', 'type' => 'main', 'owner' => '主角', 'goal' => '全书主线']];

    /** 设定里的主角名：扩展人物卡取层级为主角的人，否则取第一张人物卡。
     * @param  array<string, mixed>  $setting
     */
    public static function protagonist(array $setting): string
    {
        $characters = array_values(array_filter($setting['characters'] ?? [], 'is_array'));
        foreach ($characters as $character) {
            if (($character['tier'] ?? null) === 'protagonist' && is_string($character['name'] ?? null)) {
                return $character['name'];
            }
        }

        return is_string($characters[0]['name'] ?? null) ? $characters[0]['name'] : '主角';
    }

    /** 计划是否冻结了多线编排。
     * @param  array<string, mixed>|null  $config
     */
    public static function frozen(?array $config): bool
    {
        return ($config['outline_threads'] ?? null) === self::VERSION;
    }

    /** 首批 roadmap 中的线索定义。 */
    public static function roadmapSchema(JsonSchema $schema): Type
    {
        return $schema->array()->items($schema->object([
            'key' => $schema->string()->enum(self::KEYS)->required(),
            'name' => $schema->string()->required(),
            'type' => $schema->string()->enum(array_keys(self::TYPES))->required(),
            'owner' => $schema->string()->required(),
            'goal' => $schema->string()->required(),
        ])->withoutAdditionalProperties())->min(3)->max(count(self::KEYS))->required();
    }

    /** 每章的线索字段。 */
    public static function chapterSchema(JsonSchema $schema): Type
    {
        return $schema->object([
            'focus' => $schema->array()->items($schema->string()->enum(self::KEYS))->min(1)->max(2)->required(),
            'pov' => $schema->string()->required(),
            'cutaways' => $schema->array()->items($schema->object([
                'thread' => $schema->string()->enum(self::KEYS)->required(),
                'content' => $schema->string()->required(),
            ])->withoutAdditionalProperties())->max(2)->required(),
        ])->withoutAdditionalProperties()->required();
    }

    /** 宽松整理线索定义：只保留字段齐全、编号不重复的条目，必须有 A 主线；不合格时退回只有主线。
     * @return list<array{key: string, name: string, type: string, owner: string, goal: string}>
     */
    public static function parseThreads(mixed $threads): array
    {
        $kept = [];
        foreach (is_array($threads) && array_is_list($threads) ? $threads : [] as $thread) {
            $text = fn (string $field): ?string => is_array($thread) && is_string($thread[$field] ?? null) && preg_match('/(*UCP)\S/u', $thread[$field]) === 1 ? trim($thread[$field]) : null;
            $entry = ['key' => $text('key'), 'name' => $text('name'), 'type' => $text('type'), 'owner' => $text('owner'), 'goal' => $text('goal')];
            if (in_array(null, $entry, true) || ! in_array($entry['key'], self::KEYS, true) || ! array_key_exists($entry['type'], self::TYPES) || isset($kept[$entry['key']])) {
                continue;
            }
            $kept[$entry['key']] = $entry;
        }
        if (! isset($kept['A'])) {
            return self::FALLBACK;
        }
        $kept['A']['type'] = 'main';
        ksort($kept);

        return array_values($kept);
    }

    /** 宽松整理每章线索字段：未知编号丢掉，没有合格主推线索时记为主线；视角为空时记为主角。
     * @param  list<string>  $keys
     * @return array{focus: list<string>, pov: string, cutaways: list<array{thread: string, content: string}>}
     */
    public static function parseChapter(mixed $value, array $keys, string $protagonist): array
    {
        $focus = array_values(array_unique(array_filter(is_array($value['focus'] ?? null) ? $value['focus'] : [], fn (mixed $key): bool => is_string($key) && in_array($key, $keys, true))));
        $cutaways = [];
        foreach (is_array($value['cutaways'] ?? null) ? $value['cutaways'] : [] as $cutaway) {
            if (is_array($cutaway) && in_array($cutaway['thread'] ?? null, $keys, true) && is_string($cutaway['content'] ?? null) && preg_match('/(*UCP)\S/u', $cutaway['content']) === 1 && count($cutaways) < 2) {
                $cutaways[] = ['thread' => $cutaway['thread'], 'content' => trim($cutaway['content'])];
            }
        }
        $pov = is_string($value['pov'] ?? null) && preg_match('/(*UCP)\S/u', $value['pov']) === 1 ? trim($value['pov']) : $protagonist;

        return ['focus' => array_slice($focus === [] ? ['A'] : $focus, 0, 2), 'pov' => $pov, 'cutaways' => $cutaways];
    }

    /** 大纲指令：首批定义线索，每批每章标线索、视角和短切镜头。 */
    public static function instructions(bool $firstBatch): string
    {
        return "\n多线编排：".($firstBatch ? 'roadmap.threads定义三至六条贯穿全书的线索，key从A起依次编号，A是主线（type=main），其余为sub支线、antagonist反派线、relationship感情或家庭线；name写清线索内容，owner写这条线的主要人物，goal写这条线最终要走到哪里。' : '沿用roadmap.threads里已定义的线索，不新增编号。')
            .'每章填写threads：focus列一至二条本章推进的线索，第一条为主；pov写本章视角人物，大多数章节是主角，约一到三成章节可以换成反派或配角视角，写他们那边的进展；cutaways是零至二个短切镜头，用两三句话写清远处另一条线此刻发生了什么（例如反派在密谋、某人在路上），每个将来写成两三百到六百字的短场景；短切镜头写发生了什么事，不写人物的小动作和口头禅。'
            .'author_arcs是作者在卷弧上标的“本弧在走的线索”：落在这些弧里的章节，focus以这些线索为主，其他线索只用短切镜头带一下。'
            .'章名各不相同，不要套用同一句式（例如接连几章都叫“主簿X账”）。主线连续独占不超过'.self::MAIN_STREAK.'章就要让别的线插进来；每条支线断档不超过'.self::GAP_LIMIT.'章，断太久就用一章主推或一个短切镜头带一下。';
    }

    /** 本地检查：只报告从 $from 章起的问题；章节按章序排列，可含前批章节。
     * @param  list<array<string, mixed>>  $chapters
     * @param  list<array{key: string, name: string, type: string}>  $threads
     * @param  list<array{title: string, start: int, end: int, threads_in_play: list<string>}>  $arcs  作者在卷弧上标的在走线索
     * @return list<string>
     */
    public static function issues(array $chapters, array $threads, int $from, string $protagonist, array $arcs = []): array
    {
        $issues = [];
        $streak = 0;
        // 只看得到这段窗口：窗口之前的出场不得而知，从窗口起点算起，每条线每批最多提醒一次。
        $baseline = (int) ($chapters[0]['chapter_number'] ?? 1) - 1;
        $lastSeen = [];
        $reported = [];
        $names = array_column($threads, 'name', 'key');
        foreach ($chapters as $chapter) {
            $number = (int) $chapter['chapter_number'];
            $plan = $chapter['threads'] ?? null;
            if (! is_array($plan)) {
                continue;
            }
            $touched = array_unique([...$plan['focus'], ...array_column($plan['cutaways'], 'thread')]);
            // 作者为所在弧标了在走的线索时，主推线索应在其中。
            foreach ($arcs as $arc) {
                if ($number >= $from && $number >= $arc['start'] && $number <= $arc['end'] && ! in_array($plan['focus'][0], $arc['threads_in_play'], true)) {
                    $issues[] = '第'.$number.'章主推「'.($names[$plan['focus'][0]] ?? $plan['focus'][0]).'」，不在作者为「'.$arc['title'].'」标的线索里';
                }
            }
            $streak = $touched === ['A'] ? $streak + 1 : 0;
            if ($streak === self::MAIN_STREAK + 1 && $number >= $from) {
                $issues[] = '第'.($number - self::MAIN_STREAK).'至'.$number.'章连续'.($streak).'章只推主线，没有别的线插进来';
            }
            foreach ($touched as $key) {
                $lastSeen[$key] = $number;
            }
            foreach ($names as $key => $name) {
                if ($key === 'A') {
                    continue;
                }
                $since = $number - ($lastSeen[$key] ?? $baseline);
                if ($since > self::GAP_LIMIT && $number >= $from && ! isset($reported[$key])) {
                    $issues[] = '「'.$name.'」已经'.$since.'章没有出现（到第'.$number.'章）';
                    $reported[$key] = true;
                }
            }
        }
        $planned = array_values(array_filter($chapters, fn (array $chapter): bool => is_array($chapter['threads'] ?? null)));
        if (count($planned) >= self::POV_MIN_CHAPTERS && (int) end($planned)['chapter_number'] >= $from) {
            $others = count(array_filter($planned, fn (array $chapter): bool => ! str_contains($chapter['threads']['pov'], $protagonist) && ! str_contains($protagonist, $chapter['threads']['pov'])));
            $share = $others / count($planned);
            if ($share < self::POV_MIN || $share > self::POV_MAX) {
                $issues[] = '近'.count($planned).'章里非主角视角占'.round($share * 100).'%，建议在'.round(self::POV_MIN * 100).'%至'.round(self::POV_MAX * 100).'%之间';
            }
        }

        return $issues;
    }

    /** 细纲与首稿附加：本章主推线索、视角和短切镜头。
     * @param  array{focus: list<string>, pov: string, cutaways: list<array{thread: string, content: string}>}  $plan
     * @param  list<array{key: string, name: string, type: string, owner: string, goal: string}>  $threads
     */
    public static function chapterInstructions(array $plan, array $threads, string $protagonist, string $step, array $arcThreads = []): string
    {
        $named = array_column($threads, null, 'key');
        $label = fn (string $key): string => '「'.($named[$key]['name'] ?? $key).'」';
        $text = "\n本章线索：主推".$label($plan['focus'][0]).(isset($plan['focus'][1]) ? '，兼顾'.$label($plan['focus'][1]) : '').'。'
            .($arcThreads === [] ? '' : '作者为本弧安排在走的线索是'.implode('、', array_map($label, $arcThreads)).'，其他线索不展开。');
        if (! str_contains($plan['pov'], $protagonist) && ! str_contains($protagonist, $plan['pov'])) {
            $text .= '本章视角人物是'.$plan['pov'].'：全章跟着'.$plan['pov'].'走，只写他看得见、知道的事，写出他自己的盘算和情绪；主角在本章只从他的眼里出现。';
        }
        foreach ($plan['cutaways'] as $cutaway) {
            $text .= '短切镜头（'.$label($cutaway['thread']).'）：'.preg_replace('/。+$/u', '', $cutaway['content']).'。';
        }
        if ($plan['cutaways'] !== []) {
            $text .= $step === 'fine'
                ? '每个短切镜头单独排一个场景，放在两个主场景之间，place和present写清是哪里、谁在场；短切镜头不能做最后一个场景，最后一个场景要回到本章主线，写出章末钩子那一幕。'
                : '短切镜头写成二百到六百字的独立短场景，换到那边的人和地点，写完切回来，不要用旁白概述。';
        }

        return $text;
    }
}
