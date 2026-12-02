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

    /** 设定结构新增的 social_order。 */
    public static function schema(JsonSchema $schema): mixed
    {
        $text = fn () => $schema->string()->required();

        return $schema->object([
            'era_norms' => $schema->array()->items($schema->string())->min(self::MIN_NORMS)->max(self::MAX_NORMS)->required(),
            'institutions' => $schema->array()->items($schema->object(['who' => $text(), 'can' => $text(), 'cannot' => $text(), 'channel' => $text()])->withoutAdditionalProperties())
                ->min(self::MIN_INSTITUTIONS)->max(self::MAX_INSTITUTIONS)->required(),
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
        $norms = array_slice($strings($value['era_norms'] ?? null), 0, self::MAX_NORMS);
        $institutions = array_slice($objects($value['institutions'] ?? null, ['who', 'can', 'cannot', 'channel']), 0, self::MAX_INSTITUTIONS);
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

    /** 设定与设定决策附加的要求。 */
    public static function settingInstructions(): string
    {
        return "\n社会秩序（social_order，故事要放在作者给定的时代和地方的常态社会里）："
            .'era_norms写'.self::MIN_NORMS.'至'.self::MAX_NORMS.'条这个时代、这个地方普通人都知道的常理，涉及家庭（婚嫁、分家、赡养）、单位与工作、买卖与管理、邻里人情，写成具体做法，例如"分家多是兄弟分灶，父母通常留在老宅或跟一个儿子过"。'
            .'institutions列出故事里会出现的'.self::MIN_INSTITUTIONS.'至'.self::MAX_INSTITUTIONS.'个机构或身份（单位的科室和干部、管理部门、派出所、街道、家族长辈等）：who写是谁，can写他管得了什么，cannot写他管不了什么，channel写他想对主角施压时只能走什么渠道（托谁、找谁、凭什么）。'
            .'language写当时当地的口语：address列出称谓（say是口语里怎么叫，avoid是不要用的书面或别的年代的叫法，例如say"后妈"、avoid"继母"），avoid_words列出不合年代或太生僻的词，money_measure写钱和度量怎么说（例如元角分、斤两）。'
            .'人物卡里有职权的人物，abilities和limitations按institutions写清职权边界，反派的目标和代表台词不能超出他的职权。'
            .'主角的abilities至少写三样不同的本事（手艺、人情、胆识等），作者创意里的口头禅和特长是人物特征，不是每章推进剧情的手段。';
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
