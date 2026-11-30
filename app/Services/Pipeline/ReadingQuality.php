<?php

namespace App\Services\Pipeline;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/**
 * 阅读体验评审（只记录）：新运行冻结 config.reading_quality，独立检查顺带给六个维度打 1–5 分，并写一句最该改的地方。
 * 不影响检查结论，也不触发修订；作者可在章节页给同样的维度打分，用来校准模型评分，校准后再决定是否启用自动重写。
 */
final class ReadingQuality
{
    public const VERSION = 'c-reading-quality-v1';

    /** 维度：键 => 中文名与评分说明。AI腔一项分数越高越不像 AI 写的。 */
    public const DIMENSIONS = [
        'payoff' => ['爽感', '本章计划的兑现是否写出了"爽"，而不只是"提到了"'],
        'emotion' => ['情绪', '有没有让读者跟着急、气、笑、心疼的地方'],
        'voice' => ['人物辨识度', '遮住名字能否分辨说话人'],
        'pacing' => ['节奏', '有没有拖沓、反复交代、原地踏步（分高表示节奏好）'],
        'style_fit' => ['文风贴合', '与所选文风是否一致'],
        'ai_tone' => ['AI腔', '套话、空泛比喻、程式化小动作（分高表示AI腔少）'],
    ];

    /** 运行是否冻结了阅读体验评审。
     * @param  array<string, mixed>  $config
     */
    public static function frozen(array $config): bool
    {
        return ($config['reading_quality'] ?? null) === self::VERSION;
    }

    /** 检查结构中的 reading_quality。 */
    public static function schema(JsonSchema $schema): Type
    {
        $fields = [];
        foreach (array_keys(self::DIMENSIONS) as $key) {
            $fields[$key] = $schema->integer()->min(1)->max(5)->required();
        }

        return $schema->object([...$fields, 'top_fix' => $schema->string()->required()])->withoutAdditionalProperties()->required();
    }

    /** 宽松整理：分数取 1–5 的整数，缺失的维度不记；没有任何合格分数时返回 null。
     * @return array{scores: array<string, int>, top_fix: string}|null
     */
    public static function parse(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }
        $scores = [];
        foreach (array_keys(self::DIMENSIONS) as $key) {
            if (is_int($value[$key] ?? null) && $value[$key] >= 1 && $value[$key] <= 5) {
                $scores[$key] = $value[$key];
            }
        }

        return $scores === [] ? null : ['scores' => $scores, 'top_fix' => is_string($value['top_fix'] ?? null) ? trim($value['top_fix']) : ''];
    }

    /** 检查附加说明。 */
    public static function reviewInstructions(): string
    {
        $dimensions = implode('；', array_map(fn (string $key, array $item): string => $key.'（'.$item[0].'）：'.$item[1], array_keys(self::DIMENSIONS), self::DIMENSIONS));

        return "\n阅读体验（只记录，不影响检查结论）：reading_quality按读者感受给1至5分，3分是及格、5分是让人想追下一章。".$dimensions.'。top_fix用一句话写本章最该改的一处（指出段落和改法）。打分要拉开差距，不要都给3或4分。';
    }

    /** 章节页一行：各维度分数。
     * @param  array<string, int>  $scores
     */
    public static function line(array $scores): string
    {
        return implode(' · ', array_map(fn (string $key): string => self::DIMENSIONS[$key][0].' '.$scores[$key], array_keys(array_intersect_key(self::DIMENSIONS, $scores))));
    }
}
