<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageStoryPresets;
use App\Filament\Resources\Novels\Pages\CreateNovel;
use App\Filament\Resources\Novels\Pages\ViewNovel;
use App\Filament\Resources\Novels\Schemas\NovelForm;
use App\Models\CostLog;
use App\Models\Novel;
use App\Models\NovelSettingConfirmation;
use App\Models\StoryPreset;
use App\Models\User;
use App\Services\Pipeline\CreateNovelService;
use App\Services\Pipeline\StoryPresetExchange;
use App\Services\Pipeline\StoryProfile;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

/** 题材包与文风预设：内置数据、建书冻结、后台增删改与 AI 起草示范段落。 */
class StoryPresetsTest extends TestCase
{
    use DatabaseMigrations;

    /** 只迁移项目表和设置。
     * @return array<string, mixed>
     */
    protected function migrateFreshUsing(): array
    {
        return ['--path' => ['database/migrations', 'database/settings']];
    }

    /** 后台账号与假队列，禁止意外网络请求。 */
    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create());
        Queue::fake();
        Http::preventStrayRequests();
    }

    /** 向导默认创建真实设定小说；还原模式后迁移回滚的保护才不拦截夹具清理。 */
    protected function tearDown(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        DB::table('novel_setting_confirmations')->delete();
        DB::table('novels')->update(['generation_mode' => 'simulation', 'creative_brief' => null]);
        parent::tearDown();
    }

    /** 合法建书输入。
     * @return array<string, mixed>
     */
    private function input(array $extra = []): array
    {
        return ['title' => '灶火人家', 'premise_raw' => '重生回到八十年代，摆摊卖卤味养活一家人。', 'target_chapters' => 10,
            'chapter_length_policy' => ['min_characters' => 2500, 'max_characters' => 3500], ...$extra];
    }

    /** 迁移带上原有六个题材包和文风，并在其后追加内置目录；避开现实生活与现实悬疑。 */
    public function test_builtin_presets_are_seeded(): void
    {
        $this->assertSame(['era', 'rebirth', 'transmigration', 'history', 'alt_history', 'xuanhuan', 'xianxia', 'urban', 'scifi', 'suspense', 'game', 'military', 'ancient_romance', 'modern_romance', 'quick_transmigration', 'heroine', 'system', 'farming', 'rules_horror', 'infinite', 'checkin', 'space', 'livestream', 'upgrade', 'invincible', 'apocalypse', 'interstellar', 'household', 'palace', 'son_in_law', 'entertainment', 'female_suspense', 'war_god'], array_keys(StoryPreset::options('genre')));
        $this->assertSame(['humorous', 'rigorous', 'colloquial', 'passionate', 'sweet', 'classical', 'shuangwen', 'plain', 'seasoned', 'plain_narration', 'ornate', 'literary', 'strategic', 'chuunibyou'], array_keys(StoryPreset::options('style')));
        foreach (StoryPreset::all() as $preset) {
            $this->assertSame($preset->content, StoryProfile::normalize($preset->kind, $preset->content), $preset->key.'的内置内容应已是规范结构');
        }
    }

    /** 建书冻结整份副本：之后修改或删除列表项都不影响本书输入；没填题材文字时用题材包名称。 */
    public function test_creation_freezes_a_copy_into_the_novel(): void
    {
        $novel = app(CreateNovelService::class)->createAndStart($this->input(['genre_pack' => 'era', 'style_preset' => 'colloquial']))->novel;
        $this->assertSame('年代', $novel->genre);
        $this->assertSame(StoryProfile::VERSION, $novel->story_profile['version']);
        $frozen = $novel->planningInput()['story_profile'];
        StoryPreset::where('key', 'colloquial')->update(['name' => '改过的名字']);
        $this->assertSame($frozen, $novel->fresh()->planningInput()['story_profile']);
        $this->assertSame('生活口语 · 泼辣', $frozen['style']['name']);
        $this->assertArrayNotHasKey('story_profile', app(CreateNovelService::class)->createAndStart($this->input(['title' => '未选题材']))->novel->planningInput());
    }

    /** 主题材包之外可叠加设定元素：其世界规则、禁忌和开篇必备交代一并冻结并进入设定指令；主题材包本身不会重复叠加。 */
    public function test_story_elements_are_frozen_with_checklist(): void
    {
        Livewire::test(CreateNovel::class)->fillForm($this->input())->set('data.genre_pack', 'history')->set('data.story_elements', ['transmigration'])
            ->call('create')->assertHasNoFormErrors();
        $profile = Novel::sole()->story_profile;
        $this->assertSame(['transmigration'], array_column($profile['elements'], 'key'));
        $checklist = StoryProfile::openingChecklist($profile);
        $this->assertContains('主角的身份、官职或出身，以及眼下的处境', $checklist);
        $this->assertContains('怎么穿来的', $checklist);
        $this->assertStringContainsString('本书叠加设定元素「穿越」：现代知识要落地', StoryProfile::instructions($profile));
        $this->assertSame(2, StoryPreset::where('key', 'rebirth')->value('version'));
        // 服务端同样去掉与主题材包相同的元素。
        $direct = app(CreateNovelService::class)->createAndStart($this->input(['title' => '直接建书', 'genre_pack' => 'history', 'story_elements' => ['history', 'transmigration']]))->novel;
        $this->assertSame(['transmigration'], array_column($direct->story_profile['elements'], 'key'));
        $this->expectException(ValidationException::class);
        app(CreateNovelService::class)->createAndStart($this->input(['title' => '未知元素', 'story_elements' => ['nope']]));
    }

    /** 停用的项不能用于建书，也不出现在下拉框。 */
    public function test_disabled_preset_cannot_be_used(): void
    {
        StoryPreset::where('key', 'era')->update(['disabled_at' => now()]);
        $this->assertArrayNotHasKey('era', StoryPreset::options('genre'));
        $this->expectException(ValidationException::class);
        app(CreateNovelService::class)->createAndStart($this->input(['genre_pack' => 'era']));
    }

    /** 文风必选：默认口语化，清空后不能建书。 */
    public function test_wizard_requires_style(): void
    {
        Livewire::test(CreateNovel::class)->assertSet('data.style_preset', 'colloquial')->fillForm([...$this->input(), 'style_preset' => null])
            ->call('create')->assertHasFormErrors(['style_preset' => 'required']);
        $this->assertSame(0, Novel::count());
    }

    /** 锁定核心设定前可以改题材、文风和强度；文风参考片段随补充要求保存。确认后拒绝再改。 */
    public function test_profile_can_change_until_the_setting_is_confirmed(): void
    {
        $novel = app(CreateNovelService::class)->createAndStart($this->input([
            'genre_pack' => 'era', 'style_preset' => 'colloquial', 'style_intensity' => 'low',
            'creative_brief' => ['style_sample' => '她把伞往旁边一偏，自己半边肩膀湿了。'],
        ]))->novel;
        $this->assertSame('low', $novel->story_profile['style_intensity']);
        $this->assertSame('她把伞往旁边一偏，自己半边肩膀湿了。', $novel->creative_brief['style_sample']);
        StoryProfile::retarget($novel, 'xuanhuan', 'passionate', ['rebirth'], null, 'high', ['humorous', 'passionate'], ['spoken_dialogue']);
        $profile = $novel->fresh()->story_profile;
        $this->assertSame(['xuanhuan', 'passionate', 'high'], [$profile['genre']['key'], $profile['style']['key'], $profile['style_intensity']]);
        $this->assertSame(['rebirth'], array_column($profile['elements'], 'key'));
        $this->assertSame(['humorous'], array_column($profile['style_layers'], 'key'));
        $this->assertSame(['spoken_dialogue'], $profile['style_boosts']);
        NovelSettingConfirmation::factory()->create(['novel_id' => $novel->id]);
        $this->expectException(InvalidArgumentException::class);
        StoryProfile::retarget($novel->fresh(), 'era', 'colloquial', [], null, 'mid');
    }

    /** 建书滑杆停在高时，冻结的文风强度是 high，并带上顶格约束。 */
    public function test_wizard_slider_stores_high_intensity(): void
    {
        $page = Livewire::test(CreateNovel::class);
        $html = $page->html();
        $this->assertStringNotContainsString('function (value)', $html);
        $this->assertStringContainsString("({0: '低', 1: '中', 2: '高'})[Math.round(\$value)]", $html);
        $this->assertStringContainsString("behavior: 'none'", $html);
        $this->assertStringContainsString('step: null', $html);
        $this->assertStringContainsString('_styleDrag', $html);
        $this->assertStringNotContainsString('step: 1', $html);
        $page->fillForm($this->input())->assertFormFieldExists('style_intensity')->set('data.style_intensity', 1.6)
            ->call('create')->assertHasNoFormErrors();
        $profile = Novel::sole()->story_profile;
        $this->assertSame('high', $profile['style_intensity']);
        $this->assertStringContainsString('顶格执行', StoryProfile::instructions($profile));
    }

    /** 建书冻结最多两种叠加文风和人味指令；主文风不重复写入叠加项。 */
    public function test_wizard_stores_style_layers_and_boosts(): void
    {
        Livewire::test(CreateNovel::class)->fillForm($this->input([
            'style_preset' => 'colloquial',
            'style_layers' => ['humorous'],
            'style_boosts' => ['less_narration', 'short_sentences'],
        ]))->assertFormFieldExists('style_sample_file')->assertFormFieldExists('style_layers')->assertFormFieldExists('style_boosts')
            ->call('create')->assertHasNoFormErrors();
        $profile = Novel::sole()->story_profile;
        $this->assertSame(['humorous'], array_column($profile['style_layers'], 'key'));
        $this->assertSame(['short_sentences', 'less_narration'], $profile['style_boosts']);
        Livewire::test(ViewNovel::class, ['record' => Novel::sole()->id])
            ->assertSee('人味：多用短句、减少说明性旁白')
            ->assertSee('多用短句：一句一件事，少用长从句和排比。')
            ->assertSee('减少说明性旁白：少解释人物心理和道理，改成能看见的动作和对白。')
            ->assertDontSee('增加口语化对话');
        $this->assertStringContainsString('本书另叠文风「幽默风趣」', StoryProfile::instructions($profile));
        $this->assertStringNotContainsString('本书另叠文风「生活口语', StoryProfile::instructions($profile));
        $this->assertStringContainsString('多用短句', StoryProfile::polishIntent($profile));
        $this->assertStringContainsString('减少说明性旁白', StoryProfile::instructions($profile));
        $skipped = app(CreateNovelService::class)->createAndStart($this->input([
            'title' => '主文风不重复', 'style_preset' => 'colloquial', 'style_layers' => ['colloquial', 'humorous'],
        ]))->novel;
        $this->assertSame(['humorous'], array_column($skipped->story_profile['style_layers'], 'key'));
        try {
            app(CreateNovelService::class)->createAndStart($this->input(['title' => '三种文风', 'style_layers' => ['humorous', 'rigorous', 'passionate']]));
            $this->fail('叠加文风不能超过两种');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('style_layers', $exception->errors());
        }
        try {
            app(CreateNovelService::class)->createAndStart($this->input(['title' => '未知文风', 'style_layers' => ['nope']]));
            $this->fail('不存在的叠加文风不能建书');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('style_layers', $exception->errors());
        }
    }

    /** 向导选题材包后自动带出推荐文风，建书后两者都冻结。 */
    public function test_wizard_suggests_style_from_genre(): void
    {
        Livewire::test(CreateNovel::class)->fillForm($this->input())->set('data.genre_pack', 'xuanhuan')->assertSet('data.style_preset', 'passionate')
            ->call('create')->assertHasNoFormErrors();
        $profile = Novel::sole()->story_profile;
        $this->assertSame(['xuanhuan', 'passionate'], [$profile['genre']['key'], $profile['style']['key']]);
    }

    /** 后台新建、修改（版本加一）、复制、停用、删除；内置项不能删除。 */
    public function test_admin_manages_presets(): void
    {
        $page = Livewire::test(ManageStoryPresets::class)->assertSee('幽默风趣')
            ->callAction('create', ['kind' => 'style', 'key' => 'dialect', 'name' => '东北话', 'content' => ['narrator_attitude' => '唠嗑', 'humor_level' => 'high']])
            ->assertHasNoActionErrors();
        $custom = StoryPreset::where('key', 'dialect')->sole();
        $this->assertFalse($custom->is_builtin);
        $this->assertSame('唠嗑', $custom->content['narrator_attitude']);
        $page->callTableAction('edit', $custom, ['content' => ['vocabulary' => '东北方言'], 'priority' => 9])->assertHasNoTableActionErrors();
        $this->assertSame([2, '东北方言', 9], [$custom->fresh()->version, $custom->fresh()->content['vocabulary'], $custom->fresh()->priority]);
        $page->callTableAction('duplicate', $custom, ['key' => 'dialect_two', 'name' => '东北话二'])->assertHasNoTableActionErrors();
        $this->assertSame('东北方言', StoryPreset::where('key', 'dialect_two')->sole()->content['vocabulary']);
        $this->assertSame(9, StoryPreset::where('key', 'dialect_two')->sole()->priority);
        $builtin = StoryPreset::where('key', 'humorous')->sole();
        $page->callTableAction('toggle', $builtin)->assertTableActionHidden('delete', $builtin);
        $this->assertNotNull($builtin->fresh()->disabled_at);
        $page->callTableAction('delete', $custom);
        $this->assertNull($custom->fresh());
        Livewire::test(ManageStoryPresets::class)->callAction('create', ['kind' => 'style', 'key' => 'dialect_two', 'name' => '重复'])->assertHasActionErrors(['key' => 'unique']);
    }

    /** AI 起草示范段落：一次请求，去掉编号和过短的行，替换现有示范并加版本。 */
    public function test_ai_drafts_style_samples(): void
    {
        config(['ai.providers.openai.key' => 'sk-isolated-style-samples', 'ai.providers.openai.url' => 'https://api.openai.com/v1']);
        $text = "1. 老周把秤砣往案板上一磕，眼睛都不抬：“缺斤短两？您拿回家称，差一钱我赔您一斤。”\n\n2. 巷口的风裹着卤香往人鼻子里钻，排队的人越排越长，连对门卖烧饼的都探出头来瞅。\n\n好的\n\n3. 她攥着那张欠条，手抖得厉害，可开口的时候声音一点没抖：“今天这钱，您还也得还，不还也得还。”";
        Http::fake(['*' => Http::response(B02SettingTest::response($text))]);
        $preset = StoryPreset::where('key', 'colloquial')->sole();
        Livewire::test(ManageStoryPresets::class)->callTableAction('samples', $preset, ['model' => 'gpt-4.1-mini'])->assertHasNoTableActionErrors()->assertNotified('已写入 3 段示范');
        $samples = $preset->fresh()->content['samples'];
        $this->assertCount(3, $samples);
        $this->assertStringStartsWith('老周把秤砣', $samples[0]);
        $this->assertSame(2, $preset->fresh()->version);
        $this->assertSame('style-samples-v1', CostLog::sole()->prompt_version);
        Http::assertSent(function ($request): bool {
            $payload = json_encode($request->data(), JSON_UNESCAPED_UNICODE);

            return $request['max_output_tokens'] === 2048 && str_contains((string) $payload, '三段原创示范');
        });
    }

    /** 总字数只存下来并估算章数；预设可导入导出，权重能排到内置项前面。 */
    public function test_words_priority_and_preset_exchange(): void
    {
        Livewire::test(CreateNovel::class)->assertSee('节奏变化')->assertSee('偶发细节')->assertSee('非完美逻辑')->assertFormFieldExists('expected_words');
        $this->assertSame(286, NovelForm::chaptersForWords(1000000, 3500));
        $this->assertNull(NovelForm::chaptersForWords('', 3500));
        $novel = app(CreateNovelService::class)->createAndStart($this->input([
            'expected_words' => 1000000,
            'style_preset' => 'colloquial',
            'style_boosts' => ['imperfect_logic', 'incidental_detail', 'rhythm_variation'],
        ]))->novel;
        $this->assertSame(1000000, $novel->expected_words);
        $this->assertSame(10, $novel->target_chapters);
        $this->assertArrayNotHasKey('expected_words', $novel->planningInput());
        $this->assertSame(['rhythm_variation', 'incidental_detail', 'imperfect_logic'], $novel->story_profile['style_boosts']);
        StoryPreset::create([
            'kind' => 'genre', 'key' => 'ahead', 'name' => '靠前', 'is_builtin' => false, 'version' => 1, 'priority' => 5,
            'content' => StoryProfile::normalize('genre', ['core_promise' => '先看见']),
        ]);
        $this->assertSame('ahead', array_key_first(StoryPreset::options('genre')));
        $exchange = app(StoryPresetExchange::class);
        $document = $exchange->document();
        $this->assertSame(1, $document['version']);
        $this->assertSame(['created' => 0, 'skipped' => count($document['presets'])], $exchange->import($document));
        $this->assertSame(['created' => 0, 'skipped' => 0], $exchange->import(['version' => 1, 'presets' => []]));
        $imported = $exchange->import(['version' => 1, 'presets' => [[
            'kind' => 'genre', 'key' => 'custom_pack', 'name' => '自建题材', 'description' => '说明',
            'content' => ['core_promise' => '承诺'], 'disabled' => true, 'priority' => 40, 'is_builtin' => true,
        ]]]);
        $this->assertSame(['created' => 1, 'skipped' => 0], $imported);
        $row = StoryPreset::where('key', 'custom_pack')->sole();
        $this->assertFalse($row->is_builtin);
        $this->assertSame(40, $row->priority);
        $this->assertNotNull($row->disabled_at);
        $this->assertSame('承诺', $row->content['core_promise']);
        try {
            $exchange->import(['version' => 1, 'presets' => [
                ['kind' => 'style', 'key' => 'kept_out', 'name' => '不该留下'],
                ['kind' => 'style', 'key' => 'too_long_name', 'name' => str_repeat('名', 65)],
            ]]);
            $this->fail('超长名称应拒绝');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('64', $exception->getMessage());
        }
        $this->assertNull(StoryPreset::where('key', 'kept_out')->first());
        $json = json_encode($exchange->document(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        Livewire::test(ManageStoryPresets::class)->callAction('exportPresets')->assertFileDownloaded('story-presets.json', $json, 'application/json; charset=UTF-8');
        Livewire::test(ManageStoryPresets::class)->callAction('importPresets', ['document' => '{'])->assertNotified('预设未导入');
        Livewire::test(ManageStoryPresets::class)->callAction('importPresets', ['document' => json_encode(['version' => 1, 'presets' => [['kind' => 'style', 'key' => 'imported_voice', 'name' => '导入腔']]], JSON_UNESCAPED_UNICODE)])
            ->assertNotified('已导入 1 项');
        $this->assertFalse(StoryPreset::where('key', 'imported_voice')->sole()->is_builtin);
    }
}
