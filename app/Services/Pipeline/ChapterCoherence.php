<?php

namespace App\Services\Pipeline;

use App\Models\Chapter;
use App\Models\ChapterProgressionCheck;
use App\Models\ChapterReadingScore;
use App\Models\Novel;
use App\Models\NovelOutlinePlan;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/**
 * 章内自洽（新运行冻结 config.chapter_coherence）：
 * - 细纲与首稿：写明开场的时间、地点和主角为什么在这里，时间只向前推进；不新加章纲和设定里没有、会约束后续剧情的硬事实；第一章少切走主线。
 * - 检查：另列本章内时间、行踪、对白与场面的矛盾，以及与后续章纲冲突的新硬事实；确认的问题并入连贯性问题送修订。
 * - 第一章或大兑现章的兑现只写了一半也送修订；阅读评分附上作者近章的打分作校准。
 */
final class ChapterCoherence
{
    public const VERSION = 'c-chapter-coherence-v1';

    /** 检查时对照的后续章纲章数。 */
    public const UPCOMING = 5;

    /** 阅读评分校准参照的作者打分章数。 */
    public const CALIBRATION = 3;

    /** 章内问题类型 => 名称。 */
    public const TYPES = [
        'time_flow' => '章内时间跳跃或倒退',
        'whereabouts' => '人物所在与场面矛盾',
        'said_vs_shown' => '对白所说与场面事实矛盾',
        'new_hard_fact' => '新加的硬事实与设定或后续章纲冲突',
    ];

    /** 兑现不足送修订时的问题类型。 */
    public const WEAK_PAYOFF = 'weak_payoff';

    /** 兑现不足问题说明的开头，用来认出已经为它修订过。 */
    public const WEAK_PAYOFF_PREFIX = '兑现力度不够：';

    /** 运行是否冻结了章内自洽。
     * @param  array<string, mixed>|null  $config
     */
    public static function frozen(?array $config): bool
    {
        return ($config['chapter_coherence'] ?? null) === self::VERSION;
    }

    /** 本章之后几章的章纲摘要，供首稿与检查对照新加的硬事实。
     * @return list<array{chapter_number: int, title: string, summary: string}>
     */
    public static function upcoming(NovelOutlinePlan $plan, int $chapter): array
    {
        return $plan->chapters()->where('chapter_number', '>', $chapter)->orderBy('chapter_number')->limit(self::UPCOMING)->get()
            ->map(fn ($item): array => ['chapter_number' => (int) $item->chapter_number, 'title' => (string) $item->title, 'summary' => (string) $item->summary])->all();
    }

    /** 作者近几章的打分与当时检查给的分数，作阅读评分的校准参照；没有作者打分时为空。
     * @return list<array{chapter_number: int, author: array<string, int>, model: array<string, int>|null}>
     */
    public static function calibration(Novel $novel, int $chapter): array
    {
        $chapters = Chapter::where('novel_id', $novel->id)->where('number', '<', $chapter)->pluck('number', 'id');
        if ($chapters->isEmpty()) {
            return [];
        }

        return ChapterReadingScore::whereIn('chapter_id', $chapters->keys())->latest('id')->get()->unique('chapter_id')->take(self::CALIBRATION)
            ->sortBy(fn (ChapterReadingScore $score): int => (int) $chapters[$score->chapter_id])->values()
            ->map(function (ChapterReadingScore $score) use ($chapters): array {
                $model = Chapter::find($score->chapter_id)?->progression_result['reading_quality']['scores'] ?? null;

                return ['chapter_number' => (int) $chapters[$score->chapter_id], 'author' => array_map('intval', (array) $score->scores), 'model' => is_array($model) ? array_map('intval', $model) : null];
            })->all();
    }

    /** 本章的兑现要求更高：第一章，或章纲计划的是大兑现。
     * @param  array<string, mixed>|null  $rhythm
     */
    public static function strictPayoff(int $chapter, ?array $rhythm): bool
    {
        return $chapter === 1 || ($rhythm['payoff']['size'] ?? null) === 'large';
    }

    /** 细纲附加要求。 */
    public static function fineInstructions(int $chapter): string
    {
        return "\n现场交代：第一个场景的time写明具体时段（清晨、正午、傍晚、深夜几点），place写明具体地点，action的第一拍交代主角为什么在这里（刚从哪来、平时住哪、在哪上班什么班次）；"
            .'后面每个场景的time只能接着往后走，同一场戏里不能从天黑跳到天亮。人物说到别人的行踪、班次、期限，要与场景里的事实一致。'
            .self::factRule()
            .($chapter === 1 ? self::firstChapterRule() : '');
    }

    /** 首稿附加要求。 */
    public static function draftInstructions(int $chapter): string
    {
        return "\n现场交代：第一场开头一两句写清时段、地点和主角为什么在这里，不要让读者猜；正文里的天色和钟点与细纲各场景的time一致，只能往后推进。"
            .'人物在场就不能被别人说成不在、还没回来；对白里提到的班次、期限、行踪要与场面一致。'
            .self::factRule()
            .($chapter === 1 ? self::firstChapterRule() : '');
    }

    /** 检查附加要求。
     * @param  bool  $strict  本章兑现要求更高
     */
    public static function checkInstructions(bool $strict): string
    {
        return "\n章内自洽检查：在coherence_issues里只列已确认的矛盾，type为"
            .implode('、', array_map(fn (string $key, string $label): string => $key.'（'.$label.'）', array_keys(self::TYPES), self::TYPES)).'。'
            .'time_flow：同一章里天色、钟点前后对不上（例如刚天黑转眼天亮、夜里说窗外透进天光）；whereabouts：人物明明在场，却被写成或说成不在、睡着、还没回来，或突然出现在别处没有交代；'
            .'said_vs_shown：对白说的事实与场面本身矛盾（例如说她上夜班没回来，她却就在家里）；new_hard_fact：正文新加了章纲、confirmed_setting和upcoming_outline里都没有的期限、班次、名单公布时间、规定等硬事实，且与它们冲突，或让后面章节安排的事变得没有意义（例如名单明天就公布，后面却还要开会商量名额）。'
            .'reason写清哪两处对不上，evidence_ids引用这两处段落；人物撒谎、误会且正文让读者看得出来的不算。没有就返回空数组。'
            .($strict ? '本章的兑现要求更高：payoff_review里只是拖延、表态、口头暂时压住对手，没有让对手当场吃亏、局面明显翻转的，判partial，不要判delivered。' : '');
    }

    /** 阅读评分的校准说明：作者打分比检查给的分低时，按作者标准从严。
     * @param  list<array{chapter_number: int, author: array<string, int>, model: array<string, int>|null}>  $calibration
     */
    public static function calibrationInstructions(array $calibration): string
    {
        if ($calibration === []) {
            return '';
        }
        $lines = array_map(fn (array $item): string => '第'.$item['chapter_number'].'章作者打分'.ReadingQuality::line($item['author'])
            .($item['model'] === null ? '' : '，当时检查打分'.ReadingQuality::line($item['model'])), $calibration);

        return '评分校准：本书作者亲自给近几章打过分，'.implode('；', $lines).'。以作者的标准为准，作者打分比检查低的维度要从严，不要给高于作者对同类写法的分数。';
    }

    /** 检查结构：章内矛盾列表。
     * @param  list<string>  $anchorIds
     */
    public static function schema(JsonSchema $schema, array $anchorIds): Type
    {
        return $schema->array()->items($schema->object([
            'type' => $schema->string()->enum(array_keys(self::TYPES))->required(),
            'reason' => $schema->string()->required(),
            'evidence_ids' => $schema->array()->min(1)->items($schema->string()->enum($anchorIds))->required(),
        ])->withoutAdditionalProperties())->required();
    }

    /** 整理检查结果为连贯性问题；格式不对的条目丢弃，不让检查失败。
     * @param  array<string, array{paragraph: int, text: string}>  $anchors
     * @return list<array{type: string, reason: string, evidence_ids: list<string>, evidence: list<array{paragraph: int, quote: string, start: int, end: int}>}>
     */
    public static function parse(mixed $value, array $anchors, string $body): array
    {
        $issues = [];
        foreach (is_array($value) ? $value : [] as $item) {
            $ids = array_values(array_unique(array_filter((array) ($item['evidence_ids'] ?? []), fn (mixed $id): bool => is_string($id) && isset($anchors[$id]))));
            $reason = is_string($item['reason'] ?? null) ? trim($item['reason']) : '';
            if (! isset(self::TYPES[$item['type'] ?? '']) || $reason === '' || $ids === []) {
                continue;
            }
            $issues[] = ['type' => $item['type'], 'reason' => self::TYPES[$item['type']].'：'.$reason, 'evidence_ids' => $ids, 'evidence' => self::evidence($ids, $anchors, $body)];
        }

        return $issues;
    }

    /** 兑现不足送修订的问题；兑现写到位或要求不高时为 null。
     * @param  array{delivery: string, reason: string, evidence?: list<array<string, mixed>>}|null  $review
     * @param  array<string, array{paragraph: int, text: string}>  $anchors
     * @return array{type: string, reason: string, evidence_ids: list<string>, evidence: list<array<string, mixed>>}|null
     */
    public static function weakPayoff(?array $review, bool $strict, array $anchors, string $body): ?array
    {
        if (! $strict || ! in_array($review['delivery'] ?? null, ['partial', 'missing'], true)) {
            return null;
        }
        $ids = [];
        foreach ($review['evidence'] ?? [] as $quote) {
            if (isset($anchors['p'.($quote['paragraph'] ?? 0)])) {
                $ids[] = 'p'.$quote['paragraph'];
            }
        }
        $ids = array_values(array_unique($ids));

        return ['type' => self::WEAK_PAYOFF, 'reason' => self::WEAK_PAYOFF_PREFIX.$review['reason'].'。要写成对手当场吃亏、局面明显翻转的完整场面。', 'evidence_ids' => $ids, 'evidence' => self::evidence($ids, $anchors, $body)];
    }

    /** 本章此前的检查是否已经因为兑现不足送过修订。 */
    public static function payoffRevised(int $chapterId): bool
    {
        return ChapterProgressionCheck::where('chapter_id', $chapterId)->get(['result'])
            ->contains(fn (ChapterProgressionCheck $check): bool => collect($check->result['continuity_issues'] ?? [])->contains(fn (mixed $issue): bool => ($issue['type'] ?? null) === self::WEAK_PAYOFF));
    }

    /** 第一批章纲附加要求：第一章的兑现至少是中兑现，钩子里说的下一步要与后面章节对得上。 */
    public static function outlineInstructions(): string
    {
        return "\n第一章的要求：rhythm.payoff至少是medium，主角要当场出手让对手吃亏、局面明显翻转；只是拖延、表态、说“明天再说”不算兑现。"
            .'第一章要交代主角现在住在哪、做什么工作、什么班次。章纲里说到的期限和下一步（例如“明天开会”“明天公布名单”）要与后面章节的安排对得上，不能让后面安排的事变得没有意义。';
    }

    /** 不新加硬事实的规则。 */
    private static function factRule(): string
    {
        return '不要新加chapter_plan、confirmed_setting和upcoming_outline里都没有的期限、班次、名单公布时间、规定等会约束后续剧情的硬事实；要提到时必须与它们一致，不能让后面章节安排的事变得没有意义。';
    }

    /** 第一章附加规则。 */
    private static function firstChapterRule(): string
    {
        return '这是第一章：交代清楚主角现在的处境（住在哪、睡在哪、做什么工作、什么班次）；主角不在场的支线戏合计不超过全章五分之一，放在主线冲突告一段落之后，不要插在冲突爆发之前打断蓄势。';
    }

    /** 引用段落的原文与字符区间。
     * @param  list<string>  $ids
     * @param  array<string, array{paragraph: int, text: string}>  $anchors
     * @return list<array{paragraph: int, quote: string, start: int, end: int}>
     */
    private static function evidence(array $ids, array $anchors, string $body): array
    {
        $paragraphs = explode("\n", $body);

        return array_map(function (string $id) use ($anchors, $paragraphs): array {
            $number = $anchors[$id]['paragraph'];
            $start = $number === 1 ? 0 : mb_strlen(implode("\n", array_slice($paragraphs, 0, $number - 1))) + 1;

            return ['paragraph' => $number, 'quote' => $anchors[$id]['text'], 'start' => $start, 'end' => $start + mb_strlen($anchors[$id]['text'])];
        }, $ids);
    }
}
