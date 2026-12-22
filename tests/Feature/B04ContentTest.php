<?php

namespace Tests\Feature;

use App\Enums\Stage;
use App\Enums\StageStatus;
use App\Models\CostLog;
use App\Models\Novel;
use App\Models\NovelOutlineChapter;
use App\Models\NovelOutlinePlan;
use App\Models\NovelStage;
use App\Services\Pipeline\ContentQualityContract;
use App\Services\Pipeline\ContentSchema;
use App\Services\Pipeline\PlanningJson;
use App\Services\Pipeline\ProgressionChecker;
use Database\Factories\NovelOutlinePlanFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** 历史产物夹具与纯协议验证；新业务保护由B04ExecutionTest覆盖。 */
class B04ContentTest extends TestCase
{
    /** 隔离库协议夹具只控制结构，不代表正文文学性通过。
     * @return array<string, mixed>
     */
    public static function validResponse(Request $request, bool $met = true): array
    {
        $payload = self::requestPayload($request, '冻结输入：');
        $step = CostLog::latest('id')->firstOrFail()->request_parameters['step'];
        if ($step === 'fine') {
            $data = self::fine();
        } elseif ($step === 'draft') {
            $data = ['title' => '隔离首章', 'paragraphs' => array_combine($payload['budget']['slots'], array_map(fn ($i): array => self::sceneParagraphs(intdiv($payload['budget']['min'] + $payload['budget']['max'], 2), mb_chr(0x4E00 + $i)), range(0, $payload['budget']['count'] - 1)))];
        } elseif ($step === 'revise') {
            $id = array_key_first($payload['available_anchors']);
            $data = ['ranges' => [['start_id' => $id, 'end_id' => $id, 'text' => [['kind' => 'narration', 'text' => $payload['available_anchors'][$id]['text'].'隔离修订。']], 'reason' => '隔离修订', 'addresses' => array_keys($payload['findings'])]]];
        } else {
            $id = array_key_first($payload['evidence_catalog']);
            $data = ['points' => array_map(fn ($point): array => ['id' => $point['id'], 'met' => $met, 'reason' => '隔离推进', 'evidence_ids' => [$id]], $payload['progression_points']),
                'hook' => ['met' => $met, 'reason' => '隔离钩子', 'evidence_ids' => [$id]], 'setting_violations' => [], 'continuity_issues' => [], 'story_tensions' => [],
                'finding_reviews' => array_map(fn ($finding): array => ['id' => $finding, 'disposition' => $met ? 'resolved' : 'unresolved', 'reason' => '隔离复核', 'evidence_ids' => [$id]], array_keys($payload['findings']))];
            // 请求结构带兑现点检查时附上只记录的结论。
            if (isset($request['text']['format']['schema']['properties']['payoff_review'])) {
                $data['payoff_review'] = ['delivery' => 'delivered', 'reason' => '隔离兑现：写成了完整场面', 'evidence_ids' => [$id]];
            }
        }
        $response = B02SettingTest::response(PlanningJson::encode($data));
        $response['model'] = $request['model'].'-2025-04-14';

        return $response;
    }

    /** 冻结历史夹具或纯契约回归，不通过旧业务路径生成运行。 */
    public static function clearFixtures(): void
    {
        // 派生检索块先于小说清理，正式来源约束保持开启。
        if (Schema::hasTable('search_documents')) {
            DB::table('search_documents')->delete();
        }
        // 清单仅在已核验隔离库内随夹具清理。
        if (Schema::hasTable('context_manifests')) {
            DB::table('context_manifests')->delete();
        }
        // 章纲修订按父版本倒序清理，再释放对大纲章节的外键。
        if (Schema::hasTable('outline_chapter_revisions')) {
            foreach (DB::table('outline_chapter_revisions')->orderByDesc('id')->pluck('id') as $id) {
                DB::table('outline_chapter_revisions')->where('id', $id)->delete();
            }
        }
        // 全书大纲生成的卷弧规划按父版本倒序清理。
        if (Schema::hasTable('social_order_versions')) {
            DB::table('social_order_versions')->delete();
        }
        if (Schema::hasTable('story_structure_versions')) {
            foreach (DB::table('story_structure_versions')->orderByDesc('id')->pluck('id') as $id) {
                DB::table('story_structure_versions')->where('id', $id)->delete();
            }
        }
        // 正式稿修订记录引用提交、正文版本和基线，最先清理。
        if (Schema::hasTable('formal_revision_chapters')) {
            DB::table('formal_revision_chapters')->delete();
            DB::table('formal_revisions')->delete();
        }
        // 仅清理隔离夹具，先释放伏笔对正式提交的外键。
        if (Schema::hasTable('foreshadow_evidence')) {
            DB::table('foreshadow_evidence')->delete();
            DB::table('foreshadows')->delete();
        }
        if (Schema::hasTable('chapter_submission_runs')) {
            DB::table('chapters')->update(['formal_version_id' => null, 'canonical_commit_id' => null, 'committed_at' => null]);
            foreach (['story_outbox_events', 'story_state_projections', 'story_events', 'open_item_backfills', 'canonical_commits', 'chapter_submission_validations', 'chapter_open_item_extractions', 'chapter_event_extractions', 'chapter_reviews', 'chapter_submission_runs', 'story_entities'] as $table) {
                // 隔离夹具先删除后继再删除前驱，保持真实外键约束开启。
                // 修订与重挂提交引用来源提交，同样按编号倒序删除。
                if (in_array($table, ['chapter_submission_runs', 'canonical_commits'], true)) {
                    foreach (DB::table($table)->orderByDesc('id')->pluck('id') as $id) {
                        DB::table($table)->where('id', $id)->delete();
                    }

                    continue;
                }
                DB::table($table)->delete();
            }
        }
        // 基线在提交之后清理：先释放小说的活动基线指针，再按父子倒序删除。
        if (Schema::hasTable('canonical_baselines')) {
            DB::table('novels')->update(['active_baseline_id' => null]);
            foreach (DB::table('canonical_baselines')->orderByDesc('id')->pluck('id') as $id) {
                DB::table('canonical_baselines')->where('id', $id)->delete();
            }
        }
        DB::table('chapters')->update(['current_candidate_version_id' => null, 'progression_result' => null]);
        DB::table('chapter_generation_runs')->update(['source_version_id' => null]);
        DB::table('chapter_progression_checks')->delete();
        foreach (DB::table('chapter_versions')->orderByDesc('id')->pluck('id') as $id) {
            DB::table('chapter_versions')->where('id', $id)->delete();
        }
        foreach (DB::table('chapter_generation_runs')->orderByDesc('id')->pluck('id') as $runId) {
            DB::table('chapter_generation_runs')->where('id', $runId)->delete();
        }
        DB::table('chapters')->delete();
        foreach (['novel_outline_chapters', 'novel_outline_plans', 'novel_setting_confirmations'] as $table) {
            DB::table($table)->delete();
        }
        DB::table('novels')->update(['generation_mode' => 'simulation']);
    }

    /** 冻结历史夹具或纯契约回归，不通过旧业务路径生成运行。 */
    public static function readyNovel(bool $fine = true, int $limit = 20, bool $rhythm = false, bool $threads = false): Novel
    {
        $config = (new NovelOutlinePlanFactory)->definition()['config'];
        $config['enable_fine_outline'] = $fine;
        $batch = B03OutlineTest::batch(rhythm: $rhythm);
        // 多线编排夹具：两条线索，第1章换反派视角并带一个短切镜头。
        if ($threads) {
            $batch['roadmap']['threads'] = [['key' => 'A', 'name' => '追查旧航线', 'type' => 'main', 'owner' => '林澈', 'goal' => '找到师父'], ['key' => 'B', 'name' => '篡改者的布局', 'type' => 'antagonist', 'owner' => '工头', 'goal' => '被揭穿']];
            foreach ($batch['chapters'] as &$threaded) {
                $threaded['threads'] = ['focus' => ['A', 'B'], 'pov' => $threaded['chapter_number'] === 1 ? '工头' : '林澈', 'cutaways' => [['thread' => 'B', 'content' => '工头连夜改了出港记录']]];
            }
            unset($threaded);
        }
        $plan = NovelOutlinePlan::factory()->create(['status' => 'completed', 'next_chapter' => 11, 'config' => $config, 'roadmap' => $batch['roadmap']]);
        foreach ($batch['chapters'] as &$chapter) {
            $chapter['progression_points'][0]['id'] = 'chapter-'.$chapter['chapter_number'].'-point-1';
        }
        unset($chapter);
        $stage = NovelStage::factory()->create(['novel_id' => $plan->novel_id, 'stage' => Stage::Outline, 'status' => StageStatus::Completed, 'input' => ['outline_plan_id' => $plan->id], 'output' => ['data' => $batch]]);
        foreach ($batch['chapters'] as $chapter) {
            NovelOutlineChapter::query()->create(['outline_plan_id' => $plan->id, 'source_stage_id' => $stage->id, ...$chapter]);
        }
        $novel = $plan->novel;
        $novel->update(['current_stage' => $fine ? Stage::FineOutline : Stage::Content, 'execution_count' => 2, 'max_execution_count' => $limit,
            'chapter_length_policy' => ['min_characters' => 20, 'max_characters' => 300]]);

        return $novel;
    }

    /** 按预算构造一个场景的段落列表：一段完整叙述加一段约占五分之一的对白，可见字数恰为给定值，可读性指标不越线。
     * @return list<array{kind: string, text: string}>
     */
    public static function sceneParagraphs(int $characters, string $character): array
    {
        $dialogue = max(4, intdiv($characters, 5));

        return [['kind' => 'narration', 'text' => str_repeat($character, $characters - $dialogue - 1).'。'], ['kind' => 'dialogue', 'text' => '“'.str_repeat('好', $dialogue - 3).'。”']];
    }

    /** 冻结历史夹具或纯契约回归，不通过旧业务路径生成运行。 */
    public static function fine(): array
    {
        return ['scenes' => [
            ['time' => '清晨', 'place' => '灯塔', 'transition' => '天刚亮，林澈守完夜班在灯塔里拆信', 'action' => '读取来信并记录可验证信息', 'change' => '取得待查线索', 'goal' => '林澈想弄清来信真伪', 'obstacle' => '守塔人劝她别多管闲事并提醒旧航线的事早就没人在意', 'emotional_beat' => '由迟疑转为决意', 'key_dialogue' => '守塔人问她图什么', 'present' => ['林澈', '守塔人'], 'props' => [['item' => '来信', 'holder' => '林澈']], 'point_ids' => ['chapter-1-point-1']],
            ['time' => '午后', 'place' => '档案室', 'transition' => '吃过午饭，她揣着信走到镇上的档案室', 'action' => '逐项比对航线记录', 'change' => '辨认篡改痕迹', 'goal' => '找到原始航线', 'obstacle' => '档案员拖延调阅', 'emotional_beat' => '怀疑落到熟人身上', 'key_dialogue' => '档案员否认有人动过档案', 'present' => ['林澈', '档案员'], 'props' => [['item' => '来信', 'holder' => '林澈'], ['item' => '航线记录', 'holder' => '档案室借阅台']], 'point_ids' => ['chapter-1-point-1']],
            ['time' => '傍晚', 'place' => '港口', 'transition' => '档案室关门后，她顺着签名去了港口', 'action' => '凭证据追查签名，发现签名指向仓库', 'change' => '明确后续调查地点', 'goal' => '追到签名的主人', 'obstacle' => '港口工头翻脸', 'emotional_beat' => '紧张升到顶点', 'key_dialogue' => '工头警告她别再查', 'present' => ['林澈'], 'props' => [['item' => '来信', 'holder' => '林澈']], 'point_ids' => []],
        ], 'hook' => '签名指向下一处调查地点', 'adjustments' => ['把验证安排在本章完成后才转入新线索'], 'hook_transition' => ['completed_state' => '已确认航线篡改', 'trigger' => '发现签名指向仓库', 'next_question' => '仓库与旧案有关联吗', 'point_ids' => ['chapter-1-point-1']]];
    }

    /** 冻结历史夹具或纯契约回归，不通过旧业务路径生成运行。 */
    public static function body(bool $good = true): string
    {
        return $good ? "林澈走进档案室，摊开原始航海图，一行一行核对来信的坐标。\n她发现原档被覆盖的红线，确认航线遭人篡改，拍下证据保存。\n她循着签名找到了港口仓库，决定明早向管理员查问。" : "林澈坐在灯塔里，反复想起师父。\n她望着海雾等待，仍然没有离开灯塔，也没有验证线索。";
    }

    /** 冻结历史夹具或纯契约回归，不通过旧业务路径生成运行。 */
    public static function check(bool $met = true): array
    {
        return ['points' => [['id' => 'chapter-1-point-1', 'met' => $met, 'reason' => $met ? '比对原档产生可验证新证据' : '只有回想和等待，没有完成比对与变化', 'evidence' => $met ? [['paragraph' => 2, 'quote' => '确认航线遭人篡改，拍下证据保存']] : []]],
            'hook' => ['met' => $met, 'reason' => $met ? '签名指向新地点，形成下一步行动' : '未形成新的调查方向', 'evidence' => $met ? [['paragraph' => 3, 'quote' => '循着签名找到了港口仓库']] : []], 'conflicts' => []];
    }

    /** 基础计数只计算正文可见非空白字符。 */
    public function test_plain_character_count(): void
    {
        $this->assertSame(2, ContentSchema::count("甲\n乙"));
    }

    /** 多出的字段丢掉；缺少的字段仍写明名字。已保存的笼统错误也能按步骤补上。 */
    public function test_key_mismatch_names_missing_and_extra_fields(): void
    {
        $payload = ['ranges' => [], 'character_budget' => ['current' => 1]];
        ContentSchema::keys($payload, ['ranges']);
        $this->assertSame(['ranges' => []], $payload);
        try {
            $missing = ['character_budget' => ['current' => 1]];
            ContentSchema::keys($missing, ['ranges']);
            $this->fail('缺少的字段必须拒绝');
        } catch (InvalidArgumentException $error) {
            $this->assertSame('字段缺失或包含额外字段：缺少ranges；多了character_budget', $error->getMessage());
        }
        $this->assertSame('字段缺失或包含额外字段：多了character_budget', ContentSchema::describeStoredFields('字段缺失或包含额外字段', 'revise', ['ranges' => [], 'character_budget' => ['current' => 1]]));
        $this->assertSame('修订范围过大', ContentSchema::describeStoredFields('修订范围过大', 'revise', ['ranges' => []]));
    }

    /** 裸段号对上当前锚点就收下；只剩未知编号时，肯定判断仍因缺少原文证据失败。 */
    public function test_check_maps_bare_paragraph_numbers_and_drops_unknown_evidence(): void
    {
        $body = self::body();
        $id = array_key_first(ContentSchema::anchors($body));
        $payload = [
            'points' => [['id' => 'chapter-1-point-1', 'met' => true, 'reason' => '比对完成', 'evidence_ids' => ['2', $id, $id, 'p999']]],
            'hook' => ['met' => true, 'reason' => '钩子成立', 'evidence_ids' => [3]],
            'setting_violations' => [],
            'continuity_issues' => [],
            'story_tensions' => [],
        ];
        $result = ContentQualityContract::check($payload, $body, ['chapter-1-point-1'], []);
        $this->assertSame('pass', $result['verdict']);
        $this->assertNotSame([], $result['points'][0]['evidence']);
        $payload['points'][0]['evidence_ids'] = ['p999'];
        try {
            ContentQualityContract::check($payload, $body, ['chapter-1-point-1'], []);
            $this->fail('肯定判断丢掉全部无效引用后仍须有原文证据');
        } catch (InvalidArgumentException $error) {
            $this->assertSame('肯定判断缺少原文证据', $error->getMessage());
        }
    }

    /** 旧格式证据及范围保护保留为纯契约回归。 */
    public function test_revision_rejects_unknown_anchor(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ContentSchema::revise(['edits' => [['paragraph' => 1, 'before' => '正文中不存在的原句', 'after' => '替换内容', 'reason' => '修补推进']]], self::body());
    }

    /** 旧格式证据及范围保护保留为纯契约回归。 */
    #[DataProvider('invalidChecks')]
    public function test_invalid_evidence_cannot_pass(string $kind): void
    {
        $check = self::check();
        match ($kind) {
            'quote' => $check['points'][0]['evidence'][0]['quote'] = '这句正文从未出现',
            'missing' => $check['points'] = [],
            'duplicate' => $check['points'][] = $check['points'][0],
            'paragraph' => $check['points'][0]['evidence'][0]['paragraph'] = 1,
            'unsupported' => $check['points'][0]['id'] = 'chapter-2-point-1',
        };
        $this->expectException(InvalidArgumentException::class);
        app(ProgressionChecker::class)->validate($check, self::body(), ['chapter-1-point-1']);
    }

    /** 旧格式证据及范围保护保留为纯契约回归。 */
    public static function invalidChecks(): array
    {
        return array_combine(['quote', 'missing', 'duplicate', 'paragraph', 'unsupported'], array_map(fn ($value) => [$value], ['quote', 'missing', 'duplicate', 'paragraph', 'unsupported']));
    }

    /** 旧格式证据及范围保护保留为纯契约回归。 */
    public function test_core_conflict_blocks_even_when_points_are_met(): void
    {
        $check = self::check();
        $check['conflicts'][] = ['reason' => '测试构造的核心规则冲突', 'evidence' => [['paragraph' => 1, 'quote' => '林澈走进档案室']]];
        $this->assertSame('blocked', app(ProgressionChecker::class)->validate($check, self::body(), ['chapter-1-point-1'])['verdict']);
    }

    /** 旧格式证据及范围保护保留为纯契约回归。 */
    public function test_unicode_evidence_and_character_count(): void
    {
        $result = app(ProgressionChecker::class)->validate(self::check(), self::body(), ['chapter-1-point-1']);
        $quote = $result['points'][0]['evidence'][0];
        $this->assertSame($quote['quote'], mb_substr(self::body(), $quote['start'], $quote['end'] - $quote['start']));
        $this->assertSame(4, ContentSchema::count("# 中\n文 **字**\u{200B}数"));
    }
}
