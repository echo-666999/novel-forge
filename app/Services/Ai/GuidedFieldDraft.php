<?php

namespace App\Services\Ai;

use App\Models\StoryPreset;
use App\Services\Pipeline\CreateNovelService;
use App\Services\Pipeline\GuidedPremise;
use Illuminate\Support\Facades\App;
use Illuminate\Validation\ValidationException;

/** 引导建书里按已填内容起草一个输入框。费用不挂在小说上。 */
final class GuidedFieldDraft
{
    public const VERSION = 'guided-field-v1';

    /** 可以起草的输入框：键 => [名称, 表单路径, 字数上限]。 */
    public const FIELDS = [
        'idea' => ['一句话创意', 'guide.idea', GuidedPremise::ANSWER_LIMIT],
        'pasted' => ['完整创意', 'guide.pasted', PremiseAssistant::DRAFT_LIMIT],
        'protagonist' => ['主角是谁', 'guide.protagonist', GuidedPremise::ANSWER_LIMIT],
        'situation' => ['开篇处境', 'guide.situation', GuidedPremise::ANSWER_LIMIT],
        'pressure' => ['眼前的压力', 'guide.pressure', GuidedPremise::ANSWER_LIMIT],
        'desire' => ['主角的目标', 'guide.desire', GuidedPremise::ANSWER_LIMIT],
        'advantage' => ['主角优势', 'guide.advantage', GuidedPremise::ANSWER_LIMIT],
        'opposition' => ['对手与阻力', 'guide.opposition', GuidedPremise::ANSWER_LIMIT],
        'characters' => ['关键人物', 'guide.characters', GuidedPremise::ANSWER_LIMIT],
        'milestones' => ['阶段目标', 'guide.milestones', GuidedPremise::ANSWER_LIMIT],
        'preserved' => ['必须保留的细节', 'guide.preserved', GuidedPremise::ANSWER_LIMIT],
        'ending_preference' => ['结局偏好', 'creative_brief.ending_preference', 2000],
        'target_readers' => ['目标读者', 'creative_brief.target_readers', 2000],
        'selling_points' => ['核心卖点', 'creative_brief.selling_points', 2000],
        'forbidden_content' => ['禁用内容', 'creative_brief.forbidden_content', 2000],
        'style' => ['文风补充', 'creative_brief.style', 2000],
        'style_sample' => ['文风参考片段', 'creative_brief.style_sample', 2000],
    ];

    public function __construct(private AiTextGenerationService $texts, private ProductionAssistant $assistant) {}

    /** 表单路径。未知的键返回空。 */
    public static function path(string $field): ?string
    {
        return self::FIELDS[$field][1] ?? null;
    }

    /** 起草这一项并返回可写入输入框的正文。
     * @param  array<string, mixed>  $data
     */
    public function draft(string $field, array $data): string
    {
        if (! isset(self::FIELDS[$field])) {
            throw ValidationException::withMessages(['guide' => '没有这一项可以生成。']);
        }
        if ($field === 'advantage' && ! GuidedPremise::hasAdvantage($data)) {
            throw ValidationException::withMessages(['guide.advantage' => '只有重生或穿越的故事需要主角优势。']);
        }
        if ($field !== 'idea' && $field !== 'pasted' && $this->seed($data) === '') {
            throw ValidationException::withMessages(['guide.idea' => '先写下一句话创意，或粘贴完整创意，再生成这一项。']);
        }
        if (($field === 'idea' || $field === 'pasted') && $this->seed($data) === '' && trim((string) ($data['title'] ?? '')) === '') {
            throw ValidationException::withMessages(['title' => '先写下书名或一句话创意，再生成。']);
        }
        $model = $this->assistant->model();
        if ($model === null) {
            throw new AiGenerationException('请先在「模型供应商」保存可用密钥。', 'missing_credentials');
        }
        [, , $limit] = self::FIELDS[$field];
        $log = $this->texts->generate($this->prompt($field, $data), App::runningUnitTests() ? 'fake' : 'real', $model, null, promptVersion: self::VERSION, options: TextRequestOptions::guidedField());
        $text = $this->clean((string) $log->response_text, $limit);
        if ($text === '') {
            throw new AiGenerationException('这次没有生成可用的内容。', 'empty_response');
        }

        return $text;
    }

    /** 组装当次提示，供调用和测试核对同一份内容。
     * @param  array<string, mixed>  $data
     */
    public function prompt(string $field, array $data): string
    {
        [$label] = self::FIELDS[$field];
        $lines = ['请只起草「'.$label.'」这一项。', '已有内容：'];
        $title = trim((string) ($data['title'] ?? ''));
        if ($title !== '') {
            $lines[] = '书名：'.$title;
        }
        $genre = is_string($data['genre_pack'] ?? null) ? (StoryPreset::options('genre')[$data['genre_pack']] ?? null) : null;
        if (is_string($genre) && $genre !== '') {
            $lines[] = '题材：'.$genre;
        }
        $elements = array_intersect_key(StoryPreset::options('genre'), array_flip(array_filter((array) ($data['story_elements'] ?? []), 'is_string')));
        if ($elements !== []) {
            $lines[] = '叠加设定：'.implode('、', $elements);
        }
        $era = is_string($data['era_preset'] ?? null) ? (StoryPreset::options('era')[$data['era_preset']] ?? null) : null;
        if (is_string($era) && $era !== '') {
            $lines[] = '时代资料：'.$era;
        }
        $style = is_string($data['style_preset'] ?? null) ? (StoryPreset::options('style')[$data['style_preset']] ?? null) : null;
        if (is_string($style) && $style !== '' && in_array($field, ['style', 'style_sample'], true)) {
            $lines[] = '文风：'.$style;
        }
        if (GuidedPremise::isPasted($data)) {
            $pasted = trim((string) data_get($data, 'guide.pasted'));
            if ($pasted !== '' && $field !== 'pasted') {
                $lines[] = '完整创意：'.$pasted;
            }
        } else {
            foreach (GuidedPremise::answers($data) as $key => $answer) {
                if ($key !== $field) {
                    $lines[] = GuidedPremise::QUESTIONS[$key][0].'：'.$answer;
                }
            }
        }
        foreach (CreateNovelService::BRIEF_FIELDS as $key => $briefLabel) {
            $value = data_get($data, 'creative_brief.'.$key);
            if ($key !== $field && is_string($value) && trim($value) !== '') {
                $lines[] = $briefLabel.'：'.trim($value);
            }
        }
        $current = data_get($data, self::FIELDS[$field][1]);
        if (is_string($current) && trim($current) !== '') {
            $lines[] = '这一项作者已经写了：'.trim($current);
            $lines[] = '请另写一版，不要照抄。';
        }
        $lines[] = match ($field) {
            'characters' => '每人一行：姓名、和主角的关系。',
            'milestones' => '按先后写，每行一个阶段。',
            'preserved' => '每行一条必须保留的细节。',
            'style_sample' => '写一段 80 到 200 字的示范，只体现语气和节奏，不要复述故事情节。',
            'pasted' => '写成一段完整创意，包含背景、人物目标和主要矛盾，约四百到八百字。',
            'idea' => '写成一句到三句的故事想法。',
            default => '写成可以直接填进这一项的短文，不要超过这项该有的长度。',
        };

        return implode("\n", $lines);
    }

    /** @param  array<string, mixed>  $data */
    private function seed(array $data): string
    {
        if (GuidedPremise::isPasted($data)) {
            return trim((string) data_get($data, 'guide.pasted'));
        }

        return trim((string) data_get($data, 'guide.idea'));
    }

    private function clean(string $text, int $limit): string
    {
        $text = trim($text);
        $text = preg_replace('/^```(?:\w+)?\s*|\s*```$/u', '', $text) ?? $text;
        $text = trim($text, " \t\n\r\0\x0B\"“”");
        if (mb_strlen($text) > $limit) {
            $text = mb_substr($text, 0, $limit);
        }

        return trim($text);
    }
}
