<?php

namespace App\Services\Pipeline;

use App\Models\Chapter;
use App\Models\ChapterProgressionCheck;
use App\Models\Novel;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use InvalidArgumentException;

/**
 * 主角优势：新书冻结 generation_config.protagonist_advantage 后，重生或穿越的设定另列三至七张具体优势卡。
 * 手艺和对人、事的了解一直带着，相关场面再出现就要再用，不是全书只用一次。
 * 开篇交代仍只负责把来历讲清楚。旧书的设定、大纲和章节运行没有这个标记，请求保持原样。
 */
final class ProtagonistAdvantage
{
    public const VERSION = 'c-protagonist-advantage-v1';

    public const MIN_CARDS = 3;

    public const MAX_CARDS = 7;

    /** 题材包或设定元素里这些键，或创意原文里出现对应说法，才要求列出优势卡。 */
    public const GENRE_KEYS = ['rebirth', 'transmigration', 'quick_transmigration'];

    /** 检查覆盖：本章用在了行动里、只提了来历、没写、这条消息失手了。spent 不表示以后不能再用。 */
    public const COVERAGE = ['spent', 'named_only', 'missing', 'broken'];

    public const COVERAGE_LABELS = ['spent' => '本章用上了', 'named_only' => '只提了来历', 'missing' => '没用上', 'broken' => '这条失手了', 'unchecked' => '未检查'];

    /** 整段只有这些字时拒绝：优势必须落到具体的人、事或手艺。 */
    private const VAGUE_EDGE = '/^(了解未来|知道未来|先知先觉|有金手指|现代知识|前世记忆|金手指)[。！]?$/u';

    /** 建书配置是否冻结了主角优势。旧书没有这个键。
     * @param  array<string, mixed>|null  $config
     */
    public static function frozen(?array $config): bool
    {
        return ($config['protagonist_advantage'] ?? null) === self::VERSION;
    }

    /** 这本书是不是重生或穿越：主题材、叠加元素，或创意原文里写明了。
     * @param  array<string, mixed>|null  $profile
     */
    public static function applies(?array $profile, ?string $premise): bool
    {
        $keys = [];
        if (is_array($profile['genre'] ?? null)) {
            $keys[] = $profile['genre']['key'] ?? null;
        }
        foreach ($profile['elements'] ?? [] as $element) {
            $keys[] = is_array($element) ? ($element['key'] ?? null) : null;
        }
        if (array_intersect(array_filter($keys, 'is_string'), self::GENRE_KEYS) !== []) {
            return true;
        }
        $names = (is_array($profile['genre'] ?? null) ? (string) ($profile['genre']['name'] ?? '') : '');
        foreach ($profile['elements'] ?? [] as $element) {
            $names .= is_array($element) ? (string) ($element['name'] ?? '') : '';
        }

        return preg_match('/重生|穿越|穿书|快穿|穿到/u', $names.($premise ?? '')) === 1;
    }

    /** 设定里已经确认的优势卡；没有或结构不对时为空，旧设定不受影响。
     * @param  array<string, mixed>  $setting
     * @return list<array{edge: string, enables: string, cost: string}>
     */
    public static function cards(array $setting): array
    {
        $cards = $setting['protagonist_advantages'] ?? null;
        if (! is_array($cards) || ! array_is_list($cards)) {
            return [];
        }
        $result = [];
        foreach ($cards as $card) {
            if (is_array($card) && is_string($card['edge'] ?? null) && $card['edge'] !== '' && is_string($card['enables'] ?? null) && is_string($card['cost'] ?? null)) {
                $result[] = ['edge' => $card['edge'], 'enables' => $card['enables'], 'cost' => $card['cost']];
            }
        }

        return $result;
    }

    /** 卡片上的优势原文，供大纲逐字填写。
     * @param  array<string, mixed>  $setting
     * @return list<string>
     */
    public static function edges(array $setting): array
    {
        return array_column(self::cards($setting), 'edge');
    }

    /** 按原文找一张卡；对不上设定时为空。
     * @param  array<string, mixed>  $setting
     * @return array{edge: string, enables: string, cost: string}|null
     */
    public static function chapterCard(array $setting, mixed $spend): ?array
    {
        if (! is_string($spend) || $spend === '') {
            return null;
        }
        foreach (self::cards($setting) as $card) {
            if ($card['edge'] === $spend) {
                return $card;
            }
        }

        return null;
    }

    /** 本章章纲点名的优势。同一章可以有多张，对不上设定的略过。
     * @param  array<string, mixed>  $setting
     * @return list<array{edge: string, enables: string, cost: string}>
     */
    public static function chapterCards(array $setting, mixed $uses): array
    {
        if (is_string($uses)) {
            $uses = $uses === '' ? [] : [$uses];
        }
        if (! is_array($uses) || ! array_is_list($uses)) {
            return [];
        }
        $cards = [];
        foreach ($uses as $edge) {
            $card = self::chapterCard($setting, $edge);
            if ($card !== null && ! in_array($card['edge'], array_column($cards, 'edge'), true)) {
                $cards[] = $card;
            }
        }

        return $cards;
    }

    /** 设定结构中的优势卡。 */
    public static function schema(JsonSchema $schema): Type
    {
        return $schema->array()->items($schema->object([
            'edge' => $schema->string()->required(),
            'enables' => $schema->string()->required(),
            'cost' => $schema->string()->required(),
        ])->withoutAdditionalProperties())->min(self::MIN_CARDS)->max(self::MAX_CARDS)->required();
    }

    /** 严格校验：三至七张，每张都落到具体的人和事，原文不重复。
     * @return list<array{edge: string, enables: string, cost: string}>
     */
    public static function parse(mixed $cards): array
    {
        if (! is_array($cards) || ! array_is_list($cards) || count($cards) < self::MIN_CARDS || count($cards) > self::MAX_CARDS) {
            throw new InvalidArgumentException('主角优势须有'.self::MIN_CARDS.'至'.self::MAX_CARDS.'张');
        }
        $result = [];
        $seen = [];
        foreach ($cards as $card) {
            if (! is_array($card) || array_is_list($card) || count($card) !== 3 || array_diff(['edge', 'enables', 'cost'], array_keys($card)) !== []) {
                throw new InvalidArgumentException('主角优势卡片结构不正确');
            }
            foreach (['edge', 'enables', 'cost'] as $field) {
                self::text($card[$field]);
            }
            if (mb_strlen($card['edge']) < 8 || preg_match(self::VAGUE_EDGE, trim($card['edge'])) === 1) {
                throw new InvalidArgumentException('主角优势要写成具体的人、事、价钱或手艺，不能只写「了解未来」');
            }
            if (isset($seen[$card['edge']])) {
                throw new InvalidArgumentException('主角优势「'.$card['edge'].'」重复了');
            }
            $seen[$card['edge']] = true;
            $result[] = ['edge' => $card['edge'], 'enables' => $card['enables'], 'cost' => $card['cost']];
        }

        return $result;
    }

    /** 设定与设定决策附加：重生或穿越列出一直带着的优势，开篇交代照旧。 */
    public static function settingInstructions(bool $decision = false): string
    {
        $shared = 'protagonist_advantages列'.self::MIN_CARDS.'至'.self::MAX_CARDS.'张卡。每张是主角一直带着的本事或前世了解，后文遇到相关的手艺、人或事就要再用，不是全书只用一次。edge写具体内容：一门在前世练了多年、回到年轻时仍在的手艺；某一年某件事的走向，例如厂子效益变差、要面临下岗；某个人的爱好、性格、前世结局和做过的事。不能只写「了解未来」「现代知识」或「前世记忆」。enables写主角碰到这件事或这个人时怎样趋吉避凶、做出对自己有利的选择，不是只做成一次就结束。cost写代价或会失手的地方，例如记忆会偏、材料这个年代没有、被人学去、消息已经变了；手艺不会因为用过一次就消失。只说「我重生了」或「我是穿越的」不算优势。开篇交代清单照旧写来历；这里不代替开篇交代，也不另起一套爽点。';
        if ($decision) {
            return "\n主角优势：修订后的设定保留这些卡。".$shared.'笼统的edge改成具体的人和事，不要删空，不要新增待答问题。';
        }

        return "\n主角优势：本书有重生或穿越。".$shared;
    }

    /** 大纲每批附加：本章碰到的手艺、人和事都标上，同一项后面的章还要再标。 */
    public static function outlineInstructions(): string
    {
        return "\n主角优势：confirmed_setting.protagonist_advantages是主角一直带着的本事和前世了解，不是用一次就没了。每章advantage_uses填写本章会用到的edge原文数组，本章用不到就填空数组。同一张后面的章节还要再填：手艺只要本章在做这门手艺就标上，summary和推进点按前世已经练到的水平来写；人和事只要这些人出场或这件事正在逼近就标上，让主角按他们的爱好、性格、前世结局和做过的事趋吉避凶，做出对自己有利的选择。同一章可以标多张。第1章如果已经在做这门手艺或面对这些人，同样要标，交代来历仍由开篇交代负责。advantage_history里出现过的项没有用完，后面碰到还要再标。只把重生或穿越的来历再讲一遍不算使用。代价或失手写在用到的这一章；消息失手过的那一条后面不要再当成可靠消息。优势不是另一套爽点，爽点仍按题材包。本章没写到的人和事不要在summary里展开，也不要重讲重生或穿越的来历。";
    }

    /** 本章章纲点名的优势；细纲排进节拍，正文写在结果之前。这些优势后面的章还在。
     * @param  array<string, mixed>|list<array<string, mixed>>  $cards
     */
    public static function chapterInstructions(array $cards, string $step): string
    {
        $cards = self::asCards($cards);
        if ($cards === []) {
            return '';
        }
        $lines = array_map(fn (array $card): string => '「'.$card['edge'].'」。它让主角能够：'.self::trimPeriod($card['enables']).'。代价或失手：'.self::trimPeriod($card['cost']), $cards);
        $text = "\n本章会用到的主角优势：".implode('；', $lines).'。这些本事和前世了解一直都在，后面的章节碰到还要再用，不是用过一次就没了。';

        return $text.($step === 'fine'
            ? '细纲要在结果出现之前安排主角按这些具体知识做对自己有利的选择：做这门手艺就按前世已经练到的水平写，人和事就按爱好、性格、前世结局和做过的事趋吉避凶。代价或失手排进同一场戏的action。只写想起重生或穿越不算用上。本章没碰到的优势不要展开。这不是另一套爽点。'
            : '正文要在结果出现之前写出这些具体知识，主角据此做出对自己有利的选择，然后才看到结果，并写出代价或一次失手。手艺按前世已经练到的水平写，后文每次做还在。只写「我重生了」「我穿越了」或把来历再讲一遍，都不算用上。本章没碰到的优势不要展开。');
    }

    /** 章纲没点名、或还有别的卡时：碰到相关场面仍要使用，没碰到的不要展开。开篇那几章仍按交代清单写来历。
     * @param  array{remaining: list<string>, broken: list<string>}  $state
     */
    public static function holdInstructions(array $state, bool $opening): string
    {
        if (($state['remaining'] ?? []) === [] && ($state['broken'] ?? []) === []) {
            return '';
        }
        $text = "\n主角优势：";
        if (($state['remaining'] ?? []) !== []) {
            $text .= '这些本事和了解一直都在：'.implode('、', array_map(fn (string $edge): string => '「'.$edge.'」', $state['remaining'])).'。本章如果在做这门手艺、这些人出场或这件事逼近，仍要据此趋吉避凶，做出对自己有利的选择；本章没碰到的不要展开。';
            $text .= $opening ? '开篇交代照旧写来历，交代来历不算把优势用掉。' : '不要重新解释主角是怎么重生或穿越的。';
        }
        if (($state['broken'] ?? []) !== []) {
            $text .= '已经失手、不能再当真的有'.implode('、', array_map(fn (string $edge): string => '「'.$edge.'」', $state['broken'])).'。后文不要把这些消息写成仍然可靠。手艺不会因为用过一次就消失。';
        }

        return $text;
    }

    /** 检查附加：对照本章安排的每一张，只记录有没有用在行动上。用上了也不收回。
     * @param  array<string, mixed>|list<array<string, mixed>>  $cards
     */
    public static function reviewInstructions(array $cards): string
    {
        $names = implode('、', array_map(fn (array $card): string => '「'.$card['edge'].'」', self::asCards($cards)));

        return "\n主角优势检查：本章要使用".$names.'。advantage_review是数组，每张卡一项，edge填该卡原文。coverage为spent（这项具体知识出现在结果之前，主角据此做了对自己有利的选择，并写出代价或失手）、named_only（只说重生、穿越或把来历再讲一遍）、missing（本章碰到了相关的手艺、人或事却没写）、broken（写了，但这条消息在本章被证明是错的）。spent只表示本章用上了，手艺和对人的了解后面碰到还要再用。reason一句话说明，evidence_ids引用对应段落，missing可为空。只说「我重生了」不算spent。只记录，不因此改变检查结论。';
    }

    /** 检查结构中的 advantage_review：本章每张卡一项。
     * @param  list<string>  $anchors
     * @param  array<string, mixed>|list<array<string, mixed>>  $cards
     */
    public static function reviewSchema(JsonSchema $schema, array $anchors, array $cards = []): Type
    {
        $cards = self::asCards($cards);
        $evidence = $schema->array()->items($anchors === [] ? $schema->string() : $schema->string()->enum($anchors));
        $edges = array_column($cards, 'edge');
        $item = $schema->object([
            'edge' => $edges === [] ? $schema->string()->required() : $schema->string()->enum($edges)->required(),
            'coverage' => $schema->string()->enum(self::COVERAGE)->required(),
            'reason' => $schema->string()->required(),
            'evidence_ids' => $evidence->required(),
        ])->withoutAdditionalProperties();
        $count = max(1, count($cards));

        return $schema->array()->items($item)->min($count)->max($count)->required();
    }

    /** 校验检查返回；主题以本章卡片为准，证据只留当前正文里的段落。
     * @param  array{edge: string, enables: string, cost: string}  $card
     * @param  array<string, mixed>  $anchors
     * @return array{edge: string, coverage: string, reason: string, evidence: list<string>}
     */
    public static function parseReview(mixed $review, array $card, array $anchors): array
    {
        if (! is_array($review) || array_is_list($review) || ! in_array($review['coverage'] ?? null, self::COVERAGE, true) || ! is_string($review['reason'] ?? null) || ! is_array($review['evidence_ids'] ?? null)) {
            throw new InvalidArgumentException('主角优势检查结构不正确');
        }
        $evidence = array_values(array_filter($review['evidence_ids'], fn (mixed $id): bool => is_string($id) && array_key_exists($id, $anchors)));

        return ['edge' => $card['edge'], 'coverage' => $review['coverage'], 'reason' => trim($review['reason']), 'evidence' => $evidence];
    }

    /** 按本章卡片收回检查数组；缺一张、多一张或 edge 对不上都拒绝。
     * @param  array<string, mixed>|list<array<string, mixed>>  $cards
     * @param  array<string, mixed>  $anchors
     * @return list<array{edge: string, coverage: string, reason: string, evidence: list<string>}>
     */
    public static function parseReviews(mixed $reviews, array $cards, array $anchors): array
    {
        $cards = self::asCards($cards);
        if (! is_array($reviews) || ! array_is_list($reviews)) {
            throw new InvalidArgumentException('主角优势检查结构不正确');
        }
        $byEdge = [];
        foreach ($reviews as $review) {
            if (! is_array($review) || ! is_string($review['edge'] ?? null) || isset($byEdge[$review['edge']])) {
                throw new InvalidArgumentException('主角优势检查结构不正确');
            }
            $card = null;
            foreach ($cards as $candidate) {
                if ($candidate['edge'] === $review['edge']) {
                    $card = $candidate;
                    break;
                }
            }
            if ($card === null) {
                throw new InvalidArgumentException('主角优势检查结构不正确');
            }
            $byEdge[$card['edge']] = self::parseReview($review, $card, $anchors);
        }
        if (count($byEdge) !== count($cards)) {
            throw new InvalidArgumentException('主角优势检查结构不正确');
        }
        $result = [];
        foreach ($cards as $card) {
            $result[] = $byEdge[$card['edge']];
        }

        return $result;
    }

    /** 不合格或缺失时记为未检查，不让检查因这个字段失败。
     * @param  array{edge: string, enables: string, cost: string}  $card
     * @return array{edge: string, coverage: string, reason: string, evidence: list<string>}
     */
    public static function unchecked(array $card, string $reason): array
    {
        return ['edge' => $card['edge'], 'coverage' => 'unchecked', 'reason' => $reason, 'evidence' => []];
    }

    /** 本章每张卡都记为未检查。
     * @param  array<string, mixed>|list<array<string, mixed>>  $cards
     * @return list<array{edge: string, coverage: string, reason: string, evidence: list<string>}>
     */
    public static function uncheckedAll(array $cards, string $reason): array
    {
        return array_map(fn (array $card): array => self::unchecked($card, $reason), self::asCards($cards));
    }

    /** 安排了却没用上时，送一次修订的问题。失手的不改回去，用上过的也不收回。
     * @param  array<string, mixed>|list<array<string, mixed>>  $review
     * @return list<array{type: string, reason: string}>
     */
    public static function revisionFindings(array $review): array
    {
        if (array_is_list($review)) {
            $findings = [];
            foreach ($review as $item) {
                if (is_array($item)) {
                    $findings = [...$findings, ...self::revisionFindings($item)];
                }
            }

            return $findings;
        }
        if (! in_array($review['coverage'] ?? null, ['named_only', 'missing'], true)) {
            return [];
        }
        $edge = is_string($review['edge'] ?? null) && $review['edge'] !== '' ? $review['edge'] : '这项优势';

        return [['type' => 'protagonist_advantage', 'reason' => '本章碰到「'.$edge.'」时，要先按它做对自己有利的选择，再看到结果。只说重生或穿越不算用掉。手艺按前世已经练到的水平写，人和事按爱好、性格、前世结局和做过的事趋吉避凶。写出代价或一次失手，不改其他情节。']];
    }

    /** 写到最后仍有卡一次都没安排过时，本批不通过。同一张可以反复安排，第1章也可以用。
     * @param  list<string>  $edges
     * @param  array<int|string, list<string>|string>  $already  已接纳章节的章号到本章用过的优势原文
     * @param  list<array<string, mixed>>  $chapters
     * @return list<string>
     */
    public static function assignmentProblems(array $edges, array $already, array $chapters, int $chaptersLeftAfter): array
    {
        $problems = [];
        $seen = [];
        foreach ($already as $uses) {
            self::absorbUses($seen, $problems, $uses, false);
        }
        foreach ($chapters as $chapter) {
            if (is_array($chapter)) {
                self::absorbUses($seen, $problems, $chapter['advantage_uses'] ?? [], true);
            }
        }
        if ($chaptersLeftAfter > 0) {
            return $problems;
        }
        $unassigned = array_values(array_filter($edges, fn (string $edge): bool => ! isset($seen[$edge])));
        if ($unassigned !== []) {
            $problems[] = '还有没安排过的优势：'.implode('、', $unassigned);
        }

        return $problems;
    }

    /** 已提交章节里，哪些消息已经失手。用上过的手艺和了解仍留在后面。没有卡片时不冻结。
     * @param  array<string, mixed>  $setting
     * @return array{remaining: list<string>, broken: list<string>}|null
     */
    public static function carry(Novel $novel, int $chapterNumber, array $setting): ?array
    {
        $cards = self::cards($setting);
        if ($cards === []) {
            return null;
        }
        $reviews = [];
        foreach (Chapter::where('novel_id', $novel->id)->where('number', '<', $chapterNumber)->whereNotNull('formal_version_id')->orderBy('number')->get() as $chapter) {
            $stored = ChapterProgressionCheck::where('chapter_id', $chapter->id)->where('version_id', $chapter->formal_version_id)->latest('id')->first()?->result['advantage_review'] ?? null;
            foreach (self::reviewRows($stored) as $row) {
                $reviews[] = $row;
            }
        }

        return self::assess($cards, $reviews);
    }

    /** 失手的消息分出去，其余仍带着。同一条后来又被写成可靠，也不能把失手改回去。
     * @param  list<array{edge: string, enables: string, cost: string}>  $cards
     * @param  list<array<string, mixed>>  $reviews
     * @return array{remaining: list<string>, broken: list<string>}
     */
    public static function assess(array $cards, array $reviews): array
    {
        $coverage = [];
        foreach ($reviews as $review) {
            if (! is_array($review) || ! is_string($review['edge'] ?? null)) {
                continue;
            }
            if (($review['coverage'] ?? '') === 'broken') {
                $coverage[$review['edge']] = 'broken';
            } elseif (($coverage[$review['edge']] ?? '') !== 'broken') {
                $coverage[$review['edge']] = is_string($review['coverage'] ?? null) ? $review['coverage'] : '';
            }
        }
        $remaining = [];
        $broken = [];
        foreach ($cards as $card) {
            if (($coverage[$card['edge']] ?? '') === 'broken') {
                $broken[] = $card['edge'];
            } else {
                $remaining[] = $card['edge'];
            }
        }

        return ['remaining' => $remaining, 'broken' => $broken];
    }

    /** 一张卡或一列卡都收成列表。
     * @param  array<string, mixed>|list<array<string, mixed>>  $cards
     * @return list<array{edge: string, enables: string, cost: string}>
     */
    private static function asCards(array $cards): array
    {
        if ($cards === []) {
            return [];
        }
        $list = array_is_list($cards) ? $cards : [$cards];
        $result = [];
        foreach ($list as $card) {
            if (is_array($card) && is_string($card['edge'] ?? null) && is_string($card['enables'] ?? null) && is_string($card['cost'] ?? null)) {
                $result[] = ['edge' => $card['edge'], 'enables' => $card['enables'], 'cost' => $card['cost']];
            }
        }

        return $result;
    }

    /** 检查结果可能是一张，也可能是本章的一列。
     * @return list<array<string, mixed>>
     */
    private static function reviewRows(mixed $review): array
    {
        if (! is_array($review)) {
            return [];
        }
        if (array_is_list($review)) {
            return array_values(array_filter($review, 'is_array'));
        }

        return isset($review['edge']) ? [$review] : [];
    }

    /** 把本章用到的原文记入已安排集合。同一章重复时记一条问题。
     * @param  array<string, true>  $seen
     * @param  list<string>  $problems
     */
    private static function absorbUses(array &$seen, array &$problems, mixed $uses, bool $rejectDuplicate): void
    {
        $list = is_string($uses) ? ($uses === '' ? [] : [$uses]) : (is_array($uses) && array_is_list($uses) ? $uses : []);
        $unique = [];
        foreach ($list as $edge) {
            if (! is_string($edge) || $edge === '') {
                continue;
            }
            if ($rejectDuplicate && isset($unique[$edge])) {
                $problems[] = '「'.$edge.'」在同一章里重复了';
            }
            $unique[$edge] = true;
            $seen[$edge] = true;
        }
    }

    /** Unicode 空白不算有效内容。 */
    private static function text(mixed $value): void
    {
        if (! is_string($value) || preg_match('/(*UCP)\S/u', $value) !== 1) {
            throw new InvalidArgumentException('主角优势文本为空或类型不正确');
        }
    }

    /** 拼进句子时去掉末尾句号，避免两个句号叠在一起。 */
    private static function trimPeriod(string $value): string
    {
        return preg_replace('/。+$/u', '', $value) ?? $value;
    }
}
