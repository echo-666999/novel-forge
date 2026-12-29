<?php

namespace App\Services\Pipeline;

use App\Models\StoryPreset;

/** 把引导建书的分项回答按固定小标题拼成原始创意。留空的问题不写入，由设定生成补足。 */
final class GuidedPremise
{
    public const GUIDED = 'guided';

    public const PASTE = 'paste';

    /** 单个回答的最长字数。 */
    public const ANSWER_LIMIT = 2000;

    /** 交给助手的内容上限，与助手输入框一致。 */
    public const ASSISTANT_LIMIT = 2000;

    /** 分项问题：键 => [小标题, 问题, 填写提示]。顺序即原始创意里的顺序。
     * @var array<string, array{0: string, 1: string, 2: string}>
     */
    public const QUESTIONS = [
        'idea' => ['故事想法', '一句话创意', '例如：被抢走招工名额的女人重生回八十年代，靠摆卤味摊养活一家人'],
        'protagonist' => ['主角', '主角是谁', '姓名、年龄、身份、性格'],
        'situation' => ['开篇处境', '开篇时主角处在什么处境', '在哪生活、靠什么营生、手里有什么、缺什么'],
        'pressure' => ['眼前的压力', '主角眼前最急的麻烦是什么', '例如：下个月交不上房租，债主天天上门'],
        'desire' => ['主角的目标', '主角最想达成什么', '例如：在镇上开一间自己的卤味铺'],
        'advantage' => ['主角优势', '主角带着什么优势', '具体的手艺，或对某人、某事的了解，以及代价或会失手的地方'],
        'opposition' => ['对手与阻力', '主要对手或阻力是什么', '谁在拦着主角，或者什么处境让事情难办'],
        'characters' => ['关键人物', '还有哪些关键人物', '每人一行：姓名、和主角的关系'],
        'milestones' => ['阶段目标', '故事大致分哪几个阶段', '按先后写，每行一个阶段'],
        'preserved' => ['必须保留的细节', '哪些细节必须保留', '人名、口头禅、特定场面或你定下的取舍，每行一条'],
    ];

    /** 按当前填写方式得到原始创意。整段粘贴时原样使用。
     * @param  array<string, mixed>  $data
     */
    public static function compose(array $data): string
    {
        if (self::isPasted($data)) {
            $pasted = data_get($data, 'guide.pasted');

            return is_string($pasted) && trim($pasted) !== '' ? $pasted : '';
        }
        $answers = self::answers($data);
        if (array_keys($answers) === ['idea']) {
            return $answers['idea'];
        }
        $sections = [];
        foreach ($answers as $key => $answer) {
            $sections[] = '【'.self::QUESTIONS[$key][0]."】\n".$answer;
        }

        return implode("\n\n", $sections);
    }

    /** @param  array<string, mixed>  $data */
    public static function isPasted(array $data): bool
    {
        return data_get($data, 'guide.mode') === self::PASTE;
    }

    /** 已填写且当前适用的回答。
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    public static function answers(array $data): array
    {
        $answers = [];
        foreach (array_keys(self::QUESTIONS) as $key) {
            $value = data_get($data, 'guide.'.$key);
            if (is_string($value) && trim($value) !== '') {
                $answers[$key] = trim($value);
            }
        }
        if (isset($answers['advantage']) && ! self::hasAdvantage($data)) {
            unset($answers['advantage']);
        }

        return $answers;
    }

    /** 与设定生成同一口径：重生或穿越才问主角优势。判断时不看优势回答本身。
     * @param  array<string, mixed>  $data
     */
    public static function hasAdvantage(array $data): bool
    {
        $text = [];
        foreach (array_keys(self::QUESTIONS) as $key) {
            $value = data_get($data, 'guide.'.$key);
            if ($key !== 'advantage' && is_string($value)) {
                $text[] = $value;
            }
        }
        if (ProtagonistAdvantage::applies(null, implode("\n", $text))) {
            return true;
        }
        $genre = is_string($data['genre_pack'] ?? null) ? $data['genre_pack'] : '';
        $elements = array_values(array_filter((array) ($data['story_elements'] ?? []), 'is_string'));
        if ($genre === '' && $elements === []) {
            return false;
        }
        $names = StoryPreset::options('genre');

        return ProtagonistAdvantage::applies([
            'genre' => ['key' => $genre, 'name' => $names[$genre] ?? ''],
            'elements' => array_map(fn (string $key): array => ['key' => $key, 'name' => $names[$key] ?? ''], $elements),
        ], null);
    }

    /** 带进助手输入框的内容。题材和结局偏好一并附上，免得助手重复追问。
     * @param  array<string, mixed>  $data
     */
    public static function forAssistant(array $data, string $premise): string
    {
        if (trim($premise) === '') {
            return '';
        }
        $context = [];
        $genre = is_string($data['genre_pack'] ?? null) ? (StoryPreset::options('genre')[$data['genre_pack']] ?? null) : null;
        if ($genre !== null) {
            $context[] = '题材：'.$genre;
        }
        $elements = array_intersect_key(StoryPreset::options('genre'), array_flip(array_filter((array) ($data['story_elements'] ?? []), 'is_string')));
        if ($elements !== []) {
            $context[] = '叠加设定：'.implode('、', $elements);
        }
        $ending = data_get($data, 'creative_brief.ending_preference');
        if (is_string($ending) && trim($ending) !== '') {
            $context[] = '结局偏好：'.trim($ending);
        }

        return trim(implode("\n", $context)."\n\n".trim($premise));
    }
}
