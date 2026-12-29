<?php

namespace Tests\Feature;

use App\Enums\NovelStatus;
use App\Enums\Stage;
use App\Enums\StageStatus;
use App\Filament\Resources\Novels\Pages\CreateNovel;
use App\Models\CostLog;
use App\Models\Novel;
use App\Models\NovelStage;
use App\Models\User;
use App\Services\Ai\AiGenerationException;
use App\Services\Ai\PremiseAssistant;
use App\Services\Ai\PremiseAssistantAgent;
use App\Services\Ai\ProductionAssistant;
use Filament\Facades\Filament;
use Filament\Livewire\Topbar;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/** 右上角 AI 助手停在当前页，并按这本书的生产状态回答。 */
class ProductionAssistantTest extends TestCase
{
    use DatabaseMigrations;

    /** 内存测试库执行全部业务迁移。 */
    protected function migrateFreshUsing(): array
    {
        return ['--path' => ['database/migrations', 'database/settings']];
    }

    /** 中文菜单和后台面板。 */
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        app()->setLocale('zh_CN');
        $this->actingAs(User::factory()->create());
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    /** 不可变历史只在内存测试库清理。 */
    protected function tearDown(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        DB::table('novels')->update(['generation_mode' => 'simulation', 'creative_brief' => null]);
        parent::tearDown();
    }

    /** 个人资料下面是 AI 助手，当前页仍然打开，侧栏挂在这一页上。 */
    public function test_menu_item_opens_assistant_on_the_current_page(): void
    {
        $html = $this->get('/admin')->assertOk()->assertSee('生产总览')->assertSee('id="production-assistant"', false)->getContent();
        $profile = strpos($html, '个人资料');
        $action = strpos($html, "mountAction('productionAssistant'", $profile === false ? 0 : $profile);
        $theme = strpos($html, 'fi-theme-switcher', $profile === false ? 0 : $profile);
        $this->assertNotFalse($profile);
        $this->assertNotFalse($action);
        $this->assertNotFalse($theme);
        $this->assertLessThan($action, $profile);
        $this->assertLessThan($theme, $action);

        Livewire::test(Topbar::class)
            ->call('mountAction', 'productionAssistant')
            ->assertDispatched('open-modal', id: 'production-assistant')
            ->assertNoRedirect();
    }

    /** 未登录的页面不挂助手。 */
    public function test_guest_pages_do_not_mount_the_assistant(): void
    {
        auth()->logout();

        $this->get('/admin/login')->assertOk()->assertDontSee('production-assistant', false);
    }

    /** 提问带上当前书的失败状态，回答留在这一页的对话里。 */
    public function test_question_uses_the_open_novel_and_stays_in_the_panel(): void
    {
        $novel = Novel::factory()->create([
            'title' => '助手验收书',
            'status' => NovelStatus::Paused,
            'current_stage' => Stage::Outline,
            'chapters_done' => 0,
            'chapters_total' => 35,
        ]);
        NovelStage::factory()->create([
            'novel_id' => $novel->id,
            'stage' => Stage::Outline,
            'status' => StageStatus::Failed,
            'error_message' => '供应商请求结果无法确认，助手验收',
        ]);
        CostLog::factory()->create([
            'novel_id' => $novel->id,
            'status' => 'unknown',
            'error_category' => 'provider_connection',
            'error_message' => '供应商请求结果无法确认，助手验收',
            'requested_model' => 'grok-4.7',
        ]);
        $page = '/admin/novels/'.$novel->id.'/outline';
        $composed = app(ProductionAssistant::class)->compose('为什么停了', [], $page);
        $this->assertSame($novel->id, $composed['novel_id']);
        $this->assertStringContainsString('章纲', $composed['prompt']);
        $this->assertStringContainsString('助手验收书', $composed['prompt']);
        $this->assertStringContainsString('已暂停', $composed['prompt']);
        $this->assertStringContainsString('供应商请求结果无法确认，助手验收', $composed['prompt']);
        $this->assertStringContainsString('伏笔核对：还没有正式提交的章节', $composed['prompt']);

        Livewire::test('production-assistant')
            ->set('draft', '为什么停了')
            ->call('ask', $page)
            ->assertSet('draft', '')
            ->assertSee('为什么停了')
            ->assertSee('A03 Fake Provider');

        $log = CostLog::query()->where('prompt_version', 'assistant-v1')->first();
        $this->assertNotNull($log);
        $this->assertNull($log->novel_id);
        $this->assertSame('fake', $log->mode);
        $this->assertSame(hash('sha256', $composed['prompt']), $log->prompt_hash);
        $this->assertSame('production-assistant', $log->request_parameters['purpose']);

        Livewire::test('production-assistant')->assertSee('为什么停了')->assertSee('A03 Fake Provider');
    }

    /** 请求被中途掐断时，侧栏留下可再试的说明，输入还在。 */
    public function test_interrupted_ask_shows_a_retry_message(): void
    {
        $html = $this->get('/admin')->assertOk()->getContent();
        $this->assertStringContainsString('这次没有得到回答，请再试一次。', $html);
        $this->assertStringContainsString('.catch(() => failed = true)', $html);
        $this->assertStringContainsString('set_time_limit(120)', file_get_contents(resource_path('views/components/⚡production-assistant.blade.php')));
    }

    /** 空问题不调用模型。 */
    public function test_empty_question_is_rejected(): void
    {
        Livewire::test('production-assistant')->call('ask', '/admin')->assertHasErrors(['draft']);

        $this->assertSame(0, CostLog::query()->where('prompt_version', 'assistant-v1')->count());
    }

    /** 侧栏可以改选助手模型，生产和整理创意共用，下次打开还在。 */
    public function test_assistant_model_can_be_chosen_and_is_remembered(): void
    {
        config(['ai.providers.openai.key' => 'sk-assistant-isolated', 'ai.providers.openai.url' => 'https://api.openai.com/v1']);
        $assistant = app(ProductionAssistant::class);
        $this->assertSame('gpt-4.1-mini', $assistant->model());
        $this->assertSame('gpt-4.1', $assistant->resolve('gpt-4.1'));
        $this->assertArrayHasKey('gpt-4.1', $assistant->options());

        $html = $this->get('/admin')->assertOk()->getContent();
        $this->assertStringContainsString('助手模型', $html);
        $this->assertStringContainsString('生产问题和整理创意都用这个模型。', $html);

        Livewire::test('production-assistant')
            ->assertSee('助手模型')
            ->assertSet('model', 'gpt-4.1-mini')
            ->set('model', 'gpt-4.1')
            ->assertSet('model', 'gpt-4.1')
            ->set('draft', '为什么停了')
            ->call('ask', '/admin')
            ->assertSee('A03 Fake Provider')
            ->call('switchMode', 'premise')
            ->assertSet('model', 'gpt-4.1');

        $this->assertSame('gpt-4.1', session('assistant-model.'.auth()->id()));
        Livewire::test('production-assistant')->assertSet('model', 'gpt-4.1');

        try {
            $assistant->resolve('not-a-model');
            $this->fail('不可用的助手模型仍被接受');
        } catch (AiGenerationException $error) {
            $this->assertSame('请选择可用的助手模型。', $error->getMessage());
        }
    }

    /** 最终稿取标记之间的原文。问答轮没有标记，不当成整理稿。 */
    public function test_premise_extract_uses_the_marked_draft(): void
    {
        $instructions = (new PremiseAssistantAgent)->instructions();
        $this->assertStringContainsString('【原始创意】', $instructions);
        $this->assertStringContainsString('这一轮不要输出原始创意全文', $instructions);
        $this->assertStringContainsString('全部确认之后', $instructions);
        $this->assertSame('八十年代摆摊养活一家人。待定：结局。', PremiseAssistant::extract("说明。\n【原始创意】\n八十年代摆摊养活一家人。待定：结局。\n【原始创意结束】\n还可以改年代。"));
        $this->assertSame('', PremiseAssistant::extract('年代是八十年代还是九十年代？'));
        $prompt = app(PremiseAssistant::class)->compose('改成九十年代', [
            ['role' => 'user', 'text' => '重生摆摊'],
            ['role' => 'assistant', 'text' => '年代是八十年代还是九十年代？'],
        ]);
        $this->assertStringContainsString('改成九十年代', $prompt);
        $this->assertStringContainsString('重生摆摊', $prompt);
        $this->assertStringContainsString('年代是八十年代还是九十年代？', $prompt);
        $this->assertStringContainsString('不要输出原始创意全文', $prompt);
    }

    /** 整理创意的对话不挂在小说上；满意后创建页用这份整理稿，复制旧书时不用。 */
    public function test_premise_chat_fills_the_create_form_until_the_novel_is_saved(): void
    {
        Queue::fake();
        $assistant = Livewire::test('production-assistant')->call('switchMode', 'premise')->set('draft', '重生摆摊卖卤味')->call('ask', '/admin/novels/create');
        $assistant->assertSet('draft', '')->assertSee('重生摆摊卖卤味')->assertSee('A03 Fake Provider')->call('usePremise')->assertHasErrors(['draft']);
        $this->assertNull(PremiseAssistant::storedDraft());
        $final = "【原始创意】\n重生回八十年代，摆摊卖卤味养活一家人。\n【原始创意结束】";
        $assistant->set('messages', [
            ['role' => 'user', 'text' => '重生摆摊卖卤味'],
            ['role' => 'assistant', 'text' => $final],
            ['role' => 'user', 'text' => '结局呢'],
            ['role' => 'assistant', 'text' => '结局你想停在开店，还是先保住一家人？'],
        ])->call('usePremise')->assertHasNoErrors();
        $draft = PremiseAssistant::storedDraft();
        $this->assertSame('重生回八十年代，摆摊卖卤味养活一家人。', $draft);
        $log = CostLog::query()->where('prompt_version', 'premise-assistant-v2')->first();
        $this->assertNotNull($log);
        $this->assertNull($log->novel_id);
        $this->assertSame('premise-assistant', $log->request_parameters['purpose']);

        Livewire::test(CreateNovel::class)->assertSet('data.premise_raw', $draft)->assertSee('整理创意');
        Livewire::test(CreateNovel::class)->dispatch('premise-draft-accepted', premise: '九十年代的卤摊。')->assertSet('data.premise_raw', '九十年代的卤摊。');

        $source = Novel::factory()->create(['premise_raw' => '原来的创意', 'title' => '原书']);
        Livewire::withQueryParams(['copy_from' => $source->id])->test(CreateNovel::class)->assertSet('data.premise_raw', '原来的创意');

        Livewire::test(CreateNovel::class)->fillForm([
            'title' => '灶火人家',
            'premise_raw' => $draft,
            'style_preset' => 'colloquial',
            'target_chapters' => 10,
            'chapter_length_policy' => ['min_characters' => 2500, 'max_characters' => 3500],
        ])->call('create')->assertHasNoFormErrors();
        $this->assertSame($draft, Novel::query()->where('title', '灶火人家')->firstOrFail()->premise_raw);
        $this->assertNull(PremiseAssistant::storedDraft());

        Livewire::test('production-assistant')->assertSee('重生摆摊卖卤味')->call('switchMode', 'production')->assertDontSee('重生摆摊卖卤味');
    }
}
