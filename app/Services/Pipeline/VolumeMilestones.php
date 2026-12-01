<?php

namespace App\Services\Pipeline;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;

/**
 * 卷与弧的落点检查，只提醒、不阻断：
 * - 章节大纲：批次写到弧末时查本弧有没有安排大兑现，写到卷末时查卷末几章有没有中兑现以上，本地检查，不花请求。
 * - 正文：新运行冻结 config.volume_milestone，弧或卷的最后一章在细纲与首稿写明要落地的结束状态，检查顺带判断写到没有。
 */
final class VolumeMilestones
{
    public const VERSION = 'c-volume-milestone-v1';

    /** 卷末多少章内至少要有一次中兑现或大兑现。 */
    public const VOLUME_END_WINDOW = 3;

    public const ACHIEVEMENT = ['reached' => '已写到', 'partial' => '部分写到', 'missing' => '没写到'];

    /** 结论的后台显示名，含模型没给出有效结论时的未检查。 */
    public const ACHIEVEMENT_LABELS = [...self::ACHIEVEMENT, 'unchecked' => '未检查'];

    /** 运行是否冻结了卷末检查。
     * @param  array<string, mixed>  $config
     */
    public static function frozen(array $config): bool
    {
        return ($config['volume_milestone'] ?? null) === self::VERSION;
    }

    /** 章节大纲批次的卷弧落点提醒：本批内结束的弧没有大兑现、本批写到卷末而卷末几章没有中兑现以上。
     * 章节须带节奏字段，可包含本卷前批的章节；没有节奏的章节不参与判断。
     *
     * @param  list<array<string, mixed>>  $chapters
     * @param  array<string, mixed>  $volumePlan
     * @return list<string>
     */
    public static function outlineIssues(array $chapters, array $volumePlan, int $from, int $to): array
    {
        $volume = $volumePlan['current_volume'] ?? null;
        if (! is_array($volume)) {
            return [];
        }
        $rhythm = [];
        foreach ($chapters as $chapter) {
            if (isset($chapter['rhythm']['payoff'])) {
                $rhythm[(int) $chapter['chapter_number']] = $chapter['rhythm']['payoff'];
            }
        }
        $label = '第'.($volumePlan['volume_number'] ?? '?').'卷「'.$volume['title'].'」';
        $issues = [];
        foreach ($volume['arcs'] ?? [] as $arc) {
            $end = (int) $arc['end'];
            if ($end < $from || $end > $to || ! self::covered($rhythm, (int) $arc['start'], $end)) {
                continue;
            }
            if (! self::hasPayoff($rhythm, (int) $arc['start'], $end, ['large'])) {
                $issues[] = $label.'的弧「'.$arc['title'].'」（第'.$arc['start'].'至'.$end.'章）没有安排大兑现，弧高潮「'.preg_replace('/。+$/u', '', $arc['climax']).'」落空';
            }
        }
        $end = (int) $volume['end'];
        $windowStart = max((int) $volume['start'], $end - self::VOLUME_END_WINDOW + 1);
        if ($end >= $from && $end <= $to && self::covered($rhythm, $windowStart, $end) && ! self::hasPayoff($rhythm, $windowStart, $end, ['medium', 'large'])) {
            $issues[] = $label.'最后'.($end - $windowStart + 1).'章（第'.$windowStart.'至'.$end.'章）没有中兑现或大兑现，卷末处境「'.preg_replace('/。+$/u', '', $volume['ending_state']).'」容易写不到位';
        }

        return $issues;
    }

    /** 范围内每章都有节奏字段才判断，避免缺前批章节时误报。
     * @param  array<int, array<string, mixed>>  $rhythm
     */
    private static function covered(array $rhythm, int $start, int $end): bool
    {
        for ($number = $start; $number <= $end; $number++) {
            if (! isset($rhythm[$number])) {
                return false;
            }
        }

        return true;
    }

    /** @param  array<int, array<string, mixed>>  $rhythm
     * @param  list<string>  $sizes
     */
    private static function hasPayoff(array $rhythm, int $start, int $end, array $sizes): bool
    {
        for ($number = $start; $number <= $end; $number++) {
            if (($rhythm[$number]['type'] ?? OutlineRhythm::NONE) !== OutlineRhythm::NONE && in_array($rhythm[$number]['size'] ?? null, $sizes, true)) {
                return true;
            }
        }

        return false;
    }

    /** 本章是否为卷或弧的最后一章；同时是卷末时按卷算。来自运行冻结的作者卷弧。
     * @param  array<string, mixed>|null  $structure
     * @return array{scope: string, title: string, ending_state: string}|null
     */
    public static function milestone(?array $structure, int $chapter): ?array
    {
        $volume = $structure['volume'] ?? null;
        $arc = $structure['arc'] ?? null;
        if (is_array($volume) && (int) ($volume['end'] ?? 0) === $chapter && trim((string) ($volume['ending_state'] ?? '')) !== '') {
            return ['scope' => 'volume', 'title' => (string) $volume['title'], 'ending_state' => trim($volume['ending_state'])];
        }
        if (is_array($arc) && (int) ($arc['end'] ?? 0) === $chapter && trim((string) ($arc['ending_state'] ?? '')) !== '') {
            return ['scope' => 'arc', 'title' => (string) $arc['title'], 'ending_state' => trim($arc['ending_state'])];
        }

        return null;
    }

    /** 落点的中文称呼，例如：卷「三十七贯的穷主簿」。
     * @param  array{scope: string, title: string, ending_state: string}  $milestone
     */
    public static function label(array $milestone): string
    {
        return ($milestone['scope'] === 'volume' ? '卷' : '弧').'「'.$milestone['title'].'」';
    }

    /** 细纲与首稿附加的落点要求。
     * @param  array{scope: string, title: string, ending_state: string}  $milestone
     */
    public static function chapterInstructions(array $milestone, string $step): string
    {
        return "\n本章是".self::label($milestone).'的最后一章，结束时要写到的处境：'.preg_replace('/。+$/u', '', $milestone['ending_state']).'。'
            .($step === 'fine' ? '细纲要安排场景把这个变化落地，' : '')
            .'用人物的行动、对白和旁人的反应写出这个变化已经发生，不要用旁白总结；'.($milestone['scope'] === 'volume' ? '这是一卷的收束，章末钩子指向下一卷，但不要提前写下一卷的事。' : '不要提前写下一段剧情的事。');
    }

    /** 独立检查附加的落点检查要求。
     * @param  array{scope: string, title: string, ending_state: string}  $milestone
     */
    public static function reviewInstructions(array $milestone): string
    {
        return '
卷弧落点检查（只记录，不影响points与hook的判断）：本章是'.self::label($milestone).'的最后一章，计划结束时的处境是「'.preg_replace('/。+$/u', '', $milestone['ending_state']).'」。'
            .'在milestone_review里判断正文有没有写到：reached为这个处境已经在正文里成立，读者能看出变化；partial为只写到一部分、或只在旁白里交代；missing为没有写到。reason一句话说明差在哪里，evidence_ids引用写出这个处境的段落，没有写到时可以为空。';
    }

    /** 独立检查附带的落点检查结构。
     * @param  list<string>  $anchorIds
     */
    public static function reviewSchema(JsonSchema $schema, array $anchorIds): mixed
    {
        return $schema->object([
            'achievement' => $schema->string()->enum(array_keys(self::ACHIEVEMENT))->required(),
            'reason' => $schema->string()->required(),
            'evidence_ids' => $schema->array()->items($schema->string()->enum($anchorIds))->required(),
        ])->withoutAdditionalProperties()->required();
    }

    /** 校验并整理落点检查结果；多给的字段丢掉，未知段落忽略。结论不合格时抛错，由调用方记为未检查。
     * @param  array<string, array{paragraph: int, text: string}>  $anchors
     * @return array{achievement: string, reason: string, evidence: list<array{paragraph: int, quote: string}>}
     */
    public static function parseReview(mixed $value, array $anchors): array
    {
        if (! is_array($value) || ! array_key_exists($value['achievement'] ?? '', self::ACHIEVEMENT) || ! is_string($value['reason'] ?? null)) {
            throw new InvalidArgumentException('milestone_review字段不完整或取值不在允许范围内');
        }
        $evidence = [];
        foreach (array_unique(array_filter((array) ($value['evidence_ids'] ?? []), 'is_string')) as $id) {
            if (isset($anchors[$id])) {
                $evidence[] = ['paragraph' => $anchors[$id]['paragraph'], 'quote' => $anchors[$id]['text']];
            }
        }

        return ['achievement' => $value['achievement'], 'reason' => trim($value['reason']), 'evidence' => $evidence];
    }
}
