<?php

namespace Tests\Unit;

use App\Services\Pipeline\ChapterSubmissionService;
use App\Services\Pipeline\SubmissionContract;
use App\Services\Pipeline\SubmissionRejection;
use App\Services\Pipeline\SubmissionValidator;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** B05硬约束直接使用正文证据验证，不访问模型或业务数据库。 */
class SubmissionValidatorTest extends TestCase
{
    /** 长场景事件引用超过上限：冻结了提取纠正的运行保留开头和结尾各一半段落并记下原引用数；未冻结的仍拒绝。 */
    public function test_long_event_evidence_is_trimmed_only_when_repair_frozen(): void
    {
        $body = implode("\n", array_map(fn (int $i): string => '第'.$i.'段正文内容。', range(1, 12)));
        $data = ['proposed_entities' => [], 'patch' => [], 'events' => [['key' => 'event-1', 'event_type' => SubmissionContract::EVENT_TYPES[0], 'narrative_order' => 1, 'actor_ref' => 'entity-1', 'target_refs' => [],
            'time_scope' => 'present', 'fact_category' => 'objective_confirmed', 'summary' => '长场景', 'evidence_ids' => array_map(fn (int $i): string => 'p'.$i, range(1, 11))]]];
        $event = (new SubmissionValidator)->normalize($data, $body, [], true)['events'][0];
        $this->assertSame(['p1', 'p2', 'p3', 'p4', 'p8', 'p9', 'p10', 'p11'], $event['evidence_ids']);
        $this->assertSame(11, $event['evidence_trimmed_from']);
        $this->assertCount(SubmissionContract::MAX_EVIDENCE_PARAGRAPHS, $event['evidence']);
        $this->expectException(SubmissionRejection::class);
        (new SubmissionValidator)->normalize($data, $body);
    }

    /** 评审通过分支不允许阻塞项；本地仍拒绝绕过供应商Schema的矛盾响应。 */
    public function test_review_schema_and_local_guard_reject_pass_with_blocking(): void
    {
        $schema = SubmissionContract::schema(new JsonSchemaTypeFactory, 'review', ['p1' => ['text' => '林舟走进旧塔。']]);
        $pass = $schema['review']->toArray()['anyOf'][0]['properties'];
        $this->assertSame(['pass'], $pass['verdict']['enum']);
        $this->assertSame(['advisory'], $pass['findings']['items']['properties']['severity']['enum']);
        $this->expectExceptionMessage('REVIEW_INVALID');
        SubmissionContract::review(['review' => ['verdict' => 'pass', 'summary' => '自相矛盾响应', 'evidence_ids' => ['p1'],
            'findings' => [['kind' => 'structure', 'severity' => 'blocking', 'reason' => '错误标记', 'evidence_ids' => ['p1']]]]], '林舟走进旧塔。');
    }

    /** 供应商Schema同步本地属性约束，阻止本轮出现的错误字段组合。 */
    public function test_patch_schema_separates_subjective_and_reference_values(): void
    {
        $schema = SubmissionContract::schema(new JsonSchemaTypeFactory, 'extract', ['p1' => ['text' => '林舟走进旧塔。她相信信中线索。']]);
        $branches = [];
        foreach ($schema['events']->toArray()['items']['anyOf'] as $event) {
            array_push($branches, ...($event['properties']['state_changes']['items']['anyOf'] ?? []));
            if ($event['properties']['event_type']['enum'] === ['observation', 'statement', 'belief_change']) {
                $this->assertSame(0, $event['properties']['state_changes']['maxItems']);
            }
        }
        $this->assertCount(3, $branches);
        foreach ($branches as $branch) {
            $fields = $branch['properties'];
            $this->assertArrayNotHasKey('source_event_key', $fields);
            $property = $fields['property']['enum'][0];
            $this->assertFalse($branch['additionalProperties']);
            $this->assertNotContains($property, ['belief', 'knowledge']);
            if (in_array($property, ['location', 'item_owner'], true)) {
                $this->assertSame([''], $fields['value_text']['enum']);
                $this->assertSame($property === 'location' ? ['location'] : ['character', 'group'], $fields['value_ref']['anyOf'][0]['properties']['type']['enum']);
            } else {
                $this->assertSame(['alive', 'dead'], $fields['value_text']['enum']);
            }
        }
    }

    /** 新协议从事件包含关系生成补丁来源和参与者，重放仍受原验证器约束。 */
    public function test_nested_location_change_has_deterministic_source_and_participants(): void
    {
        $data = $this->extraction();
        $change = $data['patch'][0];
        unset($change['source_event_key'], $change['before_ref']);
        $event = $data['events'][0];
        $event['target_refs'] = [];
        $event['state_changes'] = [$change];
        $validator = new SubmissionValidator;
        $normalized = $validator->normalize(['events' => [$event]], '林舟走进旧塔。');
        $this->assertSame('event-1', $normalized['patch'][0]['source_event_key']);
        $this->assertSame(['entity-2'], $normalized['events'][0]['target_refs']);
        $this->assertSame('pass', $validator->validate($normalized, $this->catalog(), ['entities' => []])['verdict']);
        $prior = ['entities' => ['entity-1' => ['location' => ['value_ref' => 'entity-3']]]];
        $withPrior = $validator->normalize(['events' => [$event]], '林舟走进旧塔。', $prior);
        $this->assertSame('entity-3', $withPrior['patch'][0]['before_ref']);
        $this->assertSame('pass', $validator->validate($withPrior, $this->catalog(), $prior)['verdict']);
        $this->assertContains('PATCH_PRECONDITION_FAILED', array_column($validator->validate($withPrior, $this->catalog(), ['entities' => []])['errors'], 'code'));
        // 观察事件即使内嵌位置变化也不能放行，确保转换没有取消事实门禁。
        $event['event_type'] = 'observation';
        $invalid = $validator->normalize(['events' => [$event]], '林舟走进旧塔。');
        $this->assertContains('LOCATION_EVENT_REQUIRED', array_column($validator->validate($invalid, $this->catalog(), ['entities' => []])['errors'], 'code'));
        // 已保存的旧格式失败产物不自动补齐参与者。
        $data['events'][0]['target_refs'] = [];
        $legacy = $validator->normalize($data, '林舟走进旧塔。');
        $this->assertContains('PATCH_SOURCE_INVALID', array_column($validator->validate($legacy, $this->catalog(), ['entities' => []])['errors'], 'code'));
    }

    /** 新最小协议即使绕过供应商Schema，也不能把主观描述写成角色记忆。 */
    public function test_nested_subjective_projection_is_rejected_locally(): void
    {
        $event = $this->extraction()['events'][0];
        $event['event_type'] = 'belief_change';
        $event['state_changes'] = [['entity_ref' => 'entity-1', 'property' => 'belief', 'value_ref' => '',
            'value_text' => '她的世界改变了。', 'fact_category' => 'character_belief']];
        $this->expectExceptionMessage('EVENT_CHANGE_UNSUPPORTED');
        (new SubmissionValidator)->normalize(['events' => [$event]], '她的世界改变了。');
    }

    /** 单个事件的状态变化超过上限时本地拒绝：Claude 会剥离条数上限、DeepSeek 不执行结构约束。 */
    public function test_state_changes_per_event_are_capped_locally(): void
    {
        $event = $this->extraction()['events'][0];
        $change = ['entity_ref' => 'entity-1', 'property' => 'location', 'value_ref' => 'entity-2', 'value_text' => '', 'fact_category' => 'objective_confirmed'];
        $event['state_changes'] = array_fill(0, SubmissionContract::MAX_EVENT_STATE_CHANGES + 1, $change);
        $this->expectExceptionMessage('EVENT_CHANGES_TOO_MANY');
        (new SubmissionValidator)->normalize(['events' => [$event]], '林舟走进旧塔。');
    }

    /** 新地点在事件和补丁中内联定义，映射为同一提议，未批准时只停在批准门禁。 */
    public function test_inline_location_definition_is_resolved_without_implicit_approval(): void
    {
        $data = $this->extraction();
        unset($data['proposed_entities']);
        $location = ['type' => 'location', 'name' => '旧塔', 'aliases' => [], 'description' => '林舟进入的旧塔', 'core' => false, 'evidence_ids' => ['p1']];
        $data['events'][0]['target_refs'] = [$location];
        $data['patch'][0]['value_ref'] = $location;
        $validator = new SubmissionValidator;
        $normalized = $validator->normalize($data, '林舟走进旧塔。');
        $this->assertCount(1, $normalized['proposed_entities']);
        $this->assertSame(['new-1'], $normalized['events'][0]['target_refs']);
        $this->assertSame('new-1', $normalized['patch'][0]['value_ref']);
        $catalog = ['entity-1' => $this->catalog()['entity-1']];
        $this->assertSame('requires_approval', $validator->validate($normalized, $catalog, ['entities' => []])['verdict']);
        $this->assertSame('pass', $validator->validate($normalized, $catalog, ['entities' => []], ['new-1'])['verdict']);
    }

    /** 新协议拒绝没有内联定义的模型编号，不能自动补造人物。 */
    public function test_inline_protocol_rejects_undefined_new_reference(): void
    {
        $data = $this->extraction();
        unset($data['proposed_entities']);
        $data['events'][0]['actor_ref'] = 'new-1';
        $this->expectExceptionMessage('INLINE_REFERENCE_INVALID');
        (new SubmissionValidator)->normalize($data, '林舟走进旧塔。');
    }

    /** 模型在事件里只写了名称、在补丁中才给出完整定义时，名称按同一提议引用，不新增也不批准实体。 */
    public function test_bare_name_resolves_to_definition_given_later_in_output(): void
    {
        $data = $this->extraction();
        unset($data['proposed_entities']);
        $location = ['type' => 'location', 'name' => '旧塔', 'aliases' => [], 'description' => '林舟进入的旧塔', 'core' => false, 'evidence_ids' => ['p1']];
        $data['events'][0]['target_refs'] = [' 旧塔 '];
        $data['patch'][0]['value_ref'] = $location;
        $normalized = (new SubmissionValidator)->normalize($data, '林舟走进旧塔。');
        $this->assertCount(1, $normalized['proposed_entities']);
        $this->assertSame(['new-1'], $normalized['events'][0]['target_refs']);
        $this->assertSame('new-1', $normalized['patch'][0]['value_ref']);
    }

    /** 名称在整份输出中都没有完整定义时仍然拒绝，不能借名称引用躲避定义。 */
    public function test_bare_name_without_definition_is_rejected(): void
    {
        $data = $this->extraction();
        unset($data['proposed_entities']);
        $data['events'][0]['target_refs'] = ['旧塔', '旧塔'];
        $data['patch'][0]['value_ref'] = '守塔人';
        try {
            (new SubmissionValidator)->normalize($data, '林舟走进旧塔。');
            $this->fail('未定义的名称必须拒绝');
        } catch (SubmissionRejection $exception) {
            $this->assertSame('INLINE_REFERENCE_INVALID', $exception->getMessage());
            $this->assertStringContainsString('「旧塔」「守塔人」', $exception->detail);
            $this->assertStringContainsString('首次引用处写完整对象', $exception->detail);
        }
    }

    /** 评审顶层抄入输出格式类型时忽略该回显；其他多余字段仍拒绝。 */
    public function test_review_ignores_echoed_format_type_only(): void
    {
        $review = ['verdict' => 'pass', 'summary' => '隔离评审', 'evidence_ids' => ['p1'], 'findings' => []];
        $this->assertSame('pass', SubmissionContract::review(['review' => $review, 'type' => 'json_object'], '林舟走进旧塔。')['verdict']);
        $this->expectException(InvalidArgumentException::class);
        SubmissionContract::review(['review' => $review, 'note' => '多余'], '林舟走进旧塔。');
    }

    /** 补丁类错误翻成实体名称与类型，并按属性给出改法；不属于补丁编号的错误不加说明。 */
    public function test_patch_errors_are_explained_with_entity_names_and_types(): void
    {
        $catalog = ['entity-202' => ['name' => '沈禾', 'type' => 'character'], 'entity-216' => ['name' => '档案科同事', 'type' => 'character']];
        $extraction = ['proposed_entities' => [], 'patch' => [['entity_ref' => 'entity-202', 'property' => 'location', 'value_ref' => 'entity-216', 'value_text' => '', 'before_ref' => '', 'fact_category' => 'objective_confirmed', 'source_event_key' => 'event-13']]];
        $details = ChapterSubmissionService::errorDetails([['code' => 'PATCH_VALUE_INVALID', 'reference' => 'event-13:entity-202:location'], ['code' => 'UNKNOWN_ENTITY', 'reference' => 'entity-999']], $extraction, $catalog);

        $this->assertSame(['PATCH_VALUE_INVALID：event-13把entity-202「沈禾」（人物）的location设为entity-216「档案科同事」（人物），location只能指向地点实体；目的地不在实体目录中时，在该事件target_refs里给出完整的地点定义。'], $details);
    }

    /** 多处证据无效时一次全部列出；单处时提示与原来一致。 */
    public function test_all_evidence_problems_are_reported_together(): void
    {
        $body = implode("\n", array_map(fn (int $i): string => '第'.$i.'段。', range(1, 10)));
        $data = $this->extraction();
        $second = [...$data['events'][0], 'key' => 'event-2', 'narrative_order' => 2, 'evidence_ids' => ['p1', 'p1']];
        $data['events'][0]['evidence_ids'] = ['p1', 'p2', 'p3', 'p4', 'p5', 'p6', 'p7', 'p8', 'p9'];
        $data['events'][] = $second;
        try {
            (new SubmissionValidator)->normalize($data, $body);
            $this->fail('证据无效必须拒绝');
        } catch (SubmissionRejection $exception) {
            $this->assertSame('EVIDENCE_INVALID', $exception->getMessage());
            $this->assertStringStartsWith('共2处证据无效，须全部修正：', $exception->detail);
            $this->assertStringContainsString('event-1的evidence_ids引用了9个段落', $exception->detail);
            $this->assertStringContainsString('event-2的evidence_ids重复引用了同一段落', $exception->detail);
        }

        $review = ['review' => ['verdict' => 'needs_revision', 'summary' => '隔离评审', 'evidence_ids' => ['p11'], 'findings' => [
            ['kind' => 'continuity', 'severity' => 'blocking', 'reason' => '隔离问题', 'evidence_ids' => ['p1', 'p2', 'p3', 'p4', 'p5', 'p6', 'p7', 'p8', 'p9']]]]];
        try {
            SubmissionContract::review($review, $body);
            $this->fail('评审证据无效必须拒绝');
        } catch (SubmissionRejection $exception) {
            $this->assertStringContainsString('评审总体结论的evidence_ids引用了正文中不存在的段落p11', $exception->detail);
            $this->assertStringContainsString('第1条finding的evidence_ids引用了9个段落', $exception->detail);
        }
    }

    /** 漏写 p 的段号在正文里存在时写成目录 ID；不同写法落到同一段只保留一次。不存在的段号、完全相同的重复编号仍然拒绝。 */
    public function test_bare_paragraph_numbers_resolve_when_the_anchor_exists(): void
    {
        $body = implode("\n", array_map(fn (int $i): string => '第'.$i.'段正文。', range(1, 26)));
        $evidence = SubmissionContract::evidence(['p23', 'p24', '25', 26, ' P25 '], $body, 'event-7');
        $this->assertSame([23, 24, 25, 26], array_column($evidence, 'paragraph'));

        $ids = ['2'];
        $problems = [];
        $bound = SubmissionContract::collectEvidence($ids, "第一段。\n第二段。", 'event-7', $problems);
        $this->assertSame([], $problems);
        $this->assertSame(['p2'], $ids);
        $this->assertSame(2, $bound[0]['paragraph']);

        $data = $this->extraction();
        $data['events'][0]['evidence_ids'] = ['p1', '1', 'P1'];
        $data['foreshadows'] = [['foreshadow_id' => 3, 'action' => 'plant', 'evidence_ids' => ['1'], 'explanation' => '隔离伏笔说明']];
        $data['open_items'] = [['action' => 'open', 'item_id' => '', 'claim' => '隔离待核事项是否成立', 'evidence_ids' => [' 1 ']]];
        $normalized = (new SubmissionValidator)->normalize($data, '林舟走进旧塔。');
        $this->assertSame(['p1'], $normalized['events'][0]['evidence_ids']);
        $this->assertSame(['p1'], $normalized['foreshadows'][0]['evidence_ids']);
        $this->assertSame(['p1'], $normalized['open_items'][0]['evidence_ids']);

        $long = ['proposed_entities' => [], 'patch' => [], 'events' => [['key' => 'event-1', 'event_type' => SubmissionContract::EVENT_TYPES[0], 'narrative_order' => 1, 'actor_ref' => 'entity-1', 'target_refs' => [],
            'time_scope' => 'present', 'fact_category' => 'objective_confirmed', 'summary' => '长场景', 'evidence_ids' => array_map(strval(...), range(1, 11))]]];
        $trimmed = (new SubmissionValidator)->normalize($long, $body, [], true)['events'][0];
        $this->assertSame(['p1', 'p2', 'p3', 'p4', 'p8', 'p9', 'p10', 'p11'], $trimmed['evidence_ids']);
        $this->assertSame(11, $trimmed['evidence_trimmed_from']);

        $review = SubmissionContract::review(['review' => ['verdict' => 'pass', 'summary' => '隔离评审', 'evidence_ids' => [' 1 '], 'findings' => [
            ['kind' => 'continuity', 'severity' => 'advisory', 'reason' => '隔离意见', 'evidence_ids' => [2]]]]], "第一段。\n第二段。");
        $this->assertSame(['p1'], $review['evidence_ids']);
        $this->assertSame(['p2'], $review['findings'][0]['evidence_ids']);

        $missing = $this->extraction();
        $missing['events'][0]['evidence_ids'] = ['25'];
        try {
            (new SubmissionValidator)->normalize($missing, implode("\n", array_map(fn (int $i): string => '第'.$i.'段。', range(1, 10))));
            $this->fail('对不上的裸段号必须拒绝');
        } catch (SubmissionRejection $exception) {
            $this->assertSame('EVIDENCE_INVALID', $exception->getMessage());
            $this->assertStringContainsString('event-1的evidence_ids引用了正文中不存在的段落25（正文共10段）', $exception->detail);
        }
    }

    /** 事件超出上限时写明数量与改法。 */
    public function test_too_many_events_reports_count_and_remedy(): void
    {
        $data = $this->extraction();
        $event = $data['events'][0];
        $data['events'] = array_map(fn (int $i): array => [...$event, 'key' => 'event-'.$i, 'narrative_order' => $i], range(1, 41));
        try {
            (new SubmissionValidator)->normalize($data, '林舟走进旧塔。');
            $this->fail('超过40个事件必须拒绝');
        } catch (SubmissionRejection $exception) {
            $this->assertSame('EXTRACTION_INVALID', $exception->getMessage());
            $this->assertStringContainsString('events共41个，最多40个', $exception->detail);
        }
    }

    /** 事件字段无效时写明事件、字段与允许值，重跑反馈能据此修正。 */
    public function test_invalid_event_reports_field_and_allowed_values(): void
    {
        $data = $this->extraction();
        $data['events'][0]['event_type'] = 'inference';
        try {
            (new SubmissionValidator)->normalize($data, '林舟走进旧塔。');
            $this->fail('无效事件类型必须拒绝');
        } catch (SubmissionRejection $exception) {
            $this->assertSame('EVENT_INVALID', $exception->getMessage());
            $this->assertStringContainsString('event-1：event_type「inference」无效', $exception->detail);
            $this->assertStringContainsString('不是event_type', $exception->detail);
        }
    }

    /** 伏笔纠正：已埋设的伏笔又报埋设时改记为强化并通过门禁；未埋设、窗口已过或其他动作不变，没有上下文时原样返回。 */
    public function test_duplicate_plant_is_repaired_to_reinforce(): void
    {
        $validator = new SubmissionValidator;
        $context = fn (string $status, int $chapter): array => ['chapter_number' => $chapter, 'items' => [['id' => 52, 'status' => $status, 'plant_chapter' => 2, 'payoff_from' => 48, 'payoff_to' => 58, 'must_payoff' => false]]];
        $data = ['events' => [], 'foreshadows' => [['foreshadow_id' => 52, 'action' => 'plant', 'evidence' => [], 'explanation' => '卤方残页又被翻到']]];

        $repaired = SubmissionValidator::repairForeshadows($data, $context('planted', 3));
        $this->assertSame(['reinforce', 'plant'], [$repaired['foreshadows'][0]['action'], $repaired['foreshadows'][0]['repaired_from']]);
        $this->assertSame([], $validator->foreshadowErrors($repaired, $context('planted', 3)));
        $this->assertSame([['code' => 'FORESHADOW_TRANSITION_INVALID', 'reference' => 'foreshadow-52']], $validator->foreshadowErrors($data, $context('planted', 3)));
        $this->assertSame($data, SubmissionValidator::repairForeshadows($data, $context('planned', 2)));
        $this->assertSame($data, SubmissionValidator::repairForeshadows($data, $context('reinforced', 59)));
        $this->assertSame($data, SubmissionValidator::repairForeshadows($data, null));
    }

    /** 物主前后相同的归属补丁被丢掉，其余补丁不变；没有伏笔上下文时同样处理。 */
    public function test_noop_ownership_patch_is_dropped(): void
    {
        $noop = ['property' => 'item_owner', 'entity_ref' => 'entity-383', 'value_ref' => 'entity-374', 'before_ref' => 'entity-374', 'value_text' => '', 'source_event_key' => 'event-6'];
        $move = [...$noop, 'before_ref' => 'entity-375'];
        $data = SubmissionValidator::repairForeshadows(['events' => [], 'patch' => [$noop, $move]], null);
        $this->assertSame([$move], $data['patch']);
    }

    /** 晚埋：计划章没写到、之后补埋，冻结了纠正（late_plant）且还没到回收窗口时接受；没冻结或已进入回收窗口仍拦下。 */
    public function test_late_plant_is_accepted_before_payoff_window(): void
    {
        $validator = new SubmissionValidator;
        $context = fn (int $chapter, bool $late): array => ['chapter_number' => $chapter, 'late_plant' => $late, 'items' => [['id' => 56, 'status' => 'planned', 'plant_chapter' => 13, 'payoff_from' => 41, 'payoff_to' => 46, 'must_payoff' => false]]];
        $plant = ['foreshadows' => [['foreshadow_id' => 56, 'action' => 'plant']]];
        $this->assertSame([], $validator->foreshadowErrors($plant, $context(14, true)));
        $this->assertSame([['code' => 'FORESHADOW_TRANSITION_INVALID', 'reference' => 'foreshadow-56']], $validator->foreshadowErrors($plant, $context(14, false)));
        $this->assertSame([['code' => 'FORESHADOW_TRANSITION_INVALID', 'reference' => 'foreshadow-56']], $validator->foreshadowErrors($plant, $context(41, true)));
    }

    /** 回收窗口内尚未回收时仍可强化；窗口结束后不能强化，回收也不能早于窗口。 */
    public function test_reinforce_is_allowed_until_payoff_window_ends(): void
    {
        $validator = new SubmissionValidator;
        $context = fn (int $chapter): array => ['chapter_number' => $chapter, 'items' => [['id' => 13, 'status' => 'planted', 'plant_chapter' => 17, 'payoff_from' => 30, 'payoff_to' => 40, 'must_payoff' => false]]];
        $entry = fn (string $action): array => ['foreshadows' => [['foreshadow_id' => 13, 'action' => $action]]];

        $this->assertSame([], $validator->foreshadowErrors($entry('reinforce'), $context(25)));
        $this->assertSame([], $validator->foreshadowErrors($entry('reinforce'), $context(30)));
        $this->assertSame([], $validator->foreshadowErrors($entry('reinforce'), $context(40)));
        $this->assertSame([['code' => 'FORESHADOW_TRANSITION_INVALID', 'reference' => 'foreshadow-13']], $validator->foreshadowErrors($entry('reinforce'), $context(41)));
        $this->assertSame([['code' => 'FORESHADOW_WINDOW_VIOLATION', 'reference' => 'foreshadow-13']], $validator->foreshadowErrors($entry('payoff'), $context(29)));
        $this->assertSame([], $validator->foreshadowErrors($entry('payoff'), $context(30)));
    }

    /** 同名对象的不同定义不能静默覆盖或合并。 */
    public function test_inline_conflicting_definitions_are_rejected(): void
    {
        $data = $this->extraction();
        unset($data['proposed_entities']);
        $location = ['type' => 'location', 'name' => '旧塔', 'aliases' => [], 'description' => '旧塔', 'core' => false, 'evidence_ids' => ['p1']];
        $data['events'][0]['target_refs'] = [$location];
        $data['patch'][0]['value_ref'] = [...$location, 'description' => '另一个地点'];
        $this->expectExceptionMessage('INLINE_ENTITY_CONFLICT');
        (new SubmissionValidator)->normalize($data, '林舟走进旧塔。');
    }

    /** 人物到达地点的事件可重放位置，并保留可回查的原文区间。 */
    public function test_location_event_preserves_source_and_projects_location(): void
    {
        $body = '林舟走进旧塔。';
        $validator = new SubmissionValidator;
        $data = $validator->normalize($this->extraction(), $body);
        $result = $validator->validate($data, $this->catalog(), ['entities' => []]);
        $this->assertSame('pass', $result['verdict']);
        $this->assertSame('entity-2', $result['state']['entities']['entity-1']['location']['value_ref']);
        $evidence = $data['events'][0]['evidence'][0];
        $this->assertSame($body, mb_substr($body, $evidence['start'], $evidence['end'] - $evidence['start']));
    }

    /** 未定义人物、地点及不符前置位置均须返回明确阻塞码。 */
    #[DataProvider('invalidReferences')]
    public function test_invalid_reference_is_blocked(string $field, string $reference, string $code): void
    {
        $data = $this->extraction();
        if ($field === 'actor_ref') {
            $data['events'][0][$field] = $reference;
        } elseif ($field === 'target_refs') {
            $data['events'][0][$field] = [$reference];
        } else {
            $data['patch'][0][$field] = $reference;
        }
        $validator = new SubmissionValidator;
        $result = $validator->validate($validator->normalize($data, '林舟走进旧塔。'), $this->catalog(), ['entities' => []]);
        $this->assertSame('blocked', $result['verdict']);
        $this->assertContains($code, array_column($result['errors'], 'code'));
    }

    /** 分别覆盖事件引用、补丁目标和状态前置条件。
     * @return array<string, array{string, string, string}>
     */
    public static function invalidReferences(): array
    {
        return [
            '未知人物' => ['actor_ref', 'entity-99', 'UNKNOWN_ENTITY'],
            '未知地点' => ['target_refs', 'entity-99', 'UNKNOWN_ENTITY'],
            '未知状态实体' => ['entity_ref', 'entity-99', 'PATCH_SOURCE_INVALID'],
            '未知位置值' => ['value_ref', 'entity-99', 'PATCH_VALUE_INVALID'],
            '错误位置类型' => ['value_ref', 'entity-1', 'PATCH_VALUE_INVALID'],
            '前置位置不符' => ['before_ref', 'entity-2', 'PATCH_PRECONDITION_FAILED'],
        ];
    }

    /** 非字符串事实类别属于无效提取响应，不能泄漏为PHP类型错误。 */
    #[DataProvider('invalidCategories')]
    public function test_non_string_fact_category_is_rejected(mixed $category): void
    {
        $data = $this->extraction();
        $data['events'][0]['fact_category'] = $category;
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('EVENT_INVALID');
        (new SubmissionValidator)->normalize($data, '林舟走进旧塔。');
    }

    /** 覆盖JSON可表达的所有非字符串类别。
     * @return array<string, array{mixed}>
     */
    public static function invalidCategories(): array
    {
        return ['数组' => [[]], '空值' => [null], '整数' => [1], '浮点数' => [1.5], '布尔值' => [true]];
    }

    /** 不相邻证据段不能拼成正文不存在的连续信念；单段及相邻原文仍可通过。 */
    public function test_belief_requires_continuous_evidence_in_one_paragraph(): void
    {
        $body = "林舟相信旧塔安全。\n守卫立即否认。\n他觉得访客可靠。";
        $data = $this->extraction();
        $data['events'][0]['event_type'] = 'belief_change';
        $data['events'][0]['fact_category'] = 'character_belief';
        $data['events'][0]['evidence_ids'] = ['p1', 'p3'];
        $data['patch'][0] = ['entity_ref' => 'entity-1', 'property' => 'belief', 'value_ref' => '',
            'value_text' => "林舟相信旧塔安全。\n他觉得访客可靠。", 'before_ref' => '', 'fact_category' => 'character_belief', 'source_event_key' => 'event-1'];
        $validator = new SubmissionValidator;
        $data = $validator->normalize($data, $body);
        $result = $validator->validate($data, $this->catalog(), ['entities' => []]);
        $this->assertSame('blocked', $result['verdict']);
        $this->assertContains('FACT_CATEGORY_VIOLATION', array_column($result['errors'], 'code'));
        $data['patch'][0]['value_text'] = '他觉得访客可靠。';
        $this->assertSame('pass', $validator->validate($data, $this->catalog(), ['entities' => []])['verdict']);
        $data['events'][0]['evidence'] = SubmissionContract::evidence(['p1', 'p2', 'p3'], $body);
        $data['patch'][0]['value_text'] = $body;
        $this->assertSame('pass', $validator->validate($data, $this->catalog(), ['entities' => []])['verdict']);
    }

    /** 回忆与预测中的到达不能改写当前所在位置。 */
    #[DataProvider('nonPresentScopes')]
    public function test_non_present_event_cannot_change_current_location(string $scope): void
    {
        $data = $this->extraction();
        $data['events'][0]['time_scope'] = $scope;
        $validator = new SubmissionValidator;
        $result = $validator->validate($validator->normalize($data, '林舟走进旧塔。'), $this->catalog(), ['entities' => []]);
        $this->assertSame('blocked', $result['verdict']);
        $this->assertContains('PATCH_PRECONDITION_FAILED', array_column($result['errors'], 'code'));
    }

    /** 非当前时序分别验证。
     * @return list<array{string}>
     */
    public static function nonPresentScopes(): array
    {
        return [['memory'], ['prediction']];
    }

    /** 提取器只能选择正文实际存在的证据段。 */
    public function test_unknown_evidence_is_rejected(): void
    {
        $data = $this->extraction();
        $data['events'][0]['evidence_ids'] = ['p99'];
        $this->expectException(InvalidArgumentException::class);
        (new SubmissionValidator)->normalize($data, '林舟走进旧塔。');
    }

    /** 固定人物和地点目录，不把测试定义写入正式实体。
     * @return array<string, array{name: string, type: string, aliases: list<string>}>
     */
    private function catalog(): array
    {
        return ['entity-1' => ['name' => '林舟', 'type' => 'character', 'aliases' => []],
            'entity-2' => ['name' => '旧塔', 'type' => 'location', 'aliases' => []]];
    }

    /** 使用人物、地点、行动与状态补丁齐全的最小响应。
     * @return array<string, mixed>
     */
    private function extraction(): array
    {
        return ['proposed_entities' => [], 'events' => [['key' => 'event-1', 'event_type' => 'location_change',
            'narrative_order' => 1, 'actor_ref' => 'entity-1', 'target_refs' => ['entity-2'], 'time_scope' => 'present',
            'fact_category' => 'objective_confirmed', 'summary' => '林舟走进旧塔', 'evidence_ids' => ['p1']]],
            'patch' => [['entity_ref' => 'entity-1', 'property' => 'location', 'value_ref' => 'entity-2', 'value_text' => '',
                'before_ref' => '', 'fact_category' => 'objective_confirmed', 'source_event_key' => 'event-1']]];
    }
}
