<?php

namespace App\Services\Pipeline;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;

/**
 * 社会秩序：新书冻结 generation_config.social_order 后，设定另写本书时代与地方的常理、各机构和身份的职权边界，以及当时的口语称谓与用词。
 * 确认设定里有 social_order 的书，大纲、细纲、正文按它安排人物能做什么、怎么说话；职权边界与常理并入检查的规则目录，
 * 人物越权或违背常理而正文没有交代原因的，按设定冲突送修订。旧书没有这个字段，各步骤不变。
 */
final class SocialOrder
{
    public const VERSION = 'c-social-order-v1';

    public const MIN_NORMS = 3;

    public const MAX_NORMS = 8;

    public const MIN_INSTITUTIONS = 3;

    public const MAX_INSTITUTIONS = 10;

    /** 合并时代资料或作者修订后允许的上限（给模型的生成要求仍按上面的条数）。 */
    public const STORED_MAX_NORMS = 12;

    public const STORED_MAX_INSTITUTIONS = 16;

    /** 新书是否冻结了社会秩序。
     * @param  array<string, mixed>|null  $config
     */
    public static function frozen(?array $config): bool
    {
        return ($config['social_order'] ?? null) === self::VERSION;
    }

    /** 确认设定里是否有社会秩序。
     * @param  array<string, mixed>|null  $setting
     */
    public static function present(?array $setting): bool
    {
        return is_array($setting['social_order'] ?? null);
    }

    /** 运行快照里生效的社会秩序：作者修订过就用冻结的修订版本，否则用确认设定里的；都没有时为 null。
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>|null
     */
    public static function effective(array $snapshot): ?array
    {
        if (is_array($snapshot['social_order_revision']['order'] ?? null)) {
            return $snapshot['social_order_revision']['order'];
        }

        return self::present($snapshot['confirmed_setting'] ?? null) ? $snapshot['confirmed_setting']['social_order'] : null;
    }

    /** 请求资料里的确认设定：有修订版本时用它替换社会秩序，快照里的确认设定副本本身不改（来源核对仍按原确认记录）。
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    public static function effectiveSetting(array $snapshot): array
    {
        $setting = $snapshot['confirmed_setting'];

        return is_array($snapshot['social_order_revision']['order'] ?? null) ? [...$setting, 'social_order' => $snapshot['social_order_revision']['order']] : $setting;
    }

    /** 设定结构新增的 social_order。 */
    public static function schema(JsonSchema $schema, int $maxNorms = self::MAX_NORMS, int $maxInstitutions = self::MAX_INSTITUTIONS): mixed
    {
        $text = fn () => $schema->string()->required();

        return $schema->object([
            'era_norms' => $schema->array()->items($schema->string())->min(self::MIN_NORMS)->max($maxNorms)->required(),
            'institutions' => $schema->array()->items($schema->object(['who' => $text(), 'can' => $text(), 'cannot' => $text(), 'channel' => $text()])->withoutAdditionalProperties())
                ->min(self::MIN_INSTITUTIONS)->max($maxInstitutions)->required(),
            'language' => $schema->object([
                'address' => $schema->array()->items($schema->object(['say' => $text(), 'avoid' => $text()])->withoutAdditionalProperties())->required(),
                'avoid_words' => $schema->array()->items($schema->string())->required(),
                'money_measure' => $text(),
            ])->withoutAdditionalProperties()->required(),
        ])->withoutAdditionalProperties()->required();
    }

    /** 宽松整理：文字去空白，空项丢掉；常理与职权条数不足时整份不合格。
     * @return array{era_norms: list<string>, institutions: list<array{who: string, can: string, cannot: string, channel: string}>, language: array{address: list<array{say: string, avoid: string}>, avoid_words: list<string>, money_measure: string}}
     */
    public static function parse(mixed $value): array
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException('社会秩序结构不正确');
        }
        $strings = fn (mixed $list): array => array_values(array_filter(array_map(fn (mixed $item): string => is_string($item) ? trim($item) : '', is_array($list) ? $list : []), fn (string $item): bool => $item !== ''));
        $objects = function (mixed $list, array $fields): array {
            $result = [];
            foreach (is_array($list) ? $list : [] as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $row = [];
                foreach ($fields as $field) {
                    $row[$field] = is_string($item[$field] ?? null) ? trim($item[$field]) : '';
                }
                if (! in_array('', $row, true)) {
                    $result[] = $row;
                }
            }

            return $result;
        };
        $norms = array_slice($strings($value['era_norms'] ?? null), 0, self::STORED_MAX_NORMS);
        $institutions = array_slice($objects($value['institutions'] ?? null, ['who', 'can', 'cannot', 'channel']), 0, self::STORED_MAX_INSTITUTIONS);
        if (count($norms) < self::MIN_NORMS || count($institutions) < self::MIN_INSTITUTIONS) {
            throw new InvalidArgumentException('社会秩序至少要有'.self::MIN_NORMS.'条时代常理和'.self::MIN_INSTITUTIONS.'个机构或身份的职权');
        }
        $language = is_array($value['language'] ?? null) ? $value['language'] : [];

        return ['era_norms' => $norms, 'institutions' => $institutions, 'language' => [
            'address' => $objects($language['address'] ?? null, ['say', 'avoid']),
            'avoid_words' => $strings($language['avoid_words'] ?? null),
            'money_measure' => is_string($language['money_measure'] ?? null) ? trim($language['money_measure']) : '',
        ]];
    }

    /** 把作者确认过的时代资料合并进社会秩序，以资料为准：同名（名称互相包含）的机构用资料覆盖，资料里有、设定里没有的补上；
     * 常理资料在前、设定多出的保留；称谓以资料为准；不用的词取并集；钱和度量以资料为准。设定里没有社会秩序时直接按资料生成。
     *
     * @param  array<string, mixed>|null  $order
     * @param  array<string, mixed>  $era  StoryProfile::normalizeEra 的结果
     * @return array<string, mixed>
     */
    public static function mergeReference(?array $order, array $era): array
    {
        $institutions = $order['institutions'] ?? [];
        foreach ($era['institutions'] as $reference) {
            $match = null;
            foreach ($institutions as $index => $item) {
                if (str_contains($item['who'], $reference['who']) || str_contains($reference['who'], $item['who'])) {
                    $match = $index;
                    break;
                }
            }
            $merged = [...$reference, 'channel' => $reference['channel'] !== '' ? $reference['channel'] : ($match === null ? '' : $institutions[$match]['channel'])];
            if ($match === null) {
                $institutions[] = $merged;
            } else {
                $institutions[$match] = $merged;
            }
        }
        $address = $era['address'];
        $avoided = array_column($address, 'avoid');
        foreach ($order['language']['address'] ?? [] as $item) {
            if (! in_array($item['avoid'], $avoided, true)) {
                $address[] = $item;
            }
        }

        return ['era_norms' => array_slice(array_values(array_unique([...$era['era_norms'], ...($order['era_norms'] ?? [])])), 0, self::STORED_MAX_NORMS),
            'institutions' => array_slice(array_values(array_map(fn (array $item): array => [...$item, 'channel' => $item['channel'] !== '' ? $item['channel'] : '没有可走的渠道'], $institutions)), 0, self::STORED_MAX_INSTITUTIONS),
            'language' => ['address' => $address,
                'avoid_words' => array_values(array_unique([...$era['avoid_words'], ...($order['language']['avoid_words'] ?? [])])),
                'money_measure' => $era['money_measure'] !== '' ? $era['money_measure'] : ($order['language']['money_measure'] ?? '')]];
    }

    /** 本书冻结的时代资料；没有时为 null。
     * @param  array<string, mixed>|null  $profile
     * @return array<string, mixed>|null
     */
    public static function reference(?array $profile): ?array
    {
        return isset($profile['era']['content']) ? StoryProfile::normalizeEra($profile['era']['content']) : null;
    }

    /** 设定或设定决策解析后合并时代资料；本书没选时代资料时原样返回。
     * @param  array<string, mixed>  $setting
     * @param  array<string, mixed>|null  $profile
     * @return array<string, mixed>
     */
    public static function applyReference(array $setting, ?array $profile): array
    {
        $era = self::reference($profile);
        if ($era === null || ($era['institutions'] === [] && $era['era_norms'] === [])) {
            return $setting;
        }

        return [...$setting, 'social_order' => self::mergeReference($setting['social_order'] ?? null, $era)];
    }

    /** 设定与设定决策附加的要求。 */
    public static function settingInstructions(bool $reference = false): string
    {
        return ($reference ? "\n时代资料：本书选了作者确认过的时代资料（novel.story_profile.era）。social_order以它为准：资料里的常理、机构职权和用语照搬，只补充本书特有的机构和身份，不能与资料冲突；资料写明某个机构没有某项权力的，不要写成有。" : '')
            ."\n社会秩序（social_order，故事要放在作者给定的时代和地方的常态社会里）："
            .'era_norms写'.self::MIN_NORMS.'至'.self::MAX_NORMS.'条这个时代、这个地方普通人都知道的常理，涉及家庭（婚嫁、分家、赡养）、单位与工作、买卖与管理、邻里人情，写成具体做法，例如"分家多是兄弟分灶，父母通常留在老宅或跟一个儿子过"。'
            .'institutions列出故事里会出现的'.self::MIN_INSTITUTIONS.'至'.self::MAX_INSTITUTIONS.'个机构或身份（单位的科室和干部、管理部门、派出所、街道、家族长辈等）：who写是谁，can写他管得了什么，cannot写他管不了什么，channel写他想对主角施压时只能走什么渠道（托谁、找谁、凭什么）。'
            .'language写当时当地的口语：address列出称谓（say是口语里怎么叫，avoid是不要用的书面或别的年代的叫法，例如say"后妈"、avoid"继母"），avoid_words列出不合年代或太生僻的词，money_measure写钱和度量怎么说（例如元角分、斤两）。'
            .'人物卡里有职权的人物，abilities和limitations按institutions写清职权边界，反派的目标和代表台词不能超出他的职权。'
            .'主角的abilities至少写三样不同的本事（手艺、人情、胆识等），作者创意里的口头禅和特长是人物特征，不是每章推进剧情的手段。'
            .'分工：时代常理和各机构的职权只写进social_order；world.rules只写本书特有的规则（例如重生、金手指的限制、特殊的家规），不要和social_order重复。';
    }

    /** 全书大纲、章节大纲附加的要求。 */
    public static function planInstructions(): string
    {
        return "\n社会秩序：情节要符合confirmed_setting.social_order。人物只能在自己的职权和人情范围内办事，institutions里写了管不了的事，要借别人之手就写出渠道（托谁、找谁、凭什么）；"
            .'违背era_norms的安排（例如分家后把父亲从继母身边带走）要么改掉，要么在章纲里写出让人信服的原因。';
    }

    /** 细纲与首稿附加的要求；首稿另带口语称谓与用词。 */
    public static function chapterInstructions(string $step): string
    {
        $text = "\n社会秩序：人物的行动按confirmed_setting.social_order，只在自己的职权和人情范围内办事，借别人之手要写出渠道；超出多数人常识的安排，";

        return $text.($step === 'fine'
            ? '细纲要安排一个场景交代原因。'
            : '正文要用人物的话或旁白交代原因。'.self::languageInstructions());
    }

    /** 首稿与修订的口语要求。 */
    public static function languageInstructions(): string
    {
        return '对白里的称谓按social_order.language.address说口语，不用avoid里的说法；不用avoid_words里的词和生僻方言词；钱和度量按money_measure。';
    }

    /** 独立检查附加的要求：越权或违背常理按设定冲突报。 */
    public static function checkInstructions(): string
    {
        return "\n社会秩序：rule_catalog里social-开头的是各机构和身份的职权边界，norm-开头的是时代常理。人物做了职权之外的事（没有写出借谁之手）、或情节违背常理而正文没有交代原因的，列入setting_violations，引用对应规则编号。";
    }

    /** 并入检查规则目录的条目。
     * @param  array<string, mixed>  $setting
     * @return array<string, string>
     */
    public static function rules(array $setting): array
    {
        if (! self::present($setting)) {
            return [];
        }
        $rules = [];
        foreach ($setting['social_order']['institutions'] ?? [] as $index => $item) {
            $rules['social-'.($index + 1)] = $item['who'].'——职权内：'.preg_replace('/。+$/u', '', $item['can']).'；职权外：'.preg_replace('/。+$/u', '', $item['cannot']).'；施压渠道：'.preg_replace('/。+$/u', '', $item['channel']).'。';
        }
        foreach ($setting['social_order']['era_norms'] ?? [] as $index => $norm) {
            $rules['norm-'.($index + 1)] = $norm;
        }

        return $rules;
    }
}
