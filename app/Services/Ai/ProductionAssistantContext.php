<?php

namespace App\Services\Ai;

use App\Models\ChapterGenerationRun;
use App\Models\CostLog;
use App\Models\Novel;
use App\Models\NovelOutlinePlan;
use App\Models\NovelStage;
use App\Services\Pipeline\ForeshadowLedger;
use InvalidArgumentException;

/** 从当前后台地址收集一本小说的生产状态，不读取正文、提示词或密钥。 */
final class ProductionAssistantContext
{
    /** 路径末段对应的页面名称。 */
    private const PAGES = [
        'content' => '正文工作台',
        'outline' => '章纲',
        'master-outline' => '全书',
        'run' => '运行与恢复',
        'errata' => '勘误表',
        'formal-revisions' => '正式稿修订',
        'chapters' => '章节目录',
        'structure' => '卷与单元',
        'editor' => '人工编辑正文',
        'formal-editor' => '编辑正式正文',
        'costs' => '费用明细',
        'summaries' => '单元与卷摘要',
        'volume-reviews' => '卷复盘',
        'social-order' => '世界与社会秩序',
        'blueprints' => '设定版本',
        'reader' => '阅读器',
    ];

    /** 当前页名称、小说编号和给模型看的状态摘要。
     * @return array{page: string, novel_id: ?int, snapshot: string, headline: string}
     */
    public function capture(string $pageUrl): array
    {
        ['path' => $path, 'chapter' => $chapter] = $this->location($pageUrl);
        $page = $this->pageLabel($path, $chapter);
        $novel = $this->novel($path);
        if ($novel === null) {
            return ['page' => $page, 'novel_id' => null, 'snapshot' => '当前不在一本已有的小说里。', 'headline' => $page];
        }

        return [
            'page' => $page,
            'novel_id' => $novel->id,
            'snapshot' => $this->snapshot($novel, $chapter),
            'headline' => $page.' · '.$novel->title.' · '.$novel->status->label(),
        ];
    }

    /** 侧栏标题：当前页和这本书的状态。 */
    public function headline(string $pageUrl): string
    {
        $captured = $this->capture($pageUrl);

        return $captured['headline'] !== '' ? $captured['headline'] : '打开后会带上当前页面';
    }

    /** 只接受后台路径，以及正文页的章节号。
     * @return array{path: string, chapter: ?int}
     */
    private function location(string $pageUrl): array
    {
        $pageUrl = trim($pageUrl);
        $parts = parse_url($pageUrl);
        $path = is_array($parts) ? (string) ($parts['path'] ?? '') : '';
        if ($path === '' && $pageUrl !== '' && ! str_contains($pageUrl, '://')) {
            $path = explode('?', $pageUrl, 2)[0];
        }
        $path = '/'.ltrim($path, '/');
        if (! str_starts_with($path, '/admin') || strlen($path) > 300 || str_contains($path, '..')) {
            return ['path' => '', 'chapter' => null];
        }
        $path = rtrim($path, '/') ?: '/admin';
        $query = [];
        if (is_array($parts)) {
            parse_str((string) ($parts['query'] ?? ''), $query);
        }
        $chapter = isset($query['chapter']) && ctype_digit((string) $query['chapter']) ? (int) $query['chapter'] : null;

        return ['path' => $path, 'chapter' => $chapter !== null && $chapter >= 1 && $chapter <= 10000 ? $chapter : null];
    }

    /** 地址对应的中文页面名。 */
    private function pageLabel(string $path, ?int $chapter): string
    {
        if ($path === '') {
            return '未识别的页面';
        }
        if ($path === '/admin') {
            $name = '生产总览';
        } elseif (preg_match('#/admin/novels/\d+$#', $path) === 1) {
            $name = '概览';
        } else {
            $name = self::PAGES[basename($path)] ?? '当前后台页';
        }

        return $chapter === null ? $name : $name.'，第'.$chapter.'章';
    }

    /** 路径里的小说必须已经存在。 */
    private function novel(string $path): ?Novel
    {
        if (preg_match('#/admin/novels/(\d+)(?:/|$)#', $path, $matches) !== 1) {
            return null;
        }

        return Novel::query()->find((int) $matches[1]);
    }

    /** 最近的阶段、大纲、正文运行和异常调用。不包含正文和提示词。 */
    private function snapshot(Novel $novel, ?int $chapter): string
    {
        $latestStage = NovelStage::query()->where('novel_id', $novel->id)->latest('id')->first(['id', 'stage', 'status', 'error_message']);
        $failedStage = NovelStage::query()->where('novel_id', $novel->id)->where('status', 'failed')->latest('id')->first(['id', 'stage', 'status', 'error_message']);
        $plan = NovelOutlinePlan::query()->where('novel_id', $novel->id)->latest('id')->first(['status', 'stop_reason', 'next_chapter']);
        $run = $this->run($novel->id, $chapter);
        $cost = CostLog::query()->where('novel_id', $novel->id)->whereIn('status', ['failed', 'unknown', 'pending'])->latest('id')->first(['status', 'error_category', 'error_message', 'requested_model']);
        $control = collect($novel->run_control_history ?? [])->last();
        $lines = [
            '书：'.$novel->title.'（#'.$novel->id.'）',
            '状态：'.$novel->status->label(),
            '阶段：'.($novel->current_stage?->label() ?? '未开始'),
            '进度：'.$novel->chapters_done.'/'.$novel->chapters_total.' 章',
            '已请求暂停：'.($novel->pause_requested ? '是' : '否'),
            '最近控制：'.(is_array($control) ? $this->clip(($control['action'] ?? '').' '.$this->clip((string) ($control['reason'] ?? ''), 200), 240) : '无'),
            '最近阶段：'.$this->stageLine($latestStage),
        ];
        if ($failedStage !== null && $failedStage->id !== $latestStage?->id) {
            $lines[] = '最近失败阶段：'.$this->stageLine($failedStage);
        }
        $lines[] = '大纲计划：'.($plan === null ? '还没有' : $plan->status.'，下一章 '.$plan->next_chapter.'，原因 '.$this->clip($plan->stop_reason, 200));
        $lines[] = '正文运行：'.$this->runLine($run, $chapter);
        $lines[] = '伏笔核对：'.$this->foreshadowLine($novel);
        $lines[] = '最近异常调用：'.($cost === null ? '无' : $cost->status.'，模型 '.$cost->requested_model.'，'.$this->clip($cost->error_category, 80).'，'.$this->clip($cost->error_message, 400));

        return implode("\n", $lines);
    }

    /** 指定章优先；没有指定时取全书最近一次正文运行。 */
    private function run(int $novelId, ?int $chapter): ?ChapterGenerationRun
    {
        return ChapterGenerationRun::query()
            ->whereHas('chapter', fn ($query) => $query->where('novel_id', $novelId)->when($chapter !== null, fn ($query) => $query->where('number', $chapter)))
            ->with('chapter:id,novel_id,number')
            ->latest('id')
            ->first(['id', 'chapter_id', 'status', 'stop_reason', 'next_step']);
    }

    /** 阶段一行。 */
    private function stageLine(?NovelStage $stage): string
    {
        if ($stage === null) {
            return '无';
        }

        return $stage->stage->label().' / '.$stage->status->label().'。'.$this->clip($stage->error_message, 400);
    }

    /** 正文运行一行。 */
    private function runLine(?ChapterGenerationRun $run, ?int $chapter): string
    {
        if ($run === null) {
            return $chapter === null ? '无' : '第'.$chapter.'章还没有正文运行';
        }

        return '第'.($run->chapter->number ?? '?').'章，状态 '.$run->status.'，下一步 '.$this->clip($run->next_step, 80).'，原因 '.$this->clip($run->stop_reason, 200);
    }

    /** 下一章启动前要重放的前文伏笔证据；失败原因写进状态，不带正文。 */
    private function foreshadowLine(Novel $novel): string
    {
        if ($novel->chapters_done < 1) {
            return '还没有正式提交的章节';
        }
        try {
            app(ForeshadowLedger::class)->context($novel, $novel->chapters_done + 1);

            return '第'.($novel->chapters_done + 1).'章可以重放前文证据';
        } catch (InvalidArgumentException $exception) {
            return $this->clip($exception->getMessage(), 400);
        }
    }

    /** 截断空文本和过长说明。 */
    private function clip(?string $text, int $limit): string
    {
        $text = trim((string) $text);
        if ($text === '') {
            return '无';
        }

        return mb_strlen($text) > $limit ? mb_substr($text, 0, $limit).'…' : $text;
    }
}
