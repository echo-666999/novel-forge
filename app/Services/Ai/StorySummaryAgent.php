<?php

namespace App\Services\Ai;

use App\Services\Pipeline\StorySummaries;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Attributes\Strict;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;

/** 摘要 Agent：按已提交正文的事件为一个单元或一卷写摘要，不改写剧情。 */
#[Strict]
#[MaxSteps(1)]
final class StorySummaryAgent implements Agent, HasStructuredOutput
{
    use Promptable;

    /** 范围与层级来自本次请求。 */
    public function __construct(private TextRequestOptions $options) {}

    /** 程序固定指令。 */
    public function instructions(): string
    {
        return StorySummaries::instructions($this->options->storySummary['scope']);
    }

    /** 摘要结构。
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return StorySummaries::schema($schema);
    }

    /** 冻结的输出上限。 */
    public function maxTokens(): int
    {
        return $this->options->maxOutputTokens;
    }

    /** 冻结的温度。 */
    public function temperature(): float
    {
        return $this->options->temperature;
    }
}
