<?php

namespace App\Services\Pipeline;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use InvalidArgumentException;
use JsonException;

/** 分批大纲契约；结构门禁不能替代作者对推进点语义的审阅。 */
final class OutlineSchema
{
    public const VERSION = 'b03-outline-v1';

    public const CHANGE_TYPES = ['information', 'decision', 'relationship', 'resource', 'position', 'risk'];

    /** 推进点口径第二版：兑现和情绪立场本身也算推进（新计划冻结 config.reader_points）。 */
    public const READER_POINTS = 'c-reader-points-v1';

    public const READER_CHANGE_TYPES = [...self::CHANGE_TYPES, 'payoff', 'emotion'];

    /** 首批带全书走向，后续批次只返回章节和延续摘要，不能悄悄重写走向。
     * @param  list<string>  $advantageEdges  有主角优势卡时每章另填 advantage_uses；空列表表示旧计划
     * @return array<string, Type>
     */
    public static function schema(JsonSchema $schema, int $start, int $end, int $total, ?array $rhythm = null, bool $foreshadows = false, bool $threads = false, bool $readerPoints = false, ?bool $withRoadmap = null, array $advantageEdges = []): array
    {
        // 有全书大纲的计划，首批章节也不再输出全书走向；旧计划按首批是否从第1章开始判断。
        $withRoadmap ??= $start === 1;
        $point = $schema->object(self::strings($schema, ['subject', 'before', 'action', 'after', 'verification']) + [
            'change_type' => $schema->string()->enum($readerPoints ? self::READER_CHANGE_TYPES : self::CHANGE_TYPES)->required(),
        ])->withoutAdditionalProperties();
        $chapter = $schema->object(self::strings($schema, ['title', 'summary', 'objective', 'conflict', 'hook']) + [
            'chapter_number' => $schema->integer()->min($start)->max($end)->required(),
            'progression_points' => $schema->array()->items($point)->min(1)->max(3)->required(),
            // 冻结了爽点节奏的计划每章另有兑现点、情绪最高点与钩子类型。
            ...($rhythm === null ? [] : ['rhythm' => OutlineRhythm::schema($schema, $rhythm)]),
            // 冻结了多线编排的计划每章另有主推线索、视角人物与短切镜头。
            ...($threads ? ['threads' => OutlineThreads::chapterSchema($schema)] : []),
            // 有主角优势卡的计划：每章填写会用到的原文，用不到就留空数组。同一项后文还可以再填。
            ...($advantageEdges === [] ? [] : ['advantage_uses' => $schema->array()->items($schema->string()->enum($advantageEdges))->max(count($advantageEdges))->required()]),
        ])->withoutAdditionalProperties();
        $fields = [
            'chapters' => $schema->array()->items($chapter)->min($end - $start + 1)->max($end - $start + 1)->required(),
            'handoff' => $schema->object(self::strings($schema, ['continuity_summary']) + [
                'open_threads' => $schema->array()->items($schema->string())->required(),
            ])->withoutAdditionalProperties()->required(),
        ];
        if ($withRoadmap) {
            $fields['roadmap'] = $schema->object(self::strings($schema, ['whole_story_summary', 'ending_direction']) + [
                'major_turning_points' => $schema->array()->items($schema->object([
                    'chapter_number' => $schema->integer()->min(1)->max($total)->required(),
                    'change' => $schema->string()->required(),
                ])->withoutAdditionalProperties())->min(1)->required(),
                // 冻结了自动登记伏笔的计划，首批另列长程伏笔。
                ...($foreshadows ? ['foreshadows' => OutlineForeshadows::schema($schema, $total)] : []),
                ...($threads ? ['threads' => OutlineThreads::roadmapSchema($schema)] : []),
            ])->withoutAdditionalProperties()->required();
        }

        return $fields;
    }

    /** 严格解析整批；任何章节不合格时整批不接纳，不做截断或自动补章。
     * @param  array{threads: list<array<string, string>>|null, protagonist: string}|null  $threads  多线编排：后续批次给出首批定义的线索，首批为 null 时从本批 roadmap 取
     * @param  list<string>  $advantageEdges  有主角优势卡时校验 advantage_uses；空列表表示旧计划
     * @return array<string, mixed>
     */
    public static function parse(string $text, int $start, int $end, int $total, ?array $rhythm = null, bool $foreshadows = false, ?array $threads = null, bool $readerPoints = false, ?bool $withRoadmap = null, array $advantageEdges = []): array
    {
        $withRoadmap ??= $start === 1;
        try {
            $data = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('大纲不是完整有效的 JSON');
        }
        // 模型偶尔在顶层多给说明字段（如 chapters_note）：不进入任何结果，直接丢掉，必需字段仍严格校验。
        $allowed = $withRoadmap ? ['chapters', 'handoff', 'roadmap'] : ['chapters', 'handoff'];
        if (is_array($data) && ! array_is_list($data)) {
            $data = array_intersect_key($data, array_flip($allowed));
        }
        self::keys($data, $allowed);
        self::list($data['chapters']);
        if (count($data['chapters']) !== $end - $start + 1) {
            throw new InvalidArgumentException('本批章节数与冻结范围不一致');
        }
        // 多线编排只是提醒性的结构：线索与章节线索字段宽松整理，不合格的部分退回默认，不让整批失败。
        $threadList = null;
        if ($threads !== null) {
            $threadList = $threads['threads'] ?? OutlineThreads::parseThreads(is_array($data['roadmap'] ?? null) ? ($data['roadmap']['threads'] ?? null) : null);
            if ($withRoadmap && is_array($data['roadmap'] ?? null)) {
                unset($data['roadmap']['threads']);
            }
        }
        foreach ($data['chapters'] as $i => &$chapter) {
            $chapterThreads = null;
            if ($threadList !== null && is_array($chapter)) {
                $chapterThreads = OutlineThreads::parseChapter($chapter['threads'] ?? null, array_column($threadList, 'key'), $threads['protagonist']);
                unset($chapter['threads']);
            }
            // 本章会用到的优势原文单独收下：空数组表示本章没有相关的手艺、人或事，不写进章计划。
            $acceptedUses = [];
            if ($advantageEdges !== []) {
                if (! is_array($chapter) || ! array_key_exists('advantage_uses', $chapter) || ! is_array($chapter['advantage_uses']) || ! array_is_list($chapter['advantage_uses'])) {
                    throw new InvalidArgumentException('主角优势本章缺少advantage_uses');
                }
                foreach ($chapter['advantage_uses'] as $edge) {
                    if (! is_string($edge) || ! in_array($edge, $advantageEdges, true)) {
                        throw new InvalidArgumentException('主角优势「'.(is_string($edge) ? $edge : '').'」不在设定卡片里');
                    }
                    if (in_array($edge, $acceptedUses, true)) {
                        throw new InvalidArgumentException('主角优势「'.$edge.'」在同一章里重复了');
                    }
                    $acceptedUses[] = $edge;
                }
                unset($chapter['advantage_uses']);
            }
            self::stringObject($chapter, ['title', 'summary', 'objective', 'conflict', 'hook'], $rhythm === null ? ['chapter_number', 'progression_points'] : ['chapter_number', 'progression_points', 'rhythm']);
            if ($rhythm !== null) {
                $chapter['rhythm'] = OutlineRhythm::parse($chapter['rhythm'], $rhythm, $start + $i);
            }
            if ($chapterThreads !== null) {
                $chapter['threads'] = $chapterThreads;
            }
            if ($acceptedUses !== []) {
                $chapter['advantage_uses'] = $acceptedUses;
            }
            if (! is_int($chapter['chapter_number']) || $chapter['chapter_number'] !== $start + $i || mb_strlen($chapter['title']) > 255 || preg_match('/^第\s*[0-9一二三四五六七八九十百千万零〇]+\s*章[\s：:]*$/u', trim($chapter['title'])) === 1) {
                throw new InvalidArgumentException('章序不连续或章名只是占位符');
            }
            self::list($chapter['progression_points']);
            if (count($chapter['progression_points']) < 1 || count($chapter['progression_points']) > 3) {
                throw new InvalidArgumentException('每章必须有1至3条推进点');
            }
            foreach ($chapter['progression_points'] as $j => &$point) {
                self::stringObject($point, ['subject', 'before', 'action', 'after', 'verification', 'change_type']);
                if (! in_array($point['change_type'], $readerPoints ? self::READER_CHANGE_TYPES : self::CHANGE_TYPES, true) || self::compact($point['before']) === self::compact($point['after'])) {
                    throw new InvalidArgumentException('推进点缺少可辨认的前后变化');
                }
                $point['id'] = 'chapter-'.$chapter['chapter_number'].'-point-'.($j + 1);
            }
            unset($point);
        }
        unset($chapter);
        self::stringObject($data['handoff'], ['continuity_summary'], ['open_threads']);
        self::texts($data['handoff']['open_threads']);
        // 伏笔只是建议：单独宽松整理，不合格的条目丢弃，不让整批失败。
        $foreshadowDropped = null;
        if ($withRoadmap && $foreshadows && is_array($data['roadmap'])) {
            $parsedForeshadows = OutlineForeshadows::parse($data['roadmap']['foreshadows'] ?? null, $total);
            unset($data['roadmap']['foreshadows']);
            $foreshadowDropped = $parsedForeshadows['dropped'];
        }
        if ($withRoadmap) {
            self::stringObject($data['roadmap'], ['whole_story_summary', 'ending_direction'], ['major_turning_points']);
            self::list($data['roadmap']['major_turning_points']);
            if ($data['roadmap']['major_turning_points'] === []) {
                throw new InvalidArgumentException('全书走向缺少主要转折');
            }
            foreach ($data['roadmap']['major_turning_points'] as &$turn) {
                self::stringObject($turn, ['change'], ['chapter_number']);
                if (! is_int($turn['chapter_number']) || $turn['chapter_number'] < 1 || $turn['chapter_number'] > $total) {
                    throw new InvalidArgumentException('全书转折章序越界');
                }
            }
            unset($turn);
        }
        if ($threadList !== null && $withRoadmap) {
            $data['roadmap']['threads'] = $threadList;
        }
        if ($foreshadowDropped !== null) {
            $data['roadmap']['foreshadows'] = $parsedForeshadows['items'];
            $data['foreshadow_dropped'] = $foreshadowDropped;
        }

        return $data;
    }

    /** 构造必填文本属性。
     * @param  list<string>  $names
     * @return array<string, Type>
     */
    private static function strings(JsonSchema $schema, array $names): array
    {
        $result = [];
        foreach ($names as $name) {
            $result[$name] = $schema->string()->required();
        }

        return $result;
    }

    /** 约定字段必须齐全；多出的字段丢掉。
     * @param  list<string>  $names
     */
    private static function keys(mixed &$value, array $names): void
    {
        if (! is_array($value) || array_is_list($value) || array_diff($names, array_keys($value)) !== []) {
            throw new InvalidArgumentException('大纲字段结构不正确');
        }
        $value = array_intersect_key($value, array_flip($names));
    }

    /** 校验非空白文本字段。
     * @param  list<string>  $names
     * @param  list<string>  $extra
     */
    private static function stringObject(mixed &$value, array $names, array $extra = []): void
    {
        self::keys($value, [...$names, ...$extra]);
        foreach ($names as $name) {
            self::text($value[$name]);
        }
    }

    /** 数组必须是 JSON 顺序列表。 */
    private static function list(mixed $value): void
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException('大纲列表类型不正确');
        }
    }

    /** 延续线索允许为空，但每条线索必须有内容。 */
    private static function texts(mixed $value): void
    {
        self::list($value);
        foreach ($value as $text) {
            self::text($text);
        }
    }

    /** Unicode 空白不算有效内容。 */
    private static function text(mixed $value): void
    {
        if (! is_string($value) || preg_match('/(*UCP)\S/u', $value) !== 1) {
            throw new InvalidArgumentException('大纲文本为空或类型不正确');
        }
    }

    /** 比较前后状态时忽略空白差异，不把排版变化冒充情节推进。 */
    private static function compact(string $value): string
    {
        return preg_replace('/(*UCP)\s/u', '', $value);
    }
}
