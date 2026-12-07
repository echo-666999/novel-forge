<?php

namespace App\Jobs;

use App\Models\Novel;
use App\Models\User;
use App\Services\Pipeline\StorySummaries;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** 作者在摘要页手动补齐或重算摘要：每份一次请求，不自动重试；失败的范围留在页面上可以再点。 */
class GenerateStorySummariesJob implements ShouldQueue
{
    use Queueable;

    /** 自动重试关闭，避免重复计费。 */
    public int $tries = 1;

    /** 最多三份摘要，每份180秒请求：长超时连接 330 秒。 */
    public int $timeout = 330;

    /** 载荷只含编号；$range 为空时补齐已写完章节缺的全部摘要（最多三份），否则只重算这一份。
     * @param  array{scope: string, start: int, end: int, title: string}|null  $range
     */
    public function __construct(public int $novelId, public int $actorId, public ?array $range = null)
    {
        $this->onConnection('redis_content_acceptance');
        $this->onQueue('content-acceptance');
        $this->afterCommit();
    }

    /** 逐份生成；单元失败时不再生成依赖它的卷摘要。 */
    public function handle(StorySummaries $service): void
    {
        $novel = Novel::findOrFail($this->novelId);
        $actor = User::findOrFail($this->actorId);
        $ranges = $this->range !== null ? [$this->range] : array_slice($service->due($novel, $novel->chapters_done + 1), 0, 3);
        foreach ($ranges as $range) {
            $service->generate($novel, $range, $actor);
        }
    }
}
