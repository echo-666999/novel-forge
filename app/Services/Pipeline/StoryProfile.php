<?php

namespace App\Services\Pipeline;

use App\Models\Novel;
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

    /** 一本书的文风强度。滑杆三档，锁定前可改，锁定后随副本生效。 */
    public const INTENSITIES = ['low' => '低', 'mid' => '中', 'high' => '高'];

    /** 滑杆位置。0 低，1 中，2 高。 */
    public const INTENSITY_POSITIONS = ['low' => 0, 'mid' => 1, 'high' => 2];

    /** 文风参考片段最多保留的字数。只学语气，多出来的丢掉。 */
    public const SAMPLE_LIMIT = 2000;

    /** 可叠加的人味指令。键写入 story_profile.style_boosts，句子注入正文和润色。 */
    public const STYLE_BOOSTS = [
        'short_sentences' => '多用短句：一句一件事，少用长从句和排比。',
        'spoken_dialogue' => '增加口语化对话：对白像活人说话，少用书面说明代替对白。',
        'less_narration' => '减少说明性旁白：少解释人物心理和道理，改成能看见的动作和对白。',
        'rhythm_variation' => '节奏变化：紧的地方用短句连着写，松的地方允许停一下，不要每段一样长。',
        'incidental_detail' => '偶发细节：偶尔写一件和主线无关的小动作或物件，不要每段都解释它的意义。',
        'imperfect_logic' => '非完美逻辑：人物可以误判、嘴硬或暂时想错，不要每人每步都做最合理的选择。',
    ];

    /** 按强度注入的语言约束。中是文风原文，低少用特征，高则顶格。 */
    public const INTENSITY_RULES = [
        'low' => '文风强度：低。少用这种文风的特殊句式、幽默和修辞，句子保持平常；对白可以少于文风建议的比例。禁用词仍然不用。不要为了像这种文风而加腔调。',
        'mid' => '文风强度：中。口吻、句子节奏、对白比例、幽默和用词按文风写。禁用词不用。',
        'high' => '文风强度：高。句式、节奏、幽默手法、情绪和用词都按文风顶格执行，对白和描写里都要能看出来，不要只在一两句里点一下。禁用词一个不用。',
    ];

    /** 题材包字段：键为字段名，值为是否列表。 */
    public const GENRE_FIELDS = ['core_promise' => false, 'payoff_types' => true, 'beat_template' => false, 'world_rules_hints' => false, 'archetypes' => true, 'taboos' => true, 'default_style' => false, 'opening_checklist' => true];

    /** 文风预设字段：键为字段名，值为是否列表。 */
    public const STYLE_FIELDS = ['narrator_attitude' => false, 'sentence_rhythm' => false, 'dialogue_share' => false, 'humor_level' => false, 'humor_devices' => true,
        'emotion_expression' => false, 'vocabulary' => false, 'banned_words' => true, 'samples' => true, 'draft_fragment' => false];

    /** 建书时冻结所选题材包、文风预设、最多两种叠加文风、人味指令和叠加的设定元素（其他题材包，如历史书里的"穿越"）；都没选时返回 null，旧书输入保持不变。
     * @param  list<string>  $elementKeys
     * @param  list<string>  $styleLayerKeys
     * @param  list<string>  $boostKeys
     * @return array<string, mixed>|null
     */
    public static function freeze(?string $genreKey, ?string $styleKey, array $elementKeys = [], ?string $eraKey = null, mixed $intensity = 'mid', array $styleLayerKeys = [], array $boostKeys = []): ?array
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
        $layers = self::styleLayers($styleKey, $styleLayerKeys);
        $boosts = self::boostKeys($boostKeys);
        if ($layers !== [] && ! isset($profile['style'])) {
            throw new InvalidArgumentException('叠加文风须先选定主文风');
        }
        if ($boosts !== [] && ! isset($profile['style'])) {
            throw new InvalidArgumentException('人味指令须先选定主文风');
        }
        if ($layers !== []) {
            $profile['style_layers'] = $layers;
        }
        if ($boosts !== []) {
            $profile['style_boosts'] = $boosts;
        }

        if ($profile === []) {
            return null;
        }

        return ['version' => self::VERSION, 'style_intensity' => self::intensityKey($intensity), ...$profile];
    }

    /** 主文风之外最多两种。与主文风相同或空白的项丢掉；不存在或已停用的项拒绝。
     * @param  list<mixed>  $keys
     * @return list<array{key: string, name: string, version: int, content: array<string, mixed>}>
     */
    public static function styleLayers(?string $primary, array $keys): array
    {
        $chosen = [];
        foreach ($keys as $key) {
            if (! is_string($key) || $key === '' || $key === $primary) {
                continue;
            }
            $chosen[$key] = true;
        }
        if (count($chosen) > 2) {
            throw new InvalidArgumentException('叠加文风最多两种');
        }
        $layers = [];
        foreach (array_keys($chosen) as $key) {
            $preset = StoryPreset::query()->enabled()->where('kind', 'style')->where('key', $key)->first();
            if ($preset === null) {
                throw new InvalidArgumentException('叠加文风「'.$key.'」不存在或已停用');
            }
            $layers[] = ['key' => $preset->key, 'name' => $preset->name, 'version' => $preset->version, 'content' => self::normalize('style', $preset->content)];
        }

        return $layers;
    }

    /** 只保留已知的人味指令，按固定顺序。未知的键拒绝。
     * @param  list<mixed>  $keys
     * @return list<string>
     */
    public static function boostKeys(array $keys): array
    {
        $chosen = [];
        foreach ($keys as $key) {
            if (! is_string($key) || $key === '') {
                continue;
            }
            if (! array_key_exists($key, self::STYLE_BOOSTS)) {
                throw new InvalidArgumentException(self::boostChoiceMessage());
            }
            $chosen[$key] = true;
        }

        return array_values(array_filter(array_keys(self::STYLE_BOOSTS), fn (string $key): bool => isset($chosen[$key])));
    }

    /** 未知人味指令的提示。名称取每条句子冒号前的部分，避免和常量各写一遍。 */
    public static function boostChoiceMessage(): string
    {
        $names = array_map(static fn (string $line): string => explode('：', $line, 2)[0], self::STYLE_BOOSTS);

        return '人味指令只能是'.implode('、', $names);
    }

    /** 导入的 txt 或 md：去掉首尾空白，只留前 2000 字。 */
    public static function referenceExcerpt(string $text): string
    {
        $text = trim($text);

        return mb_strlen($text) <= self::SAMPLE_LIMIT ? $text : mb_substr($text, 0, self::SAMPLE_LIMIT);
    }

    /** 文风参考只收 txt、md 的 UTF-8 文本，并截到 2000 字。 */
    public static function referenceFromUpload(string $filename, string $contents): string
    {
        $name = strtolower($filename);
        if (! str_ends_with($name, '.txt') && ! str_ends_with($name, '.md')) {
            throw new InvalidArgumentException('文风参考只接受 .txt 或 .md');
        }
        if (! mb_check_encoding($contents, 'UTF-8')) {
            throw new InvalidArgumentException('文风参考须是 UTF-8 文本');
        }

        return self::referenceExcerpt($contents);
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
        if (isset($profile['style']) || isset($profile['style_intensity'])) {
            $payload['style_intensity'] = self::INTENSITIES[self::intensityKey($profile['style_intensity'] ?? null)];
        }
        if (($profile['style_layers'] ?? []) !== []) {
            $payload['style_layers'] = array_map(fn (array $layer): array => ['name' => $layer['name'], 'samples' => $layer['content']['samples'] ?? []], $profile['style_layers']);
        }
        $boosts = self::boostLines($profile);
        if ($boosts !== []) {
            $payload['style_boosts'] = $boosts;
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
        $intensity = self::intensityKey($profile['style_intensity'] ?? null);
        $layerNames = array_map(fn (array $layer): string => $layer['name'], $profile['style_layers'] ?? []);
        $how = ! is_array($style) ? '' : '按本书文风「'.$style['name'].'」润色'
            .($layerNames === [] ? '' : '，并带上「'.implode('」「', $layerNames).'」')
            .'（'.self::INTENSITY_RULES[$intensity].'）：'.self::appliedFragment($style['content'], $intensity);
        foreach ($profile['style_layers'] ?? [] as $layer) {
            $how .= '另叠「'.$layer['name'].'」：'.self::appliedFragment($layer['content'], $intensity);
        }
        $boosts = self::boostLines($profile);
        if ($boosts !== []) {
            $how .= implode('', $boosts);
        }

        return trim($how.'只改表达：去掉套话、空泛比喻和程式化小动作，句子长短交错，对白带出各人的腔调；不改事实、情节、人物关系、时间、数字和物件归属，不增删情节。');
    }

    /** 工作台一条问题最多 1000 字。正式稿修订用完整的 polishIntent。 */
    public static function workbenchIssue(array $profile): string
    {
        $intent = self::polishIntent($profile);

        return mb_strlen($intent) <= 1000 ? $intent : mb_substr($intent, 0, 1000);
    }

    /** 已勾选的人味名称，按固定顺序。名称是句子冒号前的部分。
     * @param  array<string, mixed>  $profile
     * @return list<string>
     */
    public static function boostNames(array $profile): array
    {
        return array_map(static fn (string $line): string => explode('：', $line, 2)[0], self::boostLines($profile));
    }

    /** 已勾选的人味句子，按固定顺序。
     * @param  array<string, mixed>  $profile
     * @return list<string>
     */
    public static function boostLines(array $profile): array
    {
        $chosen = [];
        foreach ($profile['style_boosts'] ?? [] as $key) {
            if (is_string($key) && isset(self::STYLE_BOOSTS[$key])) {
                $chosen[$key] = true;
            }
        }
        $lines = [];
        foreach (self::STYLE_BOOSTS as $key => $line) {
            if (isset($chosen[$key])) {
                $lines[] = $line;
            }
        }

        return $lines;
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
        $intensity = self::intensityKey($profile['style_intensity'] ?? null);
        $text = "\n".self::intensityLine($profile);
        if (isset($profile['style'])) {
            $samples = $profile['style']['content']['samples'] ?? [];
            $sampleNote = match (true) {
                $samples === [] => '',
                $intensity === 'low' => '示范段落只供偶尔参照，不要照着腔调写满。',
                $intensity === 'high' => '示范段落的语气要贯穿对白和描写，只学语气、节奏和用词，不照搬其中的人物、情节和句子。',
                default => 'story_profile.style.samples是这种文风的示范段落，只学语气、节奏和用词，不照搬其中的人物、情节和句子。',
            };
            $text .= "\n本书文风「".$profile['style']['name'].'」：'.self::appliedFragment($profile['style']['content'], $intensity).$sampleNote;
        }
        foreach ($profile['style_layers'] ?? [] as $layer) {
            $text .= "\n本书另叠文风「".$layer['name'].'」：'.self::appliedFragment($layer['content'], $intensity);
        }
        $boosts = self::boostLines($profile);
        if ($boosts !== []) {
            $text .= "\n".implode('', $boosts);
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

    /** 文风强度一句。旧书和空值按中。滑杆数字 0、1、2 分别是低、中、高。 */
    public static function intensityKey(mixed $value): string
    {
        if ($value === null || $value === '') {
            return 'mid';
        }
        if (is_string($value) && array_key_exists($value, self::INTENSITIES)) {
            return $value;
        }
        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
            $key = array_search((int) round((float) $value), self::INTENSITY_POSITIONS, true);
            if (is_string($key)) {
                return $key;
            }
        }

        throw new InvalidArgumentException('文风强度只能是低、中、高');
    }

    /** 滑杆用的位置。 */
    public static function intensityPosition(mixed $value): int
    {
        return self::INTENSITY_POSITIONS[self::intensityKey($value)];
    }

    /** 文风强度约束。旧书没有这个字段时按中。 */
    public static function intensityLine(array $profile): string
    {
        return self::INTENSITY_RULES[self::intensityKey($profile['style_intensity'] ?? null)];
    }

    /** 按强度取用文风字段。低只留一点口吻和禁用词；中、高用完整写法，高要求每条都反复出现。作者手写的要求始终保留。
     * @param  array<string, mixed>  $style
     */
    public static function appliedFragment(array $style, string $intensity): string
    {
        $intensity = self::intensityKey($intensity);
        if ($intensity === 'low' && ! filled($style['draft_fragment'] ?? null)) {
            $style = [
                'narrator_attitude' => filled($style['narrator_attitude'] ?? null) ? '可以略带「'.$style['narrator_attitude'].'」，句子仍以平常短句为主' : '',
                'banned_words' => $style['banned_words'] ?? [],
                'humor_level' => 'none',
            ];
        }
        $text = self::fragment($style);

        return $intensity === 'high' ? $text.'以上每一条都要在对白和描写里反复出现。' : $text;
    }

    /** 核心设定锁定前更换题材、文风、叠加文风、人味指令和强度。已有确认快照时拒绝，避免正文和设定各说各的。
     * @param  list<string>  $elementKeys
     * @param  list<string>  $styleLayerKeys
     * @param  list<string>  $boostKeys
     */
    public static function retarget(Novel $novel, ?string $genreKey, ?string $styleKey, array $elementKeys, ?string $eraKey, mixed $intensity, array $styleLayerKeys = [], array $boostKeys = []): void
    {
        if ($novel->settingConfirmations()->exists()) {
            throw new InvalidArgumentException('核心设定已锁定，不能再改题材或文风');
        }
        $novel->update(['story_profile' => self::freeze($genreKey, $styleKey, $elementKeys, $eraKey, $intensity, $styleLayerKeys, $boostKeys)]);
    }
}
