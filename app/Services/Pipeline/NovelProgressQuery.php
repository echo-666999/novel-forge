<?php

namespace App\Services\Pipeline;

use App\Enums\GenerationMode;
use App\Enums\ProductionFailure;
use App\Enums\Stage;
use App\Enums\StageStatus;
use App\Filament\Resources\Novels\NovelResource;
use App\Models\Chapter;
use App\Models\ChapterGenerationRun;
use App\Models\ChapterSubmissionRun;
use App\Models\CostLog;
use App\Models\Novel;
use App\Models\NovelOutlinePlan;
use App\Models\NovelStage;
use App\Models\ProductionRun;

/** 只读汇总一本书“在哪一步、为什么停、下一步做什么”，供工作台、列表与总览共用；不改变任何状态。 */
final class NovelProgressQuery
{
    /** 工作台步骤条的固定顺序。 */
    public const STEPS = ['idea' => '创意', 'setting' => '设定确认', 'outline' => '大纲', 'production' => '生产', 'acceptance' => '验收', 'export' => '导出'];

    /** 返回当前步骤、标题、说明、建议动作（页面动作名）或入口链接，以及是否有在途任务。
     * @return array{step: string, headline: string, detail: string, action: ?string, url: ?string, running: bool}
     */
    public function for(Novel $novel): array
    {
        $result = $this->resolve($novel);
        unset($result['manual']);

        return $result;
    }

    /** 按流程顺序判断当前所处步骤，不考虑执行次数。
     * @return array{step: string, headline: string, detail: string, action: ?string, url: ?string, running: bool}
     */
    private function resolve(Novel $novel): array
    {
        if ($novel->generation_mode === GenerationMode::Simulation) {
            return $this->result('idea', '模拟流程（仅用于自检，不生成正文）', '这本书使用模拟流程创建，不会调用模型。需要真实创作时请新建一本书。', running: in_array($novel->status->value, ['pending', 'running'], true));
        }
        if ($novel->isPreparing()) {
            return $this->preparing($novel);
        }
        $run = ProductionRun::activeFor($novel->id);
        if ($run !== null) {
            $step = in_array($run->step, ProductionRunService::PLANNING_STEPS, true) ? ($run->step === 'outline' ? 'outline' : 'setting') : 'production';
            $url = NovelResource::getUrl('run', ['record' => $novel]);
            if ($run->status === 'failed') {
                $failure = ProductionFailure::describe($run->error, $run->step);

                return $this->result($step, '需要你处理：'.$failure['label'], $failure['advice'], url: $url);
            }

            return $this->result($step, '正在自动生成：第'.($run->artifacts['chapter_number'] ?? $run->start_chapter).'章 · '.self::stepLabel($run->step),
                '授权范围第'.$run->start_chapter.'～'.$run->chapter_limit.'章。可以离开页面，回来时状态会自动刷新。', url: $url, running: true);
        }
        $setting = $novel->stages()->where('stage', Stage::Setting->value)->latest('id')->first();
        if ($setting === null || in_array($setting->status, [StageStatus::Pending, StageStatus::Running], true)) {
            return $this->result('setting', '正在生成设定', '模型正在根据你的创意生成设定候选，完成后会在这里提示你确认。', running: true);
        }
        if ($setting->status !== StageStatus::Completed) {
            return $this->result('setting', '设定生成失败', '可以在“运行与恢复”页面重跑设定，旧结果和费用会保留。', url: NovelResource::getUrl('run', ['record' => $novel]));
        }
        $plan = $novel->outlinePlans()->latest('id')->first();
        if ($plan === null) {
            return $novel->settingConfirmations()->exists()
                ? $this->result('outline', '可以生成大纲', '设定已确认。点击“生成大纲”，系统先生成全书总纲与分卷，再按卷生成章节大纲。', action: 'generateOutline')
                : $this->result('setting', '等你确认设定', '审阅模型生成的世界观、人物和待确认问题，修改后保存为确认版本。', action: 'confirmSetting', url: NovelResource::getUrl('blueprints', ['record' => $novel]));
        }
        if (in_array($plan->status, ['pending', 'running'], true)) {
            return $this->result('outline', '正在调用模型：'.$this->outlineRequest($novel, $plan), '请求已经提交，这一页会自动刷新，不必手动刷新。可以离开页面，回来时会看到结果或下一步。', url: NovelResource::getUrl('master', ['record' => $novel]), running: true);
        }
        if ($plan->status === 'paused' && $plan->stop_reason === 'master_ready') {
            return $this->result('outline', '全书大纲与分卷已生成', '下一步：到“卷与单元”页审阅或修改分卷，然后点“继续大纲”。继续后会先为第一卷划分单元，再按单元生成章节大纲。', action: 'continueOutline');
        }
        if (! in_array($plan->status, NovelOutlinePlan::USABLE, true)) {
            return $this->stoppedOutline($novel, $plan);
        }
        $pending = Chapter::where('novel_id', $novel->id)->where('number', '>', $novel->chapters_done)->orderBy('number')->first();
        if ($pending !== null) {
            return $this->chapterInProgress($novel, $pending);
        }
        // 按卷滚动：下一章已进入已生成章节的最后一卷，先生成下一卷的章节大纲。
        if (app(OutlineGenerationService::class)->needsNextVolume($plan, $novel->chapters_done + 1)) {
            $segment = MasterOutline::segmentName($plan->config);

            return $this->result('outline', '需要生成下一'.$segment.'的章节大纲', '章节大纲已生成到第'.($plan->next_chapter - 1).'章。点“生成下一'.$segment.'章节大纲”，再继续写正文。', action: 'extendVolume');
        }
        if ($novel->chapters_done === 0) {
            return $this->result('production', '可以开始写作', '大纲已完成。点击“生成第1章”生成首章候选。', action: 'generateFirstChapter');
        }
        if ($novel->chapters_done < $novel->target_chapters) {
            return $this->result('production', '已正式提交'.$novel->chapters_done.'/'.$novel->target_chapters.'章，可以继续写', '点击“生成第'.($novel->chapters_done + 1).'章”逐章写，或点击“继续自动生成”授权后续章节。', action: 'extendProduction');
        }

        return $this->result('acceptance', '全书'.$novel->target_chapters.'章已正式提交', '可以在“成品验收”逐章评分，在“导出中心”导出正文。', url: NovelResource::getUrl('acceptance', ['record' => $novel]));
    }

    /** 筹备中的书：推进都回到筹备页。
     * @return array{step: string, headline: string, detail: string, action: ?string, url: ?string, running: bool}
     */
    private function preparing(Novel $novel): array
    {
        $service = app(NovelPreparationService::class);
        $step = $service->currentStep($novel);
        $progress = $service->progress($novel);
        $bar = match ($step) {
            'master', 'chapters' => 'outline', 'launch' => 'production', default => 'setting',
        };
        $url = NovelResource::getUrl('prepare', ['record' => $novel]);
        if ($bar === 'setting' && $progress['state'] === 'done') {
            $revisions = app(SettingRevisionService::class);
            $revision = $revisions->latest($novel);
            if ($revision?->isGenerating()) {
                $progress = $revisions->progress($revision);
            } elseif ($revision?->status === 'ready') {
                return $this->result($bar, '筹备中：AI 修改稿等你处理', '点「继续筹备」查看修改内容，决定采纳还是放弃。', 'resumePreparation', $url);
            }
        }

        return match ($progress['state']) {
            'running' => $this->result($bar, $progress['headline'], '生成在后台进行，可以离开页面。点「继续筹备」查看进度。', 'resumePreparation', $url, running: true),
            'stopped' => $this->result($bar, $progress['headline'], '生成停下了。点「继续筹备」查看原因并重试。', 'resumePreparation', $url),
            default => $this->result($bar, '筹备中：'.NovelPreparationService::STEPS[$step], '这本书还在筹备，确认开书后才开始写正文。点「继续筹备」接着做。', 'resumePreparation', $url),
        };
    }

    /** 尚未正式提交的章节：按正文运行与提交准备的状态给出下一步；正文工作台的一行结论复用此规则。
     * @return array{step: string, headline: string, detail: string, action: ?string, url: ?string, running: bool}
     */
    public function forChapter(Novel $novel, Chapter $chapter): array
    {
        $run = ProductionRun::coveringChapter($novel->id, $chapter->number, true);
        if ($run !== null && $run->status === 'failed') {
            $failure = ProductionFailure::describe($run->error, $run->step);

            return $this->result('production', '需要你处理：'.$failure['label'], $failure['advice'], url: NovelResource::getUrl('run', ['record' => $novel]));
        }

        return $this->chapterInProgress($novel, $chapter);
    }

    /** 按正文运行与提交准备的状态给出下一步。
     * @return array{step: string, headline: string, detail: string, action: ?string, url: ?string, running: bool}
     */
    private function chapterInProgress(Novel $novel, Chapter $chapter): array
    {
        $url = NovelResource::getUrl('content', ['record' => $novel, 'chapter' => $chapter->number]);
        $title = '第'.$chapter->number.'章';
        $body = ChapterGenerationRun::where('chapter_id', $chapter->id)->latest('id')->first();
        $submission = $chapter->current_candidate_version_id === null ? null : ChapterSubmissionRun::where('version_id', $chapter->current_candidate_version_id)->latest('id')->first();
        if ($submission !== null) {
            return match ($submission->status) {
                'pending', 'running' => $this->result('production', $title.'：正在评审与提取事件', isset($submission->config['auto_commit']) ? '评审通过且没有新实体时会自动正式提交，否则会提示你处理。' : '完成后会提示你批准提交。', url: $url, running: true),
                'awaiting_approval' => $this->result('production', $title.'：等你批准新实体并正式提交', '在正文工作台的“提交”区核对新实体后提交。', url: $url, manual: true),
                'ready' => $this->result('production', $title.'：可以正式提交', '在正文工作台点击“正式提交当前章”。', url: $url, manual: true),
                default => $this->result('production', $title.'：评审或提取未通过', (ProductionFailure::detailLabel($submission->stop_reason) ?? '').'。可在正文工作台查看评审意见并定点修订或重跑。', url: $url),
            };
        }
        if ($body === null || in_array($body->status, ['pending', 'running'], true)) {
            return $this->result('production', $title.'：正在生成正文', '正文、推进检查依次进行，完成后会提示你核对。', url: $url, running: true);
        }
        if ($body->stop_reason === 'awaiting_review') {
            return $this->result('production', $title.'：等你核对全文', '阅读候选正文，在正文工作台记录全文核对结论。', url: $url, manual: true);
        }
        if ($body->stop_reason === 'b04_accepted') {
            return $this->result('production', $title.'：可以一键正式提交', '在正文工作台点击“一键正式提交”，系统会做一次评审和一次事件提取，评审通过后自动正式提交。', url: $url);
        }

        return $this->result('production', $title.'：正文生成停止', $this->stoppedChapterDetail($body), url: $url);
    }

    /** 正文停住时的说明：结构或篇幅无效时带上最近一次具体校验原因，其余停止原因保持原说明。 */
    public function stoppedChapterDetail(ChapterGenerationRun $run): string
    {
        $detail = ProductionFailure::detailLabel($run->stop_reason) ?? '';
        if ($run->stop_reason === 'retry_limit') {
            $detail = app(ContentExecutionService::class)->retryLimitDetail($run);
        }
        if (in_array($run->stop_reason, ['invalid_schema', 'length_invalid'], true)) {
            $reason = $this->contentValidationError($run);
            if (is_string($reason) && $reason !== '' && ! str_contains($detail, $reason)) {
                $detail .= '。'.$reason;
            }
        }

        if ($run->next_step === 'check' && $run->stop_reason === 'invalid_schema') {
            return $detail.'。可在正文工作台采用已保存的检查，或只重新推进检查。';
        }

        return $detail.'。可到正文工作台，按页面右上角当前显示的按钮处理。';
    }

    /** 本运行最近一次失败请求的具体校验原因；笼统的字段错误会对照已保存的返回补上字段名。 */
    public function contentValidationError(ChapterGenerationRun $run): ?string
    {
        $stage = NovelStage::query()->where('input->run_id', $run->id)->where('status', StageStatus::Failed)
            ->whereNotNull('output->data->validation_error')->orderByDesc('id')->first();
        $error = data_get($stage?->output, 'data.validation_error');
        if ($stage === null || ! is_string($error) || ! filled(trim($error))) {
            return null;
        }
        $step = data_get($stage->input, 'step');
        $payload = CostLog::query()->find(data_get($stage->output, 'data.cost_log_id'))?->structured_output;

        return ContentSchema::describeStoredFields(trim($error), is_string($step) ? $step : null, $payload);
    }

    /** 大纲停住时写出停在哪一步、模型原话，以及继续时会重做的那一次请求。
     * @return array{step: string, headline: string, detail: string, action: ?string, url: ?string, running: bool}
     */
    public function stoppedOutline(Novel $novel, NovelOutlinePlan $plan): array
    {
        $stage = $this->latestOutlineStage($novel, $plan);
        $what = $stage === null ? $this->outlineRequest($novel, $plan) : $this->stageRequest($stage);
        $unknown = data_get($stage?->output, 'data.outcome') === 'unknown';
        $headline = match ($plan->stop_reason) {
            'batch_failed' => $what.'：'.($unknown ? '没有得到模型响应' : '没有通过'),
            'budget_exhausted' => $what.'：预算不足，请求没有发出',
            'execution_limit' => '大纲停在第'.$plan->next_chapter.'章前，可以继续',
            'user_paused' => '大纲已暂停，下一批从第'.$plan->next_chapter.'章起',
            'queue_interrupted' => '大纲任务中断，先核查费用',
            'dispatch_unconfirmed' => '大纲投递没有确认，请先核查后再继续',
            default => '大纲已暂停：'.(ProductionFailure::detailLabel($plan->stop_reason) ?? $plan->statusLabel()),
        };
        $detail = match ($plan->stop_reason) {
            'batch_failed' => trim((string) ($stage?->error_message ?? '本批失败，前面成功的部分已保留。'))
                .' 点“继续大纲”只会重做「'.$what.'」，已完成的全书大纲和章纲不会重跑。'
                .($unknown ? '上一次没有返回结果，可能已经计费，弹窗里要勾选“已核查未知调用”。' : ''),
            'budget_exhausted' => '补足预算或登记单价后，点“继续大纲”再发这一次。已完成的部分会保留。',
            'execution_limit' => '点“继续大纲”从断点接着生成。已完成的部分会保留。',
            'user_paused' => '点“继续大纲”从断点接着生成。已完成的批次不会重跑。',
            'queue_interrupted' => '任务中断时结果未知。先看费用记录，再点“继续大纲”并勾选“已核查未知调用”。',
            'dispatch_unconfirmed' => '队列可能没有收到任务，也可能已经在跑。先看全书页的请求记录，确认没有进行中的请求后再点“继续大纲”。',
            default => '点“继续大纲”从断点继续，已完成的批次不会重跑。',
        };

        return $this->result('outline', $headline, $detail, action: 'continueOutline');
    }

    /** 正在发出或即将发出的那一次大纲请求。阶段还没领用时按计划下一步推断。 */
    public function outlineRequest(Novel $novel, NovelOutlinePlan $plan): string
    {
        $stage = $this->latestOutlineStage($novel, $plan);
        if ($stage !== null && $stage->status === StageStatus::Running) {
            return $this->stageRequest($stage);
        }
        if (MasterOutline::frozen($plan->config) && $plan->roadmap === null) {
            return '生成全书大纲与分卷';
        }
        if (MasterOutline::detail($plan->config) && $plan->roadmap !== null) {
            $volume = app(StoryStructure::class)->volumeAt($novel, $plan->next_chapter);
            $done = $volume !== null && $novel->stages()->where('stage', Stage::Outline->value)->where('status', StageStatus::Completed->value)
                ->where('input->outline_plan_id', $plan->id)->where('input->mode', 'volume_detail')->where('input->range->start', (int) $volume['start'])->exists();
            if ($volume !== null && ! $done) {
                return $this->volumeDetailRequest($volume);
            }
        }
        $start = $plan->next_chapter;
        $end = min($start + ($start === 1 ? (int) ($plan->config['first_batch_size'] ?? 10) : 10) - 1, $plan->target_chapters);
        $volume = MasterOutline::frozen($plan->config) ? app(StoryStructure::class)->volumeAt($novel, $start) : null;
        if ($volume !== null) {
            $end = min($end, (int) $volume['end'], $plan->outline_through ?? $plan->target_chapters);
            if (MasterOutline::units($plan->config) && ($unit = app(StoryStructure::class)->unitAt($novel, $start)) !== null) {
                $end = min($end, (int) $unit['end']);
            }
        }

        return '生成第'.$start.'至'.$end.'章章纲';
    }

    /** 已经领用的那一次请求，用阶段上冻结的范围，不按后来的进度重算。 */
    private function stageRequest(NovelStage $stage): string
    {
        $start = (int) data_get($stage->input, 'range.start');
        $end = (int) data_get($stage->input, 'range.end');
        if (data_get($stage->input, 'mode') === 'master' || ($start === 0 && $end === 0)) {
            return '生成全书大纲与分卷';
        }
        if (data_get($stage->input, 'mode') === 'volume_detail') {
            return $this->volumeDetailRequest(['start' => $start, 'end' => $end, 'title' => data_get($stage->input, 'volume_detail.volume.title')]);
        }

        return '生成第'.$start.'至'.$end.'章章纲';
    }

    /** 细卷纲请求的一句说明。
     * @param  array<string, mixed>  $volume
     */
    private function volumeDetailRequest(array $volume): string
    {
        $title = trim((string) ($volume['title'] ?? ''));

        return '为第'.$volume['start'].'至'.$volume['end'].'章'.($title === '' ? '' : '「'.$title.'」').'划分单元';
    }

    /** 本计划最近一次大纲阶段。 */
    private function latestOutlineStage(Novel $novel, NovelOutlinePlan $plan): ?NovelStage
    {
        return $novel->stages()->where('stage', Stage::Outline->value)->where('input->outline_plan_id', $plan->id)->latest('id')->first();
    }

    /** 步骤条文字：已完成 ✓、当前 ●、未开始 ○，不只依靠颜色区分。 */
    public function stepBar(string $current): string
    {
        $passed = true;
        $parts = [];
        foreach (self::STEPS as $key => $label) {
            if ($key === $current) {
                $parts[] = '● '.$label;
                $passed = false;
            } else {
                $parts[] = ($passed ? '✓ ' : '○ ').$label;
            }
        }

        return implode('　→　', $parts);
    }

    /** 生产运行步骤的中文名称。 */
    public static function stepLabel(?string $step): string
    {
        return match ($step) {
            'setting' => '生成设定', 'decision' => '设定决策', 'outline' => '生成大纲', 'content' => '正文生成与检查',
            'submission' => '评审与事件提取', 'commit' => '正式提交', 'completed' => '已完成', default => $step ?? '无',
        };
    }

    /** 统一结果结构。
     * @return array{step: string, headline: string, detail: string, action: ?string, url: ?string, running: bool}
     */
    private function result(string $step, string $headline, string $detail, ?string $action = null, ?string $url = null, bool $running = false, bool $manual = false): array
    {
        return compact('step', 'headline', 'detail', 'action', 'url', 'running', 'manual');
    }
}
