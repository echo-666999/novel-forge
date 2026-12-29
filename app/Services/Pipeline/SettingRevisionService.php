<?php

namespace App\Services\Pipeline;

use App\Enums\ProductionFailure;
use App\Jobs\ReviseSettingJob;
use App\Models\CostLog;
use App\Models\Novel;
use App\Models\SettingRevision;
use App\Models\User;
use App\Services\Ai\AiGenerationException;
use App\Services\Ai\AiTextGenerationService;
use App\Services\Ai\TextRequestOptions;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use JsonException;
use Throwable;

/** 筹备时按作者意见让 AI 修改设定：每轮一次请求，修改稿经作者采纳才写进审定中的设定，可以多轮。 */
final class SettingRevisionService
{
    /** 以 b02-setting- 开头，费用归入设定。 */
    public const VERSION = 'b02-setting-revision-v1';

    public const MAX_FEEDBACK = 2000;

    /** 运行超过这么久还没结束，说明后台进程已经不在。 */
    private const STALE_MINUTES = 8;

    /** 对照里补充的中文字段名。 */
    private const LABELS = ['social_order' => '社会秩序', 'era_norms' => '时代常理', 'institutions' => '机构与身份', 'who' => '是谁', 'can' => '管得了什么',
        'cannot' => '管不了什么', 'channel' => '施压渠道', 'language' => '口语', 'address' => '称谓', 'say' => '口语叫法', 'avoid' => '不用的叫法',
        'avoid_words' => '不用的词', 'money_measure' => '钱和度量', 'protagonist_advantages' => '主角优势', 'edge' => '优势', 'enables' => '有利选择', 'cost' => '代价'];

    public function __construct(private NovelPreparationService $preparations, private AiTextGenerationService $ai) {}

    /** 本书最近一轮。 */
    public function latest(Novel $novel): ?SettingRevision
    {
        $revision = SettingRevision::query()->where('novel_id', $novel->id)->latest('id')->first();
        if ($revision?->status === 'running' && $revision->started_at?->lt(now()->subMinutes(self::STALE_MINUTES))) {
            $this->interrupt($revision->id);
            $revision->refresh();
        }

        return $revision;
    }

    /** @return Collection<int, SettingRevision> */
    public function history(Novel $novel): Collection
    {
        return SettingRevision::query()->where('novel_id', $novel->id)->latest('id')->get(['id', 'status', 'feedback', 'parts', 'summary', 'error', 'created_at']);
    }

    /** 上一轮结果未知、作者还没为它确认过时，再发请求前要确认。 */
    public function resultUnknown(Novel $novel): bool
    {
        return SettingRevision::query()->where('novel_id', $novel->id)->where('status', '!=', 'cancelled')->latest('id')->first()?->outcome_unknown === true;
    }

    /** 冻结当前设定和意见，交给后台生成。返回队列是否确认收到。
     * @param  list<string>  $parts
     */
    public function start(Novel $novel, User $author, string $feedback, array $parts, bool $confirmUnknown = false): bool
    {
        $feedback = trim($feedback);
        if (preg_match('/(*UCP)\S/u', $feedback) !== 1 || mb_strlen($feedback) > self::MAX_FEEDBACK) {
            $this->reject('请写下修改意见，不超过'.self::MAX_FEEDBACK.'字。');
        }
        $parts = array_values(array_intersect(array_keys(NovelPreparationService::PARTS), $parts));
        if ($parts === []) {
            $this->reject('至少选一部分让 AI 修改。');
        }
        $revision = $this->preparations->withReview($novel, function (Novel $novel, array $review) use ($author, $feedback, $parts, $confirmUnknown): SettingRevision {
            $this->latest($novel);
            $this->preparations->assertNoOpenRevision($novel);
            if (! $confirmUnknown && $this->resultUnknown($novel)) {
                $this->reject('上一次修改请求的结果未知，可能已经计费。请先勾选「已核查未知调用」。');
            }
            $decisions = [];
            $unanswered = [];
            foreach ($this->preparations->questions($novel) as $index => $question) {
                $answer = $review['answers'][$index] ?? '';
                if (filled($answer)) {
                    $decisions[] = ['question' => $question['question'], 'answer' => $answer];
                } else {
                    $unanswered[] = $question['question'];
                }
            }
            $kept = array_map(fn (array $part): string => $part[0], array_diff_key(NovelPreparationService::PARTS, array_flip($parts)));

            return SettingRevision::query()->create(['novel_id' => $novel->id, 'user_id' => $author->id, 'status' => 'pending',
                'feedback' => $feedback, 'parts' => $parts, 'model' => StageModels::model($novel->generation_config, 'setting'),
                'base_setting' => SettingSchema::parse(PlanningJson::encode($review['setting'])),
                'input' => ['novel' => $novel->planningInput(), 'decisions' => $decisions, 'unanswered_questions' => $unanswered,
                    'kept_parts' => array_values($kept),
                    'adopted_feedback' => SettingRevision::query()->where('novel_id', $novel->id)->where('status', 'adopted')->orderBy('id')->pluck('feedback')->all()],
            ]);
        });
        try {
            Bus::dispatch(new ReviseSettingJob($revision->id));

            return true;
        } catch (Throwable $exception) {
            Log::warning('设定修改任务投递失败', ['revision_id' => $revision->id, 'error_category' => class_basename($exception)]);
            SettingRevision::query()->whereKey($revision->id)->where('status', 'pending')
                ->update(['status' => 'failed', 'error' => '后台队列没有收到任务，请求没有发出。', 'finished_at' => now()]);

            return false;
        }
    }

    /** 领取并执行一轮；同一轮只会发出一次请求。 */
    public function generate(int $id): void
    {
        if (SettingRevision::query()->whereKey($id)->where('status', 'pending')->update(['status' => 'running', 'started_at' => now()]) !== 1) {
            return;
        }
        $revision = SettingRevision::query()->findOrFail($id);
        $novel = Novel::query()->findOrFail($revision->novel_id);
        $base = $revision->base_setting;
        $fields = $this->fields($revision);
        $log = null;
        try {
            $prompt = '请按作者的修改意见修改设定，所有自然语言字段使用中文。输入 JSON：'.json_encode(['feedback' => $revision->feedback, ...$revision->input,
                'setting' => array_diff_key($base, ['open_questions' => true])], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $log = $this->ai->generate($prompt, 'real', $revision->model, $novel->id, promptVersion: self::VERSION, options: $this->options($novel, $revision, $fields));
            [$setting, $summary] = $this->parse($log->response_text, $base, $fields);
        } catch (AiGenerationException $exception) {
            $this->finish($id, ['status' => 'failed', 'error' => ProductionFailure::detailLabel($exception->getMessage()),
                'outcome_unknown' => $exception->status === 'unknown', 'cost_log_id' => $exception->costLogId]);

            return;
        } catch (InvalidArgumentException|ValidationException $exception) {
            $this->finish($id, $log === null
                ? ['status' => 'failed', 'error' => '请求没有发出：'.rtrim($exception->getMessage(), '。').'。']
                : ['status' => 'failed', 'error' => '模型返回的修改稿不符合设定要求（'.rtrim($exception->getMessage(), '。').'），这次费用已记录。', 'cost_log_id' => $log->id]);

            return;
        }
        $this->finish($id, ['status' => $this->diff($base, $setting)['identical'] ? 'unchanged' : 'ready', 'setting' => $setting, 'summary' => $summary, 'cost_log_id' => $log->id]);
    }

    /** 任务中断：已经拿到响应就照常解析，否则按是否发出过请求结算。 */
    public function interrupt(int $id): void
    {
        $revision = SettingRevision::query()->find($id);
        if ($revision === null || ! $revision->isGenerating()) {
            return;
        }
        if ($revision->status === 'pending') {
            SettingRevision::query()->whereKey($id)->where('status', 'pending')
                ->update(['status' => 'failed', 'error' => '后台任务在开始前中断，请求没有发出。', 'finished_at' => now()]);

            return;
        }
        $log = CostLog::query()->where('novel_id', $revision->novel_id)->where('prompt_version', self::VERSION)
            ->where('started_at', '>=', $revision->started_at)
            ->whereNotIn('id', SettingRevision::query()->where('novel_id', $revision->novel_id)->whereNotNull('cost_log_id')->select('cost_log_id'))->latest('id')->first();
        if ($log === null) {
            $this->finish($id, ['status' => 'failed', 'error' => '后台任务中断，请求没有发出。']);

            return;
        }
        if ($log->status === 'succeeded') {
            try {
                [$setting, $summary] = $this->parse($log->response_text, $revision->base_setting, $this->fields($revision));
                $this->finish($id, ['status' => $this->diff($revision->base_setting, $setting)['identical'] ? 'unchanged' : 'ready', 'setting' => $setting, 'summary' => $summary, 'cost_log_id' => $log->id]);
            } catch (InvalidArgumentException $exception) {
                $this->finish($id, ['status' => 'failed', 'error' => '模型返回的修改稿不符合设定要求（'.rtrim($exception->getMessage(), '。').'），这次费用已记录。', 'cost_log_id' => $log->id]);
            }

            return;
        }
        if ($log->status === 'failed') {
            $this->finish($id, ['status' => 'failed', 'error' => ProductionFailure::detailLabel($log->error_message) ?? '这次请求失败了。', 'cost_log_id' => $log->id]);

            return;
        }
        CostLog::query()->whereKey($log->id)->where('status', 'pending')
            ->update(['status' => 'unknown', 'error_category' => 'queue_interrupted', 'error_message' => '队列执行中断，供应商结果无法确认；未自动重发。', 'finished_at' => now()]);
        $this->finish($id, ['status' => 'failed', 'error' => '后台任务中断，这次请求的结果无法确认，没有自动重发。', 'outcome_unknown' => true, 'cost_log_id' => $log->id]);
    }

    /** 还在排队时可以取消，不会发出请求。 */
    public function cancel(Novel $novel, int $id): void
    {
        if (SettingRevision::query()->where('novel_id', $novel->id)->whereKey($id)->where('status', 'pending')->update(['status' => 'cancelled', 'finished_at' => now()]) !== 1) {
            $this->reject('修改稿已经开始生成，不能取消，请等它结束。');
        }
    }

    /** 采纳修改稿，写进审定中的设定。 */
    public function adopt(Novel $novel, int $id): void
    {
        $this->settle($novel, $id, 'ready', 'adopted', fn (SettingRevision $revision): array => $revision->setting);
    }

    public function discard(Novel $novel, int $id): void
    {
        $this->settle($novel, $id, 'ready', 'discarded');
    }

    /** 最近一次采纳、之后没有再改过设定时可以撤销。 */
    public function undoable(Novel $novel): ?SettingRevision
    {
        $revision = SettingRevision::query()->where('novel_id', $novel->id)->where('status', 'adopted')->latest('id')->first();

        return $revision !== null && $this->same($this->preparations->review($novel)['setting'], $revision->setting) ? $revision : null;
    }

    public function undo(Novel $novel, int $id): void
    {
        $this->settle($novel, $id, 'adopted', 'undone', fn (SettingRevision $revision): array => $revision->base_setting);
    }

    /** 生成进度，格式与筹备页其他进度相同。
     * @return array{state: string, headline: string, detail: string, started_at: ?int, limit: int, done: int, total: ?int}
     */
    public function progress(SettingRevision $revision): array
    {
        $running = $revision->status === 'running';

        return ['state' => 'running', 'headline' => $running ? 'AI 正在按你的意见修改设定' : '修改请求已排队，等待后台开始',
            'started_at' => $running ? $revision->started_at?->getTimestamp() : null, 'limit' => TextRequestOptions::EXTENDED_TIMEOUT_SECONDS, 'done' => 0, 'total' => null,
            'detail' => '最多等 '.intdiv(TextRequestOptions::EXTENDED_TIMEOUT_SECONDS, 60).' 分钟，写完就返回。可以离开这一页，之后在小说书架点「继续筹备」回来。'];
    }

    /** 按审定设定的分段对照。
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @return array<string, mixed>
     */
    public function diff(array $old, array $new): array
    {
        $sections = [];
        foreach (NovelPreparationService::PARTS as [$title, $fields]) {
            $pick = fn (array $setting): array => $this->readable(array_intersect_key($setting, array_flip($fields)));
            $changes = [];
            $unchanged = [];
            foreach (SettingVersionDiff::compare($pick($old), [], $pick($new), [])['sections'] as $section) {
                array_push($changes, ...$section['changes']);
                array_push($unchanged, ...$section['unchanged']);
            }
            $sections[] = ['title' => $title, 'changes' => $changes, 'unchanged' => $unchanged];
        }

        return FieldDiff::summarize($sections);
    }

    /** @param  (Closure(SettingRevision): array<string, mixed>)|null  $replacement */
    private function settle(Novel $novel, int $id, string $from, string $to, ?Closure $replacement = null): void
    {
        $this->preparations->withReview($novel, function (Novel $novel, array $review) use ($id, $from, $to, $replacement): void {
            DB::transaction(function () use ($novel, $review, $id, $from, $to, $replacement): void {
                if ($from === 'adopted') {
                    $this->preparations->assertNoOpenRevision($novel);
                }
                $revision = SettingRevision::query()->where('novel_id', $novel->id)->whereKey($id)->where('status', $from)->lockForUpdate()->first();
                if ($revision === null) {
                    $this->reject('这份修改稿已经处理过了，请刷新页面查看。');
                }
                if ($replacement !== null) {
                    if (! $this->same($review['setting'], $from === 'adopted' ? $revision->setting : $revision->base_setting)) {
                        $this->reject($from === 'adopted' ? '采纳之后设定又改过，不能撤销。' : '设定在生成修改稿之后变了，不能采纳。请放弃这份修改稿后重新生成。');
                    }
                    $this->preparations->replaceSetting($novel, $replacement($revision));
                }
                $revision->update(['status' => $to]);
            });
        });
    }

    /** @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private function same(array $a, array $b): bool
    {
        return PlanningJson::hash(SettingSchema::parse(PlanningJson::encode($a))) === PlanningJson::hash(SettingSchema::parse(PlanningJson::encode($b)));
    }

    /** @param  array<string, mixed>  $values */
    private function finish(int $id, array $values): void
    {
        $revision = (new SettingRevision)->forceFill([...$values, 'finished_at' => now()]);
        SettingRevision::query()->whereKey($id)->where('status', 'running')->update($revision->getAttributes());
    }

    /** @return list<string> */
    private function fields(SettingRevision $revision): array
    {
        $fields = array_merge(...array_map(fn (string $part): array => NovelPreparationService::PARTS[$part][1], $revision->parts));

        return array_values(array_intersect($fields, array_keys($revision->base_setting)));
    }

    /** 输出结构跟着当前设定走，作者后来改了题材也不会多出或丢掉字段。
     * @param  list<string>  $fields
     */
    private function options(Novel $novel, SettingRevision $revision, array $fields): TextRequestOptions
    {
        $base = $revision->base_setting;
        $profile = $revision->input['novel']['story_profile'] ?? null;
        $cards = array_filter($base['characters'], fn (array $character): bool => isset($character['tier'])) !== [];

        return TextRequestOptions::settingRevision((float) ($novel->generation_config['temperature'] ?? 0.7), $fields, [
            'norms' => max(SocialOrder::MAX_NORMS, count($base['social_order']['era_norms'] ?? [])),
            'institutions' => max(SocialOrder::MAX_INSTITUTIONS, count($base['social_order']['institutions'] ?? [])),
        ])->withCharacterCards($cards)
            ->withStoryFoundation(array_intersect(['opening_brief', 'protagonist_situation', 'goal_ladder'], array_keys($base)) !== [], StoryProfile::openingChecklist($profile))
            ->withProtagonistAdvantage(isset($base['protagonist_advantages']))
            ->withSocialOrder(SocialOrder::present($base), SocialOrder::reference($profile) !== null);
    }

    /** 只取允许修改的字段并回原设定，再按设定契约整体校验。
     * @param  array<string, mixed>  $base
     * @param  list<string>  $fields
     * @return array{0: array<string, mixed>, 1: string}
     */
    private function parse(string $text, array $base, array $fields): array
    {
        try {
            $data = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('不是完整有效的 JSON');
        }
        if (! is_array($data['setting'] ?? null)) {
            throw new InvalidArgumentException('缺少修改后的设定');
        }
        $changes = array_intersect_key($data['setting'], array_flip($fields));
        if (count($changes) !== count($fields)) {
            throw new InvalidArgumentException('缺少要修改的内容');
        }
        $setting = SettingSchema::parse(PlanningJson::encode([...$base, ...$changes]));
        $summary = is_string($data['summary'] ?? null) ? trim($data['summary']) : '';

        return [$setting, mb_substr($summary, 0, 2000)];
    }

    /** 把对照里原本显示英文的字段和取值换成中文。
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private function readable(array $value): array
    {
        $result = [];
        foreach ($value as $key => $item) {
            if ($key === 'tier' && is_string($item)) {
                $item = SettingSchema::TIERS[$item] ?? $item;
            }
            $result[self::LABELS[$key] ?? $key] = is_array($item) ? $this->readable($item) : $item;
        }

        return $result;
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['preparation' => $message]);
    }
}
