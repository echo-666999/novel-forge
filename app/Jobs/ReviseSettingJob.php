<?php

namespace App\Jobs;

use App\Services\Pipeline\SettingRevisionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/** 按作者意见生成一轮设定修改稿：一次请求，不自动重试。 */
class ReviseSettingJob implements ShouldQueue
{
    use Queueable;

    /** 自动重试关闭，避免重复计费。 */
    public int $tries = 1;

    /** 大于300秒的请求等待，小于长超时连接360秒的重新可见时间。 */
    public int $timeout = 330;

    public function __construct(public int $revisionId)
    {
        $this->onConnection('redis_content_acceptance');
        $this->onQueue('content-acceptance');
        $this->afterCommit();
    }

    public function handle(SettingRevisionService $revisions): void
    {
        $revisions->generate($this->revisionId);
    }

    public function failed(?Throwable $exception): void
    {
        app(SettingRevisionService::class)->interrupt($this->revisionId);
        Log::warning('设定修改任务中断', ['revision_id' => $this->revisionId, 'error_category' => $exception === null ? 'unknown' : class_basename($exception)]);
    }
}
