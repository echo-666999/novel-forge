<?php

namespace App\Services\Pipeline;

use App\Models\Chapter;
use App\Models\ChapterGenerationRun;
use App\Models\ChapterProgressionCheck;
use App\Models\ChapterVersion;
use App\Models\Novel;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use InvalidArgumentException;

/**
 * 章末交接与故事时钟：独立检查顺带记下本章结束时的故事时间、人物所在和新留下的约定（只记录）；
 * 下一章细纲与首稿先接住上一章到期的约定，章末只按章纲钩子收束、不另起新约定。
 * 上一章停在半截场面时，下一章第一场必须在原地把上一问演完，不能用时间说明跳过。
 * 新运行冻结 config.chapter_handoff；上一章的交接在新运行和整章重写时从其正式版本的检查结果冻结进快照。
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

    /** 细纲第一场没有在上一章结束地点演完上一问。补发时按此前缀识别。 */
    public const BRIDGE_ERROR = '细纲第一场没有接上一章未完场面';

    /** 第一场 action 至少要写出当场结果，短于这个长度只算时间说明。 */
    public const OPENING_ACTION_MIN = 20;

    /** 结尾原文最多带回的字数；只取末尾，保证停笔那几句还在。 */
    public const ENDING_LIMIT = 800;

    /** 开头接住上一问时，证据必须落在前这么多段里。 */
    public const OPENING_PARAGRAPHS = 8;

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
            $gestures = self::recordedHandoff($chapter)['gestures'] ?? [];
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
     * 正式稿修订换了正式版本、新版本没有推进检查时，仍取该章最近一次记下的交接。
     *
     * @return array{chapter_number: int, story_time: string, location: string, open_promises: list<array<string, mixed>>}|null
     */
    public static function previous(Novel $novel, int $chapterNumber): ?array
    {
        if ($chapterNumber < 2) {
            return null;
        }
        $chapter = Chapter::where('novel_id', $novel->id)->where('number', $chapterNumber - 1)->first();
        $handoff = $chapter === null ? null : self::recordedHandoff($chapter);

        return $handoff !== null ? ['chapter_number' => $chapterNumber - 1, ...$handoff] : null;
    }

    /** 正式版本上的交接；正式稿修订换了版本却没有新检查时，退回该章最近一次记下且带故事时间的交接。
     * @return array<string, mixed>|null
     */
    public static function recordedHandoff(Chapter $chapter): ?array
    {
        if ($chapter->formal_version_id === null) {
            return null;
        }
        $formal = ChapterProgressionCheck::where('chapter_id', $chapter->id)->where('version_id', $chapter->formal_version_id)->latest('id')->first()?->result['handoff'] ?? null;
        if (is_array($formal) && isset($formal['story_time'])) {
            return $formal;
        }
        foreach (ChapterProgressionCheck::where('chapter_id', $chapter->id)->latest('id')->cursor() as $check) {
            $handoff = $check->result['handoff'] ?? null;
            if (is_array($handoff) && isset($handoff['story_time'])) {
                return $handoff;
            }
        }

        return null;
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

    /** 上一章正式版本停在半截场面时，下一章必须先在原地演完。没有正式版本、没有地点或没有上一问时为 null。
     * @return array{chapter_number: int, location: string, story_time: string, question: string, ending: string}|null
     */
    public static function unfinishedOpening(Novel $novel, int $chapterNumber): ?array
    {
        if ($chapterNumber < 2) {
            return null;
        }
        $previous = Chapter::where('novel_id', $novel->id)->where('number', $chapterNumber - 1)->first();
        if ($previous?->formal_version_id === null) {
            return null;
        }
        $version = ChapterVersion::find($previous->formal_version_id);
        if ($version === null) {
            return null;
        }
        $handoff = self::recordedHandoff($previous);
        $location = is_array($handoff) ? trim((string) ($handoff['location'] ?? '')) : '';
        $time = is_array($handoff) ? trim((string) ($handoff['story_time'] ?? '')) : '';
        $run = ChapterGenerationRun::find($version->run_id);
        $question = trim((string) data_get($run?->plan_data, 'hook_transition.next_question', ''));
        if (! self::filled($question)) {
            $question = trim((string) data_get($run?->snapshot, 'source_chapter.hook', ''));
        }
        if (! self::filled($location) || ! self::filled($question)) {
            return null;
        }
        $ending = implode("\n", array_slice(explode("\n", $version->body), -8));
        if (mb_strlen($ending) > self::ENDING_LIMIT) {
            $ending = mb_substr($ending, -self::ENDING_LIMIT);
        }

        return ['chapter_number' => $chapterNumber - 1, 'location' => $location, 'story_time' => $time, 'question' => $question, 'ending' => $ending];
    }

    /** 细纲第一场的地点必须与上一章结束地点逐字相同，action 写出上一问的当场结果。
     * @param  array<string, mixed>  $scene
     * @param  array<string, mixed>  $opening
     */
    public static function assertOpeningScene(array $scene, array $opening): void
    {
        $place = trim((string) ($scene['place'] ?? ''));
        $location = trim((string) ($opening['location'] ?? ''));
        if ($place === '' || $place !== $location) {
            throw new InvalidArgumentException(self::BRIDGE_ERROR.'：地点须写「'.$location.'」，实际「'.$place.'」');
        }
        if (mb_strlen(trim((string) ($scene['action'] ?? ''))) < self::OPENING_ACTION_MIN) {
            throw new InvalidArgumentException(self::BRIDGE_ERROR.'：第一场action必须写出上一问的当场结果，不能只在time里交代');
        }
    }

    /** 已保存细纲第一场是否仍在上一章结束地点，且 action 写出了当场结果。
     * @param  array<string, mixed>|null  $plan
     * @param  array<string, mixed>  $opening
     */
    public static function openingSceneAligned(?array $plan, array $opening): bool
    {
        $scene = is_array($plan['scenes'][0] ?? null) ? $plan['scenes'][0] : [];
        try {
            self::assertOpeningScene($scene, $opening);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /** 细纲、首稿、检查：上一章没演完的场面要在本章开头当场演完。
     * @param  array{chapter_number: int, location: string, story_time: string, question: string, ending: string}  $opening
     */
    public static function bridgeInstructions(array $opening, string $step): string
    {
        $ending = trim($opening['ending']);
        $text = "\n上一章未完场面（第".$opening['chapter_number'].'章）：故事时间'.$opening['story_time'].'，地点「'.$opening['location'].'」。上一问：'.$opening['question']
            .($ending === '' ? '。' : '。上一章结尾原文：'.$ending);
        if ($step === 'fine') {
            return $text.'本章细纲第一场的place必须原样写成「'.$opening['location'].'」，action写出这一问在这个地点的当场结果（谁拿走了什么、谁让步、场面如何结束），不能只写在time里用一句话带过。从第二场起才可以换到本章章纲的地点。场景总数仍须落在scene_range里，第一场计入场景数，不要因此多排一场超出上限。';
        }
        if ($step === 'draft') {
            return $text.'正文必须从上一章最后一句接着写：第一场就在「'.$opening['location'].'」把上一问演完，写出当场结果，再进入本章地点。禁止用“她没再问”“已经回屋”“第二天”这类时间交代跳过这场戏。';
        }

        return $text.'opening_bridge判断正文开头是否在「'.$opening['location'].'」把上一问演完：met为true时，evidence_ids必须引用前'.self::OPENING_PARAGRAPHS.'段里写出当场结果的段落。只在时间说明或一句话回顾里交代、或者开头已经换了地方，met必须为false。';
    }

    /** 检查结构中的开头衔接。证据只能引用当前正文段落。
     * @param  list<string>  $anchorIds
     */
    public static function bridgeSchema(JsonSchema $schema, array $anchorIds): Type
    {
        return $schema->object([
            'met' => $schema->boolean()->required(),
            'reason' => $schema->string()->required(),
            'evidence_ids' => $schema->array()->min(1)->items($schema->string()->enum($anchorIds))->required(),
        ])->withoutAdditionalProperties()->required();
    }

    /** 开头没有当场接住上一问时返回一条连贯性问题；接住了（met 且证据在前八段）返回 null。字段缺失或格式不对也视为没接住，不抛异常。
     * @param  array<string, array{paragraph: int, text: string}>  $anchors
     * @param  array{chapter_number: int, location: string, story_time: string, question: string, ending: string}  $opening
     * @return array{type: string, reason: string, evidence_ids: list<string>, evidence: list<array{paragraph: int, quote: string, start: int, end: int}>}|null
     */
    public static function bridgeIssue(mixed $bridge, array $anchors, string $body, array $opening): ?array
    {
        $met = is_array($bridge) && ($bridge['met'] ?? null) === true;
        $early = [];
        foreach (is_array($bridge) ? (array) ($bridge['evidence_ids'] ?? []) : [] as $id) {
            if (is_string($id) && isset($anchors[$id]['paragraph']) && (int) $anchors[$id]['paragraph'] >= 1 && (int) $anchors[$id]['paragraph'] <= self::OPENING_PARAGRAPHS) {
                $early[] = $id;
            }
        }
        if ($met && array_values(array_unique($early)) !== []) {
            return null;
        }
        $given = is_array($bridge) && is_string($bridge['reason'] ?? null) ? trim($bridge['reason']) : '';
        $reason = $met ? '自称接住了上一问，但证据不在正文前'.self::OPENING_PARAGRAPHS.'段' : ($given !== '' ? $given : '开头换了地方，上一章未完场面的结果没有写在页上');
        $ids = [];
        foreach ($anchors as $id => $anchor) {
            if (is_string($id) && is_array($anchor) && (int) ($anchor['paragraph'] ?? 0) >= 1 && (int) $anchor['paragraph'] <= self::OPENING_PARAGRAPHS) {
                $ids[] = $id;
            }
        }
        $ids = array_slice($ids, 0, 3);
        if ($ids === []) {
            $ids = array_slice(array_values(array_filter(array_keys($anchors), fn (mixed $id): bool => is_string($id))), 0, 1);
        }

        return ['type' => 'dropped_opening', 'reason' => '上一章未完场面没有在本章开头演完：'.$reason.'。上一问：'.$opening['question'], 'evidence_ids' => $ids, 'evidence' => self::quotes($ids, $anchors, $body)];
    }

    /** 引用段落的原文与字符区间。
     * @param  list<string>  $ids
     * @param  array<string, array{paragraph: int, text: string}>  $anchors
     * @return list<array{paragraph: int, quote: string, start: int, end: int}>
     */
    private static function quotes(array $ids, array $anchors, string $body): array
    {
        $paragraphs = explode("\n", $body);
        $quotes = [];
        foreach ($ids as $id) {
            if (! isset($anchors[$id]['text'], $anchors[$id]['paragraph'])) {
                continue;
            }
            $number = (int) $anchors[$id]['paragraph'];
            $start = $number <= 1 ? 0 : mb_strlen(implode("\n", array_slice($paragraphs, 0, $number - 1))) + 1;
            $quotes[] = ['paragraph' => $number, 'quote' => $anchors[$id]['text'], 'start' => $start, 'end' => $start + mb_strlen($anchors[$id]['text'])];
        }

        return $quotes;
    }

    /** 检查附加：记下章末交接；上一章若约定了明早，本章天亮后仍说明早要判时序倒退。
     * @param  array<string, mixed>|null  $previous
     */
    public static function reviewInstructions(bool $gestures = false, bool $whereabouts = false, ?array $previous = null): string
    {
        $text = ($whereabouts ? "\n人物住处与所在（只记录）：handoff.whereabouts列出本章出场的主要人物（主角、家人、核心配角、反派，最多".self::MAX_WHEREABOUTS.'人）：who谁，lives_at此时住在哪里（搬家、分家后写新住处），now_at本章结束时人在哪里。' : '')
            .($gestures ? "\n人物小动作（只记录）：handoff.gestures列出本章人物反复出现或有标志性的小动作、口头禅（who谁，gesture用几个字概括，例如“捻茶盖刮浮沫”“说按理说”），最多".self::MAX_GESTURES.'条，没有就给空列表。' : '')
            ."\n章末交接（只记录，不影响检查结论）：handoff.story_time写本章结束时的故事时间（第几天、什么时段，能推断就写具体，例如“重生后第三天傍晚”）；location写主角此时所在；open_promises列出本章新留下、还没兑现的约定或约见（谁、什么时候、去做什么），planned表示它是不是章纲hook本身要求的悬念。没有就给空列表。";
        if ($previous !== null) {
            $promises = array_map(fn (array $promise): string => $promise['who'].'：'.$promise['when'].'，'.$promise['what'], $previous['open_promises'] ?? []);
            $text .= '上一章（第'.$previous['chapter_number'].'章）结束时：故事时间'.$previous['story_time'].'，人物在'.$previous['location'].'。'
                .($promises === [] ? '上一章没有留下待办的约定。' : '上一章留下的约定：'.implode('；', $promises).'。');
        }
        if ($whereabouts || $previous !== null) {
            $text .= '"今天""明天""昨晚"这类说法以本章正在写的这一天为准：过了一夜，前一天说的"明天"就成了"今天"。本章已经写到天亮、清晨或第二天时，不得再把上一章约定的那件明早或明天的事说成"明早""明天"；应写成今天或此刻。这类过期说法写入continuity_issues，type为time_order。handoff.open_promises的when也按本章当天来写，天亮后不要再写明早。';
        }

        return $text;
    }

    /** 上一章约定了明早或明天，本章已经写到天亮后仍把同一时段说成明早；或章末交接自己记下天亮却仍写明早。没有则返回 null。
     * @param  array<string, array{paragraph: int, text: string}>  $anchors
     * @param  array<string, mixed>|null  $previous
     * @param  array<string, mixed>|null  $handoff
     * @return array{type: string, reason: string, evidence_ids: list<string>, evidence: list<array{paragraph: int, quote: string, start: int, end: int}>}|null
     */
    public static function staleMorningIssue(string $body, array $anchors, ?array $previous, ?string $previousEnding, ?array $handoff): ?array
    {
        if (! self::leftMorningPromise($previous, $previousEnding)) {
            return null;
        }
        $paragraphs = [];
        foreach ($anchors as $id => $anchor) {
            if (is_string($id) && is_array($anchor) && isset($anchor['paragraph'], $anchor['text'])) {
                $paragraphs[] = ['id' => $id, 'paragraph' => (int) $anchor['paragraph'], 'text' => (string) $anchor['text']];
            }
        }
        usort($paragraphs, fn (array $a, array $b): int => $a['paragraph'] <=> $b['paragraph']);
        $dawnId = null;
        $staleIds = [];
        foreach ($paragraphs as $paragraph) {
            if ($dawnId === null && self::reachedDawn($paragraph['text'])) {
                $dawnId = $paragraph['id'];
            }
            if ($dawnId !== null && self::saysStaleMorning($paragraph['text'])) {
                $staleIds[] = $paragraph['id'];
            }
        }
        $recordedStale = false;
        if (is_array($handoff) && self::reachedDawn((string) ($handoff['story_time'] ?? ''))) {
            foreach (is_array($handoff['open_promises'] ?? null) ? $handoff['open_promises'] : [] as $promise) {
                if (is_array($promise) && preg_match('/明早|明天一早|明天早上|明日一早/u', (string) ($promise['when'] ?? '')) === 1) {
                    $recordedStale = true;
                    break;
                }
            }
        }
        if ($staleIds === [] && ! $recordedStale) {
            return null;
        }
        $ids = array_values(array_unique([
            ...($dawnId === null ? [] : [$dawnId]),
            ...array_slice($staleIds, 0, 2),
        ]));
        if ($ids === []) {
            $ids = array_slice(array_column($paragraphs, 'id'), -1);
        }
        if ($ids === []) {
            return null;
        }

        return ['type' => 'time_order', 'reason' => '上一章约定的明早或明天，本章已经写到天亮后仍说成明早或明天。过了一夜，前一天的明天应改成今天。', 'evidence_ids' => $ids, 'evidence' => self::quotes($ids, $anchors, $body)];
    }

    /** 上一章留下了明早、明天一类尚未到来的约定，或结尾原文仍在说明早。
     * @param  array<string, mixed>|null  $previous
     */
    private static function leftMorningPromise(?array $previous, ?string $previousEnding): bool
    {
        foreach (is_array($previous['open_promises'] ?? null) ? $previous['open_promises'] : [] as $promise) {
            if (is_array($promise) && self::morningWhen((string) ($promise['when'] ?? ''))) {
                return true;
            }
        }

        return is_string($previousEnding) && preg_match('/明早|明天一早|明天早上|明日一早/u', $previousEnding) === 1;
    }

    /** 约定时间仍指向尚未到来的早晨或明天。 */
    private static function morningWhen(string $when): bool
    {
        return preg_match('/明早|明天|明日|次日/u', $when) === 1;
    }

    /** 正文或故事时间已经写到天亮、清晨或第二天早晨。天还没亮不算。 */
    private static function reachedDawn(string $text): bool
    {
        return preg_match('/天边刚泛青灰|天已经亮透|天已亮|天刚亮|(?<![没未])天亮|东方发白|拂晓|黎明|第二天(?:清晨|早上|一早)|清晨/u', $text) === 1
            && preg_match('/天还没亮|天没亮|尚未天亮|还没天亮/u', $text) !== 1;
    }

    /** 对白或叙述把尚未到来的早晨说成明早；回忆昨夜的话不算。 */
    private static function saysStaleMorning(string $text): bool
    {
        return preg_match('/明早|明天一早|明天早上|明日一早/u', $text) === 1
            && preg_match('/回想|回忆|昨夜|昨晚|此前|当时/u', $text) !== 1;
    }

    /** 非空白文本。 */
    private static function filled(mixed $value): bool
    {
        return is_string($value) && preg_match('/(*UCP)\S/u', $value) === 1;
    }
}
