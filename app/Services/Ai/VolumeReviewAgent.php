<?php

namespace App\Services\Ai;

use App\Services\Pipeline\PlanReview;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Attributes\Strict;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;

/** 卷复盘 Agent：对照已写正文和粗卷纲，提议后续各卷的调整，不直接改规划。 */
#[Strict]
#[MaxSteps(1)]
final class VolumeReviewAgent implements Agent, HasStructuredOutput
{
    use Promptable;

    public function __construct(private TextRequestOptions $options) {}

    /** 程序固定指令。 */
    public function instructions(): string
    {
        return PlanReview::instructions();
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return PlanReview::schema($schema);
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
