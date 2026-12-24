<?php

namespace Tests\Feature;

use App\Filament\Resources\Novels\NovelResource;
use App\Filament\Resources\Novels\Pages\EditChapterDraft;
use App\Filament\Resources\Novels\Pages\EditFormalChapter;
use App\Filament\Resources\Novels\Pages\ReadChapter;
use App\Models\CanonicalCommit;
use App\Models\ChapterReadingScore;
use App\Models\ChapterSubmissionRun;
use App\Models\ChapterSubmissionValidation;
use App\Models\ChapterVersion;
use App\Models\Novel;
use App\Models\User;
use App\Services\Pipeline\ContentSchema;
use App\Services\Pipeline\FormalBodyEdit;
use App\Services\Pipeline\FormalChapterExport;
use App\Services\Pipeline\ReadingRecordService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

/** 阅读和问题记录绑定不可变版本，不越书、不泄漏账号备注。 */
class C09ReadingTest extends TestCase
{
    use DatabaseMigrations;

    /** 在内存库迁移应用与设置。 */
    protected function migrateFreshUsing(): array
    {
        return ['--path' => ['database/migrations', 'database/settings']];
    }

    /** 清理隔离证据后才能回滚保护历史的迁移。 */
    protected function tearDown(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        DB::table('reading_records')->delete();
        B04ContentTest::clearFixtures();
        parent::tearDown();
    }

    /** 全局记录编号与章内版本号不相等时，阅读器必须展示真实章内版本。 */
    public function test_reader_displays_chapter_version_instead_of_global_id(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create());
        $version = ChapterVersion::factory()->create(['version' => 7]);
        $version->chapter->update(['current_candidate_version_id' => $version->id]);
        $this->assertNotSame(7, $version->id);
        Livewire::test(ReadChapter::class, ['record' => $version->chapter->novel_id])
            ->assertSee('V7（记录 #'.$version->id.'）')
            ->assertDontSee('版本#'.$version->id)
            ->mountAction('versions')->assertSee('V7（记录 #'.$version->id.'）');
    }

    /** 已读幂等且不污染新版本；问题摘录必须来自原文。 */
    public function test_read_and_issue_records_are_version_scoped(): void
    {
        $version = ChapterVersion::factory()->create();
        $actor = User::factory()->create();
        $service = app(ReadingRecordService::class);
        $novelId = $version->chapter->novel_id;
        $service->record($novelId, $version->id, $actor, 'read');
        $service->record($novelId, $version->id, $actor, 'read');
        $service->record($novelId, $version->id, $actor, 'issue', '林澈', '这里需要说明来历');
        $this->assertSame(2, DB::table('reading_records')->count());
        $this->assertSame($version->body, $version->fresh()->body);
        $this->expectException(ValidationException::class);
        $service->record($novelId, $version->id, $actor, 'issue', '不存在的摘录', '说明');
    }

    /** 业务校验失败显示在弹窗内，保留问题说明并支持修正摘录后提交。 */
    public function test_issue_accepts_separate_excerpts_and_copy_whitespace_but_preserves_source(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create());
        $body = "林岚拖着工具箱走进修复站。\n中间一段不摘录。\n许澄说：“这里是一百四十二，下一条是一百五十一。”";
        $version = ChapterVersion::factory()->create(['body' => $body, 'body_hash' => hash('sha256', $body)]);
        $version->chapter->update(['current_candidate_version_id' => $version->id]);
        $quote = "\u{FEFF}林岚 拖着工具箱\r\n走进修复站。\r\n\r\n许澄说：“这里是一百四十二，\u{00A0}下一条是一百五十一。\u{200B}";
        Livewire::test(ReadChapter::class, ['record' => $version->chapter->novel_id])
            ->callAction('feedback', ['quote' => $quote, 'note' => '开场缺少背景，叙事过于流程化'])
            ->assertHasNoActionErrors()->assertNotified('已保存原文问题');
        $this->assertDatabaseHas('reading_records', ['version_id' => $version->id,
            'quote' => "林岚拖着工具箱走进修复站。\n\n许澄说：“这里是一百四十二，下一条是一百五十一。",
            'note' => '开场缺少背景，叙事过于流程化']);
        $this->assertSame($body, $version->fresh()->body);
        // 标点或文字真正改变仍然拒绝，并指出错误发生在第二处摘录。
        $page = Livewire::test(ReadChapter::class, ['record' => $version->chapter->novel_id])
            ->callAction('feedback', ['quote' => "林岚拖着工具箱走进修复站。\n\n许澄说：“这里是一百四十三，", 'note' => '待核对'])
            ->assertHasActionErrors(['quote'])->assertNotified('阅读反馈未保存');
        $this->assertStringContainsString('第2处摘录', $page->instance()->getErrorBag()->first('mountedActions.0.data.quote'));
        $this->assertSame(1, DB::table('reading_records')->count());
    }

    /** 阅读反馈合并了原文问题与本章打分：只打分也能保存，再打覆盖自己上一次；两项都不填、或问题只填一半时拒绝。 */
    public function test_feedback_saves_scores_and_requires_one_part(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create());
        $version = ChapterVersion::factory()->create();
        $version->chapter->update(['current_candidate_version_id' => $version->id]);
        $scores = ['payoff' => 4, 'emotion' => 3, 'voice' => 3, 'pacing' => 2, 'style_fit' => 4, 'ai_tone' => 3];
        Livewire::test(ReadChapter::class, ['record' => $version->chapter->novel_id])
            ->callAction('feedback', ['scores' => $scores])->assertHasNoActionErrors()->assertNotified('已保存本章打分');
        $this->assertSame($scores, ChapterReadingScore::where('version_id', $version->id)->sole()->scores);
        Livewire::test(ReadChapter::class, ['record' => $version->chapter->novel_id])
            ->callAction('feedback', ['quote' => '林澈', 'note' => '人物出场太突然', 'scores' => [...$scores, 'pacing' => 4]])->assertHasNoActionErrors()->assertNotified('已保存原文问题和本章打分');
        $this->assertSame(4, ChapterReadingScore::where('version_id', $version->id)->sole()->scores['pacing']);
        $this->assertSame(1, DB::table('reading_records')->where('kind', 'issue')->count());
        // 弹窗会带出上次的打分；清空后两项都不填、问题只填一半、打分只填一项都拒绝。
        $cleared = array_fill_keys(array_keys($scores), null);
        Livewire::test(ReadChapter::class, ['record' => $version->chapter->novel_id])
            ->callAction('feedback', ['scores' => $cleared])->assertHasActionErrors(['note'])->assertNotified('阅读反馈未保存');
        Livewire::test(ReadChapter::class, ['record' => $version->chapter->novel_id])
            ->callAction('feedback', ['quote' => '林澈', 'scores' => $cleared])->assertHasActionErrors(['note']);
        Livewire::test(ReadChapter::class, ['record' => $version->chapter->novel_id])
            ->callAction('feedback', ['scores' => [...$cleared, 'payoff' => 4]])->assertHasActionErrors(['scores']);
        $this->assertSame(1, DB::table('reading_records')->where('kind', 'issue')->count());
    }

    /** 说明校验错误不能错误归入摘录字段，避免误导作者反复修改原文。 */
    public function test_invalid_note_has_its_own_validation_field(): void
    {
        $version = ChapterVersion::factory()->create();
        try {
            app(ReadingRecordService::class)->record($version->chapter->novel_id, $version->id, User::factory()->create(), 'issue', '林澈', '');
            $this->fail('空白问题说明必须拒绝');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('note', $error->errors());
            $this->assertArrayNotHasKey('quote', $error->errors());
        }
    }

    /** 业务校验失败显示在弹窗内，保留问题说明并支持修正摘录后提交。 */
    public function test_issue_modal_shows_source_error_and_can_retry_without_losing_note(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create());
        $version = ChapterVersion::factory()->create();
        $version->chapter->update(['current_candidate_version_id' => $version->id]);
        $page = Livewire::test(ReadChapter::class, ['record' => $version->chapter->novel_id])
            ->callAction('feedback', ['quote' => '不在原文中的摘录', 'note' => '缺少人物背景，叙事缺少情绪起伏'])
            ->assertHasActionErrors(['quote'])
            ->assertNotified('阅读反馈未保存')
            ->assertSet('mountedActions.0.data.note', '缺少人物背景，叙事缺少情绪起伏');
        $this->assertSame(0, DB::table('reading_records')->count());
        $page->fillForm(['quote' => '林澈'], 'mountedActionSchema0')
            ->callMountedAction()->assertHasNoActionErrors()->assertNotified('已保存原文问题');
        $this->assertDatabaseHas('reading_records', ['version_id' => $version->id, 'kind' => 'issue', 'quote' => '林澈', 'note' => '缺少人物背景，叙事缺少情绪起伏']);
    }

    /** 标题下以标签显示来源、版本和字数；正文逐段排版；没有原文问题时不显示问题区。 */
    public function test_reader_shows_compact_badges_and_paragraphs(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create());
        $body = "第一段正文。\n第二段正文。";
        $version = ChapterVersion::factory()->create(['body' => $body, 'body_hash' => hash('sha256', $body), 'character_count' => 12]);
        $version->chapter->update(['current_candidate_version_id' => $version->id]);

        Livewire::test(ReadChapter::class, ['record' => $version->chapter->novel_id])
            ->assertSee('候选 / 历史版本')->assertSee('12 字')
            ->assertDontSee('我未标记读完')->assertDontSee('我已读完')->assertDontSee('标记此版本已读')
            ->assertDontSee('已编辑')->assertActionHidden('editBody')
            ->assertSeeHtml('<p style="margin:0 0 .9em;text-indent:2em">第一段正文。</p>')
            ->assertDontSee('我的原文问题')->assertActionDoesNotExist('markRead')
            ->assertDontSeeHtml('data-reader-pager');
    }

    /** 正文末尾按相邻章给出上一章、下一章；只有一章时不显示翻页。 */
    public function test_reader_pages_to_adjacent_chapters_after_the_body(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create());
        $firstBody = '第一章正文。';
        $secondBody = '第二章正文。';
        $first = ChapterVersion::factory()->create(['body' => $firstBody, 'body_hash' => hash('sha256', $firstBody), 'character_count' => ContentSchema::count($firstBody)]);
        $second = ChapterVersion::factory()->create(['body' => $secondBody, 'body_hash' => hash('sha256', $secondBody), 'character_count' => ContentSchema::count($secondBody)]);
        $first->chapter->update(['current_candidate_version_id' => $first->id]);
        $second->chapter->update(['novel_id' => $first->chapter->novel_id, 'number' => 2, 'current_candidate_version_id' => $second->id]);
        $novelId = $first->chapter->novel_id;
        $previousUrl = NovelResource::getUrl('reader', ['record' => $novelId, 'chapter' => 1]);
        $nextUrl = NovelResource::getUrl('reader', ['record' => $novelId, 'chapter' => 2]);

        Livewire::test(ReadChapter::class, ['record' => $novelId])
            ->assertSee($firstBody)
            ->assertSeeHtml('data-reader-pager')
            ->assertSeeHtml('href="'.$nextUrl.'"')
            ->assertDontSeeHtml('href="'.$previousUrl.'"')
            ->assertActionHidden('previous')
            ->assertActionVisible('next');
        Livewire::withQueryParams(['chapter' => 2])->test(ReadChapter::class, ['record' => $novelId])
            ->assertSee($secondBody)
            ->assertSeeHtml('data-reader-pager')
            ->assertSeeHtml('href="'.$previousUrl.'"')
            ->assertDontSeeHtml('href="'.$nextUrl.'"')
            ->assertActionVisible('previous')
            ->assertActionHidden('next');
        $this->get($nextUrl)->assertOk()->assertSee($secondBody)->assertSeeHtml('data-reader-pager');
    }

    /** 历史版本不能从另一小说URL打开，自己的备注不会展示给其他账号。 */
    public function test_reader_checks_lineage_and_hides_other_users_notes(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $actor = User::factory()->create();
        $this->actingAs($actor);
        $version = ChapterVersion::factory()->create();
        $chapter = $version->chapter;
        $chapter->update(['current_candidate_version_id' => $version->id]);
        $url = NovelResource::getUrl('reader', ['record' => $chapter->novel_id, 'chapter' => $chapter->number]);
        $this->get($url)->assertOk()->assertSee($version->body)->assertSee('候选 / 历史版本');
        app(ReadingRecordService::class)->record($chapter->novel_id, $version->id, $actor, 'issue', '林澈', '仅本账号可见的备注');
        $this->get($url)->assertSee('仅本账号可见的备注');
        $this->actingAs(User::factory()->create())->get($url)->assertDontSee('仅本账号可见的备注');
        $other = Novel::factory()->create();
        $this->get(NovelResource::getUrl('reader', ['record' => $other, 'version' => $version->id]))->assertNotFound();
    }

    /** 正式正文可反复原位替换标题和正文；只有改过的正式稿才显示已编辑，候选和空白保存都不记。 */
    public function test_reader_replaces_submitted_body_and_marks_only_edited_formal_text(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create());
        $body = "灶边原来的卤方。\n第二段先留着。";
        [$version, $commit] = $this->committedChapter($body);
        $novelId = $version->chapter->novel_id;
        $candidateBody = '这是还没提交的候选。';
        $candidate = ChapterVersion::factory()->create([
            'run_id' => $version->run_id,
            'body' => $candidateBody,
            'body_hash' => hash('sha256', $candidateBody),
            'character_count' => ContentSchema::count($candidateBody),
            'manually_edited' => true,
        ]);
        DB::table('search_documents')->insert([
            'novel_id' => $novelId, 'chapter_id' => $version->chapter_id, 'commit_id' => $commit->id, 'version_id' => $version->id,
            'chapter_number' => 1, 'chunk_number' => 0, 'start_offset' => 0, 'body' => $body, 'body_hash' => $version->body_hash,
            'chunk_hash' => hash('sha256', $body), 'entity_names' => '[]', 'entity_text' => '', 'profile' => 'test', 'indexed_at' => now(),
        ]);
        $frozen = app(FormalChapterExport::class)->build($novelId, 1, 'txt');
        $editorUrl = NovelResource::getUrl('formalEditor', ['record' => $novelId, 'chapter' => 1]);

        Livewire::test(ReadChapter::class, ['record' => $novelId])
            ->assertSee('正式版本')->assertDontSee('已编辑')->assertActionVisible('editBody')
            ->assertActionHasUrl('editBody', $editorUrl);
        Livewire::test(EditFormalChapter::class, ['record' => $novelId])
            ->assertSee('标题')->assertSee('正文')->assertSet('data.title', $version->title)
            ->assertSet('data.body', EditChapterDraft::displayBody($body))
            ->set('data.body', EditChapterDraft::displayBody('###'))
            ->call('save')->assertHasErrors(['data.body'])->assertNotified('正文未保存');
        $this->assertSame($body, $version->fresh()->body);
        $this->assertSame($version->title, $version->fresh()->title);
        $this->assertFalse($version->fresh()->manually_edited);
        $this->assertSame(1, DB::table('search_documents')->where('commit_id', $commit->id)->count());

        $next = "灶边改过的卤方。\n第二段也改了。";
        Livewire::test(EditFormalChapter::class, ['record' => $novelId])
            ->set('data.title', '灶边改过的章名')
            ->set('data.body', EditChapterDraft::displayBody($next))
            ->call('save')->assertHasNoErrors()->assertNotified('已替换正式正文')
            ->assertRedirect(NovelResource::getUrl('reader', ['record' => $novelId, 'chapter' => 1]));
        Livewire::test(ReadChapter::class, ['record' => $novelId])
            ->assertSee('已编辑')->assertSee('灶边改过的章名')->assertSee('灶边改过的卤方。')->assertDontSee('灶边原来的卤方。');
        $saved = $version->fresh();
        $this->assertSame('灶边改过的章名', $saved->title);
        $this->assertSame('灶边改过的章名', $saved->chapter->title);
        $this->assertSame($next, $saved->body);
        $this->assertSame(hash('sha256', $next), $saved->body_hash);
        $this->assertSame(ContentSchema::count($next), $saved->character_count);
        $this->assertTrue($saved->manually_edited);
        $receipt = $commit->fresh()->result;
        $this->assertSame($saved->body_hash, $receipt['body_hash']);
        $this->assertSame(2, $receipt['event_count']);
        $this->assertSame(0, DB::table('search_documents')->where('commit_id', $commit->id)->count());

        $again = '灶边又改了一次。';
        Livewire::test(EditFormalChapter::class, ['record' => $novelId])
            ->set('data.body', EditChapterDraft::displayBody($again))
            ->call('save')->assertHasNoErrors()->assertNotified('已替换正式正文');
        Livewire::test(ReadChapter::class, ['record' => $novelId])->assertSee('已编辑')->assertSee($again);
        $this->assertSame($again, $version->fresh()->body);
        $this->assertSame('灶边改过的章名', $version->fresh()->title);
        $this->assertTrue($version->fresh()->manually_edited);
        $this->assertSame(hash('sha256', $again), $commit->fresh()->result['body_hash']);

        try {
            app(FormalChapterExport::class)->fromManifest($novelId, '书', $frozen['manifest'], 'txt');
            $this->fail('改正文前冻结的导出清单不能再按旧摘要下载');
        } catch (InvalidArgumentException $error) {
            $this->assertSame('冻结清单与正式来源不一致', $error->getMessage());
        }
        $this->assertStringContainsString($again, app(FormalChapterExport::class)->build($novelId, 1, 'txt')['content']);

        Livewire::withQueryParams(['version' => $candidate->id])->test(ReadChapter::class, ['record' => $novelId])
            ->assertSee('候选 / 历史版本')->assertSee($candidateBody)->assertDontSee('已编辑')->assertActionHidden('editBody');
    }

    /** 原位替换不放开候选稿，空白标题不能保存，回执里的其他字段仍不可覆盖。 */
    public function test_formal_edit_does_not_open_other_fields_or_candidates(): void
    {
        $version = ChapterVersion::factory()->create();
        try {
            $version->update(['title' => '改名']);
            $this->fail('候选正文仍不可覆盖');
        } catch (LogicException $error) {
            $this->assertSame('成功保存的候选或检查不可覆盖', $error->getMessage());
        }
        try {
            app(FormalBodyEdit::class)->replace($version, $version->title, '一段还没提交的正文。');
            $this->fail('未提交的正文不能编辑');
        } catch (InvalidArgumentException $error) {
            $this->assertSame('只有已经正式提交的正文可以编辑', $error->getMessage());
        }
        $this->assertSame('林澈对照原档，确认航线被人篡改。', $version->fresh()->body);
        $this->assertFalse($version->fresh()->manually_edited);

        [$formal, $commit] = $this->committedChapter('已经提交的正文。');
        try {
            app(FormalBodyEdit::class)->replace($formal, '   ', $formal->body);
            $this->fail('空白标题不能替换正式稿');
        } catch (InvalidArgumentException $error) {
            $this->assertSame('标题不能为空', $error->getMessage());
        }
        try {
            app(FormalBodyEdit::class)->replace($formal, $formal->title, " \n\t");
            $this->fail('空白正文不能替换正式稿');
        } catch (InvalidArgumentException $error) {
            $this->assertSame('正文不能为空', $error->getMessage());
        }
        $formal->chapter->novel->update(['chapters_done' => 0]);
        try {
            app(FormalBodyEdit::class)->replace($formal, $formal->title, '不该写上的正文。');
            $this->fail('还没计入连续正式章的正文不能编辑');
        } catch (InvalidArgumentException $error) {
            $this->assertSame('只有已经正式提交的正文可以编辑', $error->getMessage());
        }
        $this->assertSame('已经提交的正文。', $formal->fresh()->body);
        $this->assertSame($formal->title, $formal->fresh()->title);
        try {
            $commit->update(['reason' => '改理由']);
            $this->fail('回执其余字段不可覆盖');
        } catch (LogicException $error) {
            $this->assertSame('正式或候选审计产物不可覆盖', $error->getMessage());
        }
    }

    /** 做一章已正式提交的夹具，回执摘要与正文一致。
     * @return array{0: ChapterVersion, 1: CanonicalCommit}
     */
    private function committedChapter(string $body): array
    {
        $version = ChapterVersion::factory()->create([
            'body' => $body, 'body_hash' => hash('sha256', $body), 'character_count' => ContentSchema::count($body),
        ]);
        $version->chapter->novel->update(['chapters_done' => 1, 'state_version' => 1]);
        $submission = ChapterSubmissionRun::factory()->create(['version_id' => $version->id]);
        $validation = ChapterSubmissionValidation::factory()->create(['submission_run_id' => $submission->id]);
        $commit = CanonicalCommit::factory()->create([
            'validation_id' => $validation->id, 'previous_state_version' => 0, 'state_version' => 1,
            'result' => ['body_hash' => $version->body_hash, 'event_count' => 2, 'chapters_done' => 1],
        ]);
        $version->chapter->update(['formal_version_id' => $version->id, 'canonical_commit_id' => $commit->id]);

        return [$version->fresh(), $commit->fresh()];
    }
}
