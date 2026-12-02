<?php

namespace App\Services\Pipeline;

use App\Models\Chapter;
use App\Models\ChapterProgressionCheck;
use App\Models\Novel;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use InvalidArgumentException;

/**
 * 章末交接与故事时钟：独立检查顺带记下本章结束时的故事时间、人物所在和新留下的约定（只记录）；
 * 下一章细纲与首稿先接住上一章到期的约定，章末只按章纲钩子收束、不另起新约定。
 * 新运行冻结 config.chapter_handoff；上一章的交接在运行建立时从其正式版本的检查结果冻结进快照。
 */
final class ChapterHandoff
{
    public const VERSION = 'c-chapter-handoff-v1';

    /** 第二版另记本章人物用过的小动作和口头禅，下一章避开（新运行冻结）。 */
    public const GESTURE_VERSION = 'c-chapter-handoff-v2';

    /** 第三版另记主要人物的住处与此刻所在，下一章据此安排谁在哪里（新运行冻结）。 */
    public const WHEREABOUTS_VERSION = 'c-chapter-handoff-v3';

    /** 每章最多记录的人物所在条数。 */
    public const MAX_WHEREABOUTS = 8;

    /** 每章最多记录的小动作数；下一章回看的章数。 */
    public const MAX_GESTURES = 8;

    public const GESTURE_WINDOW = 3;

    /** 下一章最多列出的小动作条数。 */
    public const GESTURE_LIMIT = 10;

    /** 每章最多记录的约定数。 */
    public const MAX_PROMISES = 5;

    /** 运行是否冻结了章末交接。
     * @param  array<string, mixed>  $config
     */
    public static function frozen(array $config): bool
    {
        return in_array($config['chapter_handoff'] ?? null, [self::VERSION, self::GESTURE_VERSION, self::WHEREABOUTS_VERSION], true);
    }

    /** 运行是否冻结了小动作记录。
     * @param  array<string, mixed>  $config
     */
    public static function gestures(array $config): bool
    {
        return in_array($config['chapter_handoff'] ?? null, [self::GESTURE_VERSION, self::WHEREABOUTS_VERSION], true);
    }

    /** 运行是否冻结了人物所在记录。
     * @param  array<string, mixed>  $config
     */
    public static function whereabouts(array $config): bool
    {
        return ($config['chapter_handoff'] ?? null) === self::WHEREABOUTS_VERSION;
    }

    /** 检查结构中的 handoff。 */
    public static function schema(JsonSchema $schema, bool $gestures = false, bool $whereabouts = false): Type
    {
        $promise = $schema->object([
            'who' => $schema->string()->required(),
            'when' => $schema->string()->required(),
            'what' => $schema->string()->required(),
            'planned' => $schema->boolean()->required(),
        ])->withoutAdditionalProperties();

        return $schema->object([
            'story_time' => $schema->string()->required(),
            'location' => $schema->string()->required(),
            'open_promises' => $schema->array()->items($promise)->max(self::MAX_PROMISES)->required(),
            ...($gestures ? ['gestures' => $schema->array()->items($schema->object([
                'who' => $schema->string()->required(),
                'gesture' => $schema->string()->required(),
            ])->withoutAdditionalProperties())->max(self::MAX_GESTURES)->required()] : []),
            ...($whereabouts ? ['whereabouts' => $schema->array()->items($schema->object([
                'who' => $schema->string()->required(),
                'lives_at' => $schema->string()->required(),
                'now_at' => $schema->string()->required(),
            ])->withoutAdditionalProperties())->max(self::MAX_WHEREABOUTS)->required()] : []),
        ])->withoutAdditionalProperties()->required();
    }

    /** 校验检查返回的交接；不合格由调用方记为未检查。
     * @return array{story_time: string, location: string, open_promises: list<array{who: string, when: string, what: string, planned: bool}>}
     */
    public static function parse(mixed $handoff, bool $gestures = false, bool $whereabouts = false): array
    {
        if (! is_array($handoff) || ! self::filled($handoff['story_time'] ?? null) || ! self::filled($handoff['location'] ?? null) || ! is_array($handoff['open_promises'] ?? null) || ! array_is_list($handoff['open_promises'])) {
            throw new InvalidArgumentException('章末交接结构不正确');
        }
        $promises = [];
        foreach (array_slice($handoff['open_promises'], 0, self::MAX_PROMISES) as $promise) {
            if (! is_array($promise) || ! self::filled($promise['who'] ?? null) || ! self::filled($promise['when'] ?? null) || ! self::filled($promise['what'] ?? null) || ! is_bool($promise['planned'] ?? null)) {
                throw new InvalidArgumentException('章末约定结构不正确');
            }
            $promises[] = ['who' => trim($promise['who']), 'when' => trim($promise['when']), 'what' => trim($promise['what']), 'planned' => $promise['planned']];
        }

        $result = ['story_time' => trim($handoff['story_time']), 'location' => trim($handoff['location']), 'open_promises' => $promises];
        // 小动作只是避重提示：不合格的条目丢掉，不让交接记为未检查。
        if ($gestures) {
            $result['gestures'] = array_values(array_slice(array_map(fn (array $item): array => ['who' => trim($item['who']), 'gesture' => trim($item['gesture'])],
                array_filter(is_array($handoff['gestures'] ?? null) ? $handoff['gestures'] : [], fn (mixed $item): bool => is_array($item) && self::filled($item['who'] ?? null) && self::filled($item['gesture'] ?? null))), 0, self::MAX_GESTURES));
        }
        // 人物所在同样只是衔接依据：不合格的条目丢掉。
        if ($whereabouts) {
            $result['whereabouts'] = array_values(array_slice(array_map(fn (array $item): array => ['who' => trim($item['who']), 'lives_at' => trim($item['lives_at']), 'now_at' => trim($item['now_at'])],
                array_filter(is_array($handoff['whereabouts'] ?? null) ? $handoff['whereabouts'] : [], fn (mixed $item): bool => is_array($item) && self::filled($item['who'] ?? null) && self::filled($item['lives_at'] ?? null) && self::filled($item['now_at'] ?? null))), 0, self::MAX_WHEREABOUTS));
        }

        return $result;
    }

    /** 前几章正式版本检查时记下的人物小动作，按人物和动作合并，标出出现的章号；没有记录时为空。
     * @return list<array{who: string, gesture: string, chapters: list<int>}>
     */
    public static function recentGestures(Novel $novel, int $chapterNumber): array
    {
        $merged = [];
        foreach (Chapter::where('novel_id', $novel->id)->whereBetween('number', [max(1, $chapterNumber - self::GESTURE_WINDOW), $chapterNumber - 1])->whereNotNull('formal_version_id')->orderBy('number')->get() as $chapter) {
            $gestures = ChapterProgressionCheck::where('chapter_id', $chapter->id)->where('version_id', $chapter->formal_version_id)->latest('id')->first()?->result['handoff']['gestures'] ?? [];
            foreach (is_array($gestures) ? $gestures : [] as $gesture) {
                $key = $gesture['who'].'|'.$gesture['gesture'];
                $merged[$key] ??= ['who' => $gesture['who'], 'gesture' => $gesture['gesture'], 'chapters' => []];
                $merged[$key]['chapters'][] = (int) $chapter->number;
            }
        }

        // 只列最常重复的若干条：先按出现章数多少，再按最近出现；列表太长会冲淡提醒。
        $rows = array_values($merged);
        usort($rows, fn (array $a, array $b): int => [count($b['chapters']), max($b['chapters'])] <=> [count($a['chapters']), max($a['chapters'])]);

        return array_slice($rows, 0, self::GESTURE_LIMIT);
    }

    /** 细纲与首稿：近几章用过的小动作和口头禅，本章换别的。
     * @param  list<array{who: string, gesture: string, chapters: list<int>}>  $gestures
     */
    public static function gestureInstructions(array $gestures): string
    {
        if ($gestures === []) {
            return '';
        }

        return '
近几章已经写过的人物小动作和口头禅：'.implode('；', array_map(fn (array $item): string => $item['who'].'·'.preg_replace('/。+$/u', '', $item['gesture']).'（第'.implode('、', $item['chapters']).'章）', $gestures))
            .'。本章不要再写这些动作，换成这一场景里独有的反应（手里正拿着的东西、眼前的人和事引起的动作）；口头禅本章最多出现一次。人物卡里的小习惯同样不要每章都用。';
    }

    /** 上一章正式版本检查时记下的交接；第1章、上一章未正式提交或检查没有交接时为 null。
     * @return array{chapter_number: int, story_time: string, location: string, open_promises: list<array<string, mixed>>}|null
     */
    public static function previous(Novel $novel, int $chapterNumber): ?array
    {
        if ($chapterNumber < 2) {
            return null;
        }
        $chapter = Chapter::where('novel_id', $novel->id)->where('number', $chapterNumber - 1)->first();
        if ($chapter?->formal_version_id === null) {
            return null;
        }
        $handoff = ChapterProgressionCheck::where('chapter_id', $chapter->id)->where('version_id', $chapter->formal_version_id)->latest('id')->first()?->result['handoff'] ?? null;

        return is_array($handoff) && isset($handoff['story_time']) ? ['chapter_number' => $chapterNumber - 1, ...$handoff] : null;
    }

    /** 细纲与首稿：先接住上一章的约定，章末只按章纲钩子收束。
     * @param  array<string, mixed>|null  $previous
     */
    public static function planInstructions(?array $previous, string $step, bool $whereabouts = false): string
    {
        $text = "\n章间衔接：本章结尾只按章纲hook收束，不要在章末另外安排新的会面、传话或“明天去做某事”这类章纲里没有的约定；已经在前文发生过的约定不要再约一次。故事时间只能向前，不能倒回已经写过的时段。";
        if ($previous !== null) {
            $promises = array_map(fn (array $promise): string => $promise['who'].'：'.$promise['when'].'，'.$promise['what'], $previous['open_promises']);
            $text .= '上一章（第'.$previous['chapter_number'].'章）结束时：故事时间'.$previous['story_time'].'，人物在'.$previous['location'].'。'
                .($promises === [] ? '上一章没有留下待办的约定。' : '上一章留下的约定：'.implode('；', $promises).'。时间已经到了的约定，本章开头先交代结果（去了、推迟了或没去及原因），不能当作没发生；本章章纲没有安排的，用一个短场景或几句话交代，不必重排全章。');
        }

        // 第三版交接带人物住处与所在：谁住哪、上一章结束时在哪；"今天""明天"以本章当天为准。
        if (($previous['whereabouts'] ?? []) !== []) {
            $text .= '上一章结束时主要人物的住处与所在：'.implode('；', array_map(fn (array $item): string => $item['who'].'住'.$item['lives_at'].'，当时在'.$item['now_at'], $previous['whereabouts']))
                .'。本章人物出现在不是自己住处的地方，要写出他为什么在那儿、怎么来的；住处变了（搬家、分家）要先写清。';
        }
        if ($whereabouts) {
            $text .= '"今天""明天""昨晚"这类说法以本章正在写的这一天为准：过了一夜，前一天说的"明天"就成了"今天"。';
        }

        return $text.($step === 'fine' ? '细纲第一个场景的time写清与上一章结尾的时间关系。' : '');
    }

    /** 检查附加：记下章末交接，只记录。 */
    public static function reviewInstructions(bool $gestures = false, bool $whereabouts = false): string
    {
        return ($whereabouts ? "\n人物住处与所在（只记录）：handoff.whereabouts列出本章出场的主要人物（主角、家人、核心配角、反派，最多".self::MAX_WHEREABOUTS.'人）：who谁，lives_at此时住在哪里（搬家、分家后写新住处），now_at本章结束时人在哪里。' : '')
            .($gestures ? "\n人物小动作（只记录）：handoff.gestures列出本章人物反复出现或有标志性的小动作、口头禅（who谁，gesture用几个字概括，例如“捻茶盖刮浮沫”“说按理说”），最多".self::MAX_GESTURES.'条，没有就给空列表。' : '')
            ."\n章末交接（只记录，不影响检查结论）：handoff.story_time写本章结束时的故事时间（第几天、什么时段，能推断就写具体，例如“重生后第三天傍晚”）；location写主角此时所在；open_promises列出本章新留下、还没兑现的约定或约见（谁、什么时候、去做什么），planned表示它是不是章纲hook本身要求的悬念。没有就给空列表。";
    }

    /** 非空白文本。 */
    private static function filled(mixed $value): bool
    {
        return is_string($value) && preg_match('/(*UCP)\S/u', $value) === 1;
    }
}
