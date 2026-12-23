<?php

namespace App\Jobs;

use App\Models\FormalRevisionChapter;
use App\Services\Ai\AiTextGenerationService;
use App\Services\Pipeline\FormalRevisionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use InvalidArgumentException;

/** 正式稿修订的单章单步：生成建议或事实核对，每个任务只发一次请求，失败不重发。 */
class FormalRevisionStepJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 330;

    /** 与长请求正文任务共用长超时连接与队列。 */
    public function __construct(public int $chapterId, public string $step)
    {
        $this->onConnection('redis_content_acceptance');
        $this->onQueue('content-acceptance');
        $this->afterCommit();
    }

    /** 只允许两种固定步骤。 */
    public function handle(FormalRevisionService $service, AiTextGenerationService $ai): void
    {
        try {
            match ($this->step) {
                'suggest' => $service->suggest($this->chapterId, $ai),
                'verify' => $service->verify($this->chapterId, $ai),
                default => throw new InvalidArgumentException('未知正式稿修订步骤'),
            };
        } catch (InvalidArgumentException $exception) {
            // 额度用尽等拒绝发生在占用请求之前，章节状态不会变；把原因写回本章，页面才能看见。
            FormalRevisionChapter::whereKey($this->chapterId)->update(['error' => $exception->getMessage()]);

            throw $exception;
        }
    }
}
