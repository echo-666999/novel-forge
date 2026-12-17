<?php

namespace App\Services\Pipeline;

use App\Models\StoryPreset;
use InvalidArgumentException;

/**
 * 本书的题材包与文风预设：建书时从后台列表整份复制进 novels.story_profile，随作者输入冻结进设定、大纲和正文。
 * 设定与大纲直接读取冻结输入里的整份副本；正文另附渲染好的写法要求与示范段落。
 */
final class StoryProfile
{
    public const VERSION = 'c-story-profile-v1';

    public const HUMOR_LEVELS = ['none' => '无', 'low' => '低', 'mid' => '中', 'high' => '高'];

    /** 题材包字段：键为字段名，值为是否列表。 */
    public const GENRE_FIELDS = ['core_promise' => false, 'payoff_types' => true, 'beat_template' => false, 'world_rules_hints' => false, 'archetypes' => true, 'taboos' => true, 'default_style' => false, 'opening_checklist' => true];

    /** 文风预设字段：键为字段名，值为是否列表。 */
    public const STYLE_FIELDS = ['narrator_attitude' => false, 'sentence_rhythm' => false, 'dialogue_share' => false, 'humor_level' => false, 'humor_devices' => true,
        'emotion_expression' => false, 'vocabulary' => false, 'banned_words' => true, 'samples' => true, 'draft_fragment' => false];

    /** 建书时冻结所选题材包、文风预设和叠加的设定元素（其他题材包，如历史书里的"穿越"）；都没选时返回 null，旧书输入保持不变。
     * @param  list<string>  $elementKeys
     * @return array<string, mixed>|null
     */
    public static function freeze(?string $genreKey, ?string $styleKey, array $elementKeys = [], ?string $eraKey = null): ?array
    {
        $profile = [];
        foreach (['genre' => $genreKey, 'style' => $styleKey, 'era' => $eraKey] as $kind => $key) {
            if (blank($key)) {
                continue;
            }
            $preset = StoryPreset::query()->enabled()->where('kind', $kind)->where('key', $key)->first();
            if ($preset === null) {
                throw new InvalidArgumentException(StoryPreset::KINDS[$kind].'「'.$key.'」不存在或已停用');
            }
            $profile[$kind] = ['key' => $preset->key, 'name' => $preset->name, 'version' => $preset->version, 'content' => self::normalize($kind, $preset->content)];
        }
        $elements = [];
        foreach (array_values(array_unique(array_filter($elementKeys, fn (mixed $key): bool => is_string($key) && $key !== '' && $key !== $genreKey))) as $key) {
            $preset = StoryPreset::query()->enabled()->where('kind', 'genre')->where('key', $key)->first();
            if ($preset === null) {
                throw new InvalidArgumentException('设定元素「'.$key.'」不存在或已停用');
            }
            $elements[] = ['key' => $preset->key, 'name' => $preset->name, 'version' => $preset->version, 'content' => self::normalize('genre', $preset->content)];
        }
        if ($elements !== []) {
            $profile['elements'] = $elements;
        }

        return $profile === [] ? null : ['version' => self::VERSION, ...$profile];
    }

    /** 校验并整理一份内容：只保留已知字段，文本去空白，列表去空项；爽点权重为0至100的整数。
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    public static function normalize(string $kind, array $content): array
    {
        if ($kind === 'era') {
            return self::normalizeEra($content);
        }
        $fields = match ($kind) {
            'genre' => self::GENRE_FIELDS,
            'style' => self::STYLE_FIELDS,
            default => throw new InvalidArgumentException('未知的预设类别'),
        };
        $normalized = [];
        foreach ($fields as $field => $isList) {
            $value = $content[$field] ?? ($isList ? [] : '');
            if ($field === 'payoff_types') {
                $normalized[$field] = array_values(array_filter(array_map(fn (mixed $item): array => ['name' => trim((string) ($item['name'] ?? '')), 'weight' => max(0, min(100, (int) ($item['weight'] ?? 0)))],
                    is_array($value) ? $value : []), fn (array $item): bool => $item['name'] !== ''));

                continue;
            }
            $normalized[$field] = $isList
                ? array_values(array_filter(array_map(fn (mixed $item): string => trim((string) $item), is_array($value) ? $value : []), fn (string $item): bool => $item !== ''))
                : trim((string) $value);
        }
        if ($kind === 'style' && ! array_key_exists($normalized['humor_level'], self::HUMOR_LEVELS)) {
            $normalized['humor_level'] = 'none';
        }

        return $normalized;
    }

    /** 时代资料：作者确认过的时代常理、机构职权、口语称谓、不用的词、钱和度量；空项丢掉。
     * @param  array<string, mixed>  $content
     * @return array{era_norms: list<string>, institutions: list<array{who: string, can: string, cannot: string, channel: string}>, address: list<array{say: string, avoid: string}>, avoid_words: list<string>, money_measure: string}
     */
    public static function normalizeEra(array $content): array
    {
        $text = fn (mixed $value): string => is_scalar($value) ? trim((string) $value) : '';
        $strings = fn (mixed $list): array => array_values(array_filter(array_map($text, is_array($list) ? $list : []), fn (string $item): bool => $item !== ''));
        $objects = fn (mixed $list, array $fields, array $required): array => array_values(array_filter(array_map(fn (mixed $item): array => array_combine($fields, array_map(fn (string $field): string => $text(is_array($item) ? ($item[$field] ?? '') : ''), $fields)),
            is_array($list) ? $list : []), fn (array $item): bool => ! in_array('', array_intersect_key($item, array_flip($required)), true)));

        return ['era_norms' => $strings($content['era_norms'] ?? null),
            'institutions' => $objects($content['institutions'] ?? null, ['who', 'can', 'cannot', 'channel'], ['who', 'can', 'cannot']),
            'address' => $objects($content['address'] ?? null, ['say', 'avoid'], ['say', 'avoid']),
            'avoid_words' => $strings($content['avoid_words'] ?? null),
            'money_measure' => $text($content['money_measure'] ?? '')];
    }

    /** 题材包与设定元素给出的开篇必备交代项，去重后按出现顺序返回；没有题材包时为空。
     * @param  array<string, mixed>|null  $profile
     * @return list<string>
     */
    public static function openingChecklist(?array $profile): array
    {
        $packs = [...(isset($profile['genre']) ? [$profile['genre']] : []), ...($profile['elements'] ?? [])];

        return array_values(array_unique(array_merge([], ...array_map(fn (array $pack): array => $pack['content']['opening_checklist'] ?? [], $packs))));
    }

    /** 正文写法要求：作者手改过的 draft_fragment 优先，否则按各字段渲染。
     * @param  array<string, mixed>  $style
     */
    public static function fragment(array $style): string
    {
        if (filled($style['draft_fragment'] ?? null)) {
            return $style['draft_fragment'];
        }
        $parts = array_filter([
            filled($style['narrator_attitude'] ?? null) ? '叙述口吻：'.$style['narrator_attitude'] : null,
            filled($style['sentence_rhythm'] ?? null) ? '句子节奏：'.$style['sentence_rhythm'] : null,
            filled($style['dialogue_share'] ?? null) ? '对白约占全章'.$style['dialogue_share'] : null,
            ($style['humor_level'] ?? 'none') === 'none' ? null : '幽默程度'.self::HUMOR_LEVELS[$style['humor_level']].($style['humor_devices'] === [] ? '' : '，手法以'.implode('、', $style['humor_devices']).'为主'),
            filled($style['emotion_expression'] ?? null) ? '情绪表达：'.$style['emotion_expression'] : null,
            filled($style['vocabulary'] ?? null) ? '用词：'.$style['vocabulary'] : null,
            ($style['banned_words'] ?? []) === [] ? null : '不用这些词：'.implode('、', $style['banned_words']),
        ]);

        return implode('；', $parts).'。';
    }

    /** 正文请求附带的题材与文风资料：题材取读者承诺、爽点与禁忌，文风取示范段落。
     * @param  array<string, mixed>  $profile
     * @return array<string, mixed>
     */
    public static function bodyPayload(array $profile): array
    {
        $payload = [];
        if (isset($profile['genre'])) {
            $genre = $profile['genre']['content'];
            $payload['genre'] = ['name' => $profile['genre']['name'], 'core_promise' => $genre['core_promise'], 'payoff_types' => $genre['payoff_types'], 'taboos' => $genre['taboos']];
        }
        if (isset($profile['style'])) {
            $payload['style'] = ['name' => $profile['style']['name'], 'samples' => $profile['style']['content']['samples']];
        }

        return $payload;
    }

    /** 新书才把一两段示范贴进系统指令。默认指令仍只说明去哪里看示范。 */
    public const SAMPLE_VERSION = 'c-sample-instruction-v1';

    /** 风格化润色的修订意图：有文风时带上写法要求，没有时只要求去套话、对白分出人物腔调。
     * @param  array<string, mixed>  $profile
     */
    public static function polishIntent(array $profile): string
    {
        $style = $profile['style'] ?? null;
        $how = ! is_array($style) ? '' : '按本书文风「'.$style['name'].'」润色：'.self::fragment($style['content']);

        return trim($how.'只改表达：去掉套话、空泛比喻和程式化小动作，句子长短交错，对白带出各人的腔调；不改事实、情节、人物关系、时间、数字和物件归属，不增删情节。');
    }

    /** 贴进系统指令的示范：最多两段。没有示范时为空，调用方可以不追加。
     * @param  array<string, mixed>  $profile
     */
    public static function sampleInstructions(array $profile): string
    {
        $samples = [];
        foreach (array_slice($profile['style']['content']['samples'] ?? [], 0, 2) as $sample) {
            if (is_string($sample) && trim($sample) !== '') {
                $samples[] = trim($sample);
            }
        }
        if ($samples === []) {
            return '';
        }
        $lines = [];
        foreach ($samples as $index => $sample) {
            $lines[] = ($index + 1).'. '.$sample;
        }

        return "\n示范段落（只学语气、节奏和用词，不照搬其中的人物、情节和句子）：\n".implode("\n", $lines);
    }

    /** 首稿、文字修复与修订附加的写法要求。
     * @param  array<string, mixed>  $profile
     */
    public static function instructions(array $profile): string
    {
        $text = '';
        if (isset($profile['style'])) {
            $text .= "\n本书文风「".$profile['style']['name'].'」：'.self::fragment($profile['style']['content'])
                .($profile['style']['content']['samples'] === [] ? '' : 'story_profile.style.samples是这种文风的示范段落，只学语气、节奏和用词，不照搬其中的人物、情节和句子。');
        }
        if (isset($profile['genre'])) {
            $text .= "\n本书题材「".$profile['genre']['name'].'」：给读者的承诺是'.preg_replace('/。+$/u', '', $profile['genre']['content']['core_promise']).'。本章要让读者感到这个承诺在兑现或在蓄力。'
                .($profile['genre']['content']['taboos'] === [] ? '' : '题材禁忌：'.implode('；', $profile['genre']['content']['taboos']).'。');
        }
        foreach ($profile['elements'] ?? [] as $element) {
            $content = $element['content'];
            $text .= "\n本书叠加设定元素「".$element['name'].'」：'.(filled($content['world_rules_hints']) ? preg_replace('/。+$/u', '', $content['world_rules_hints']).'。' : '')
                .($content['taboos'] === [] ? '' : '禁忌：'.implode('；', $content['taboos']).'。');
        }

        return $text;
    }
}
