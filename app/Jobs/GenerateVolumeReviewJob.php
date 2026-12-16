<?php

namespace App\Jobs;

use App\Models\Novel;
use App\Models\User;
use App\Services\Pipeline\PlanReview;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** 作者在卷复盘页生成一卷的调整建议：一次请求，不自动重试。 */
class GenerateVolumeReviewJob implements ShouldQueue
{
    use Queueable;

    /** 自动重试关闭，避免重复计费。 */
    public int $tries = 1;

    /** 一次复盘请求，长超时连接 330 秒。 */
    public int $timeout = 330;

    public function __construct(public int $novelId, public int $actorId, public int $volumeStart)
    {
        $this->onConnection('redis_content_acceptance');
        $this->onQueue('content-acceptance');
        $this->afterCommit();
    }

    /** 生成这一卷的复盘；失败留在页面上，可以再点。 */
    public function handle(PlanReview $reviews): void
    {
        $reviews->generate(Novel::findOrFail($this->novelId), $this->volumeStart, User::findOrFail($this->actorId));
    }
}
