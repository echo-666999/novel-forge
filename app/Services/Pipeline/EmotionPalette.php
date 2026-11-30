<?php

namespace App\Services\Pipeline;

use App\Models\Chapter;
use App\Models\ChapterProgressionCheck;
use App\Models\Novel;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/**
 * 情绪调色：新运行冻结 config.emotion_palette。独立检查顺带记下本章人物的主要情绪（喜、怒、哀、惧、惊或其他，是否外放），只记录；
 * 下一章运行建立时按近几章的记录本地判断"上一章情绪单一""连续几章没有外放情绪"，把提醒冻结进快照，细纲与首稿据此调色。
 */
final class EmotionPalette
{
    public const VERSION = 'c-emotion-palette-v1';

    public const EMOTIONS = ['joy' => '喜', 'anger' => '怒', 'sorrow' => '哀', 'fear' => '惧', 'surprise' => '惊', 'other' => '其他'];

    /** 每章最多记录的情绪条数。 */
    public const MAX_ENTRIES = 6;

    /** 连续多少章没有外放的喜怒哀惧惊就提醒。 */
    public const FLAT_STREAK = 5;

    /** 运行是否冻结了情绪调色。
     * @param  array<string, mixed>  $config
     */
    public static function frozen(array $config): bool
    {
        return ($config['emotion_palette'] ?? null) === self::VERSION;
    }

    /** 检查结构中的 emotions。 */
    public static function schema(JsonSchema $schema): Type
    {
        return $schema->array()->items($schema->object([
            'who' => $schema->string()->required(),
            'emotion' => $schema->string()->enum(array_keys(self::EMOTIONS))->required(),
            'outward' => $schema->boolean()->required(),
        ])->withoutAdditionalProperties())->max(self::MAX_ENTRIES)->required();
    }

    /** 宽松整理：不合格条目丢掉。
     * @return list<array{who: string, emotion: string, outward: bool}>
     */
    public static function parse(mixed $value): array
    {
        $entries = [];
        foreach (is_array($value) && array_is_list($value) ? $value : [] as $entry) {
            if (is_array($entry) && is_string($entry['who'] ?? null) && trim($entry['who']) !== '' && array_key_exists($entry['emotion'] ?? '', self::EMOTIONS) && is_bool($entry['outward'] ?? null) && count($entries) < self::MAX_ENTRIES) {
                $entries[] = ['who' => trim($entry['who']), 'emotion' => $entry['emotion'], 'outward' => $entry['outward']];
            }
        }

        return $entries;
    }

    /** 检查附加：记下本章人物的主要情绪，只记录。 */
    public static function reviewInstructions(): string
    {
        return "\n人物情绪（只记录）：emotions列出本章人物的主要情绪，最多".self::MAX_ENTRIES.'条：who谁，emotion为joy喜、anger怒、sorrow哀、fear惧、surprise惊或other其他，outward表示是否外放（笑出声、拍桌、掉泪、吓得跳起来这类写出来的反应为true，只在心里或一笔带过为false）。';
    }

    /** 按近几章正式版本检查记下的情绪，判断是否需要提醒；记录不足时不提醒。
     * @return list<string>
     */
    public static function reminders(Novel $novel, int $chapterNumber): array
    {
        $records = [];
        foreach (Chapter::where('novel_id', $novel->id)->whereBetween('number', [max(1, $chapterNumber - self::FLAT_STREAK), $chapterNumber - 1])->whereNotNull('formal_version_id')->orderBy('number')->get() as $chapter) {
            $emotions = ChapterProgressionCheck::where('chapter_id', $chapter->id)->where('version_id', $chapter->formal_version_id)->latest('id')->first()?->result['emotions'] ?? null;
            if (is_array($emotions)) {
                $records[(int) $chapter->number] = $emotions;
            }
        }

        return self::assess($records, $chapterNumber);
    }

    /** 本地判断：上一章只有一种情绪；连续若干章没有外放的喜怒哀惧惊。
     * @param  array<int, list<array{who: string, emotion: string, outward: bool}>>  $records  章号 => 情绪记录
     * @return list<string>
     */
    public static function assess(array $records, int $chapterNumber): array
    {
        $reminders = [];
        $last = $records[$chapterNumber - 1] ?? null;
        if ($last !== null) {
            $kinds = array_values(array_unique(array_column($last, 'emotion')));
            if (count($kinds) < 2) {
                $reminders[] = '上一章情绪单一（只有'.($kinds === [] ? '平淡' : self::EMOTIONS[$kinds[0]]).'），本章换一种情绪色彩，至少写出两种情绪的起伏';
            }
        }
        $window = range($chapterNumber - self::FLAT_STREAK, $chapterNumber - 1);
        $complete = array_diff($window, array_keys($records)) === [] && $window[0] >= 1;
        $outward = collect($records)->only($window)->flatten(1)->contains(fn (array $entry): bool => $entry['outward'] && $entry['emotion'] !== 'other');
        if ($complete && ! $outward) {
            $reminders[] = '近'.self::FLAT_STREAK.'章没有一处外放的喜怒哀惧惊，本章至少让一个人物把情绪外放出来（笑出声、拍桌子、掉眼泪、吓一跳），写出身体反应和旁人的反应';
        }

        return $reminders;
    }

    /** 细纲与首稿附加的情绪提醒。
     * @param  list<string>  $reminders
     */
    public static function planInstructions(array $reminders): string
    {
        return $reminders === [] ? '' : "\n情绪调色：".implode('；', $reminders).'。';
    }

    /** 章节页的一行概括。
     * @param  list<array{who: string, emotion: string, outward: bool}>  $emotions
     */
    public static function summary(array $emotions): string
    {
        return $emotions === [] ? '没有记录到明显情绪' : implode('、', array_map(fn (array $entry): string => $entry['who'].self::EMOTIONS[$entry['emotion']].($entry['outward'] ? '（外放）' : ''), $emotions));
    }
}
