<?php

namespace Tests\Unit;

use App\Services\Pipeline\ContentExecutionContract;
use App\Services\Pipeline\StoryProfile;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** 题材与文风的整理、渲染和正文要求。 */
class StoryProfileTest extends TestCase
{
    /** 整理只保留已知字段，去空白和空项，权重夹在0至100，未知幽默程度归为无。 */
    public function test_normalize_drops_unknown_fields_and_clamps(): void
    {
        $genre = StoryProfile::normalize('genre', ['core_promise' => ' 越过越好 ', 'payoff_types' => [['name' => '打脸', 'weight' => 150], ['name' => ' ', 'weight' => 5]], 'taboos' => ['圣母', ''], 'extra' => 'x']);
        $this->assertSame('越过越好', $genre['core_promise']);
        $this->assertSame([['name' => '打脸', 'weight' => 100]], $genre['payoff_types']);
        $this->assertSame(['圣母'], $genre['taboos']);
        $this->assertArrayNotHasKey('extra', $genre);
        $this->assertSame('none', StoryProfile::normalize('style', ['humor_level' => 'max'])['humor_level']);
    }

    /** 写法要求按字段渲染；作者手写的要求优先。 */
    public function test_fragment_renders_fields_unless_overridden(): void
    {
        $style = StoryProfile::normalize('style', ['narrator_attitude' => '吐槽', 'humor_level' => 'high', 'humor_devices' => ['反差'], 'banned_words' => ['空气凝固']]);
        $this->assertSame('叙述口吻：吐槽；幽默程度高，手法以反差为主；不用这些词：空气凝固。', StoryProfile::fragment($style));
        $this->assertSame('只写短句。', StoryProfile::fragment([...$style, 'draft_fragment' => '只写短句。']));
    }

    /** 正文要求带文风名称、示范说明、读者承诺与禁忌；正文资料只带示范段落和题材要点。 */
    public function test_instructions_and_payload(): void
    {
        $profile = ['version' => StoryProfile::VERSION,
            'genre' => ['key' => 'era', 'name' => '年代', 'version' => 1, 'content' => StoryProfile::normalize('genre', ['core_promise' => '日子越过越红火。', 'taboos' => ['受辱不反击']])],
            'style' => ['key' => 'x', 'name' => '泼辣', 'version' => 1, 'content' => StoryProfile::normalize('style', ['narrator_attitude' => '大姐讲古', 'samples' => ['示范一。']])]];
        $text = StoryProfile::instructions($profile);
        $this->assertStringContainsString('本书文风「泼辣」：叙述口吻：大姐讲古。', $text);
        $this->assertStringContainsString('不照搬其中的人物、情节和句子', $text);
        $this->assertStringNotContainsString('示范一。', $text);
        $this->assertStringContainsString('1. 示范一。', StoryProfile::sampleInstructions($profile));
        $this->assertSame('', StoryProfile::sampleInstructions(['version' => StoryProfile::VERSION]));
        $this->assertStringContainsString('1. 示范一。', ContentExecutionContract::draftWriting(['story_profile' => $profile, 'sample_instruction' => true]));
        $this->assertStringNotContainsString('1. 示范一。', ContentExecutionContract::draftWriting(['story_profile' => $profile]));
        $this->assertStringContainsString('换一个开场地点', ContentExecutionContract::draftWriting(['scene_streak' => '开场地点「灯塔」配上收尾人物「工头」已经连续2章。本章换一个开场地点，或换掉收尾时在场的人。']));
        $this->assertStringContainsString('文风强度：中。', $text);
        $this->assertStringContainsString('给读者的承诺是日子越过越红火。', $text);
        $this->assertStringContainsString('题材禁忌：受辱不反击。', $text);
        $this->assertSame(['name' => '泼辣', 'samples' => ['示范一。']], StoryProfile::bodyPayload($profile)['style']);
        $this->assertSame('中', StoryProfile::bodyPayload($profile)['style_intensity']);
        $this->assertSame("\n".StoryProfile::intensityLine([]), StoryProfile::instructions(['version' => StoryProfile::VERSION]));
    }

    /** 低少用句式和幽默，高要求文风特征反复出现，滑杆数字与档位对应。 */
    public function test_intensity_changes_the_injected_style_rules(): void
    {
        $style = ['key' => 'x', 'name' => '泼辣', 'version' => 1, 'content' => StoryProfile::normalize('style', [
            'narrator_attitude' => '大姐讲古', 'sentence_rhythm' => '短句抖包袱', 'humor_level' => 'high', 'humor_devices' => ['反差'], 'banned_words' => ['空气凝固'], 'samples' => ['示范一。'],
        ])];
        $low = StoryProfile::instructions(['style' => $style, 'style_intensity' => 'low']);
        $high = StoryProfile::instructions(['style' => $style, 'style_intensity' => 2]);
        $this->assertStringContainsString('少用这种文风的特殊句式', $low);
        $this->assertStringContainsString('可以略带「大姐讲古」', $low);
        $this->assertStringContainsString('不用这些词：空气凝固', $low);
        $this->assertStringNotContainsString('幽默程度高', $low);
        $this->assertStringContainsString('不要照着腔调写满', $low);
        $this->assertStringContainsString('顶格执行', $high);
        $this->assertStringContainsString('幽默程度高，手法以反差为主', $high);
        $this->assertStringContainsString('以上每一条都要在对白和描写里反复出现', $high);
        $this->assertStringContainsString('语气要贯穿对白和描写', $high);
        $this->assertSame(['low', 'mid', 'high'], [StoryProfile::intensityKey(0), StoryProfile::intensityKey(1), StoryProfile::intensityKey('high')]);
        $this->expectException(InvalidArgumentException::class);
        StoryProfile::intensityKey('max');
    }

    /** 叠加文风和人味各写一次；主文风不重复。参考文本只留前 2000 字。 */
    public function test_layers_and_boosts_are_injected_once(): void
    {
        $style = fn (string $name, string $attitude): array => ['key' => $name, 'name' => $name, 'version' => 1, 'content' => StoryProfile::normalize('style', ['narrator_attitude' => $attitude])];
        $profile = ['style' => $style('泼辣', '大姐讲古'), 'style_layers' => [$style('冷', '一句一断')], 'style_boosts' => ['spoken_dialogue', 'short_sentences'], 'style_intensity' => 'mid'];
        $text = StoryProfile::instructions($profile);
        $this->assertSame(1, substr_count($text, '本书文风「泼辣」'));
        $this->assertStringContainsString('本书另叠文风「冷」：叙述口吻：一句一断', $text);
        $this->assertStringContainsString('多用短句', $text);
        $this->assertStringContainsString('增加口语化对话', $text);
        $this->assertStringNotContainsString('减少说明性旁白', $text);
        $intent = StoryProfile::polishIntent($profile);
        $this->assertStringContainsString('并带上「冷」', $intent);
        $this->assertStringContainsString('另叠「冷」', $intent);
        $this->assertStringContainsString('多用短句', $intent);
        $this->assertSame(
            [StoryProfile::STYLE_BOOSTS['short_sentences'], StoryProfile::STYLE_BOOSTS['spoken_dialogue']],
            StoryProfile::bodyPayload($profile)['style_boosts'],
        );
        $this->assertSame([
            StoryProfile::STYLE_BOOSTS['rhythm_variation'],
            StoryProfile::STYLE_BOOSTS['incidental_detail'],
            StoryProfile::STYLE_BOOSTS['imperfect_logic'],
        ], StoryProfile::boostLines(['style_boosts' => ['imperfect_logic', 'rhythm_variation', 'incidental_detail']]));
        $this->assertSame(['节奏变化', '偶发细节', '非完美逻辑'], StoryProfile::boostNames(['style_boosts' => ['imperfect_logic', 'rhythm_variation', 'incidental_detail']]));
        $this->assertStringContainsString('非完美逻辑', StoryProfile::boostChoiceMessage());
        $this->assertSame('甲', StoryProfile::referenceFromUpload('voice.md', " 甲 \n"));
        $this->assertSame(2000, mb_strlen(StoryProfile::referenceFromUpload('a.txt', str_repeat('字', 2005))));
    }

    /** 文风参考不收 Word。 */
    public function test_reference_upload_rejects_word_files(): void
    {
        $this->expectException(InvalidArgumentException::class);
        StoryProfile::referenceFromUpload('book.docx', '文字');
    }
}
