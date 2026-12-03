<?php

namespace App\Services\Ai;

use App\Services\Pipeline\MasterOutline;
use App\Services\Pipeline\SocialOrder;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Attributes\Strict;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;

/** 全书大纲 Agent：只规划总纲与分卷，不写章节细纲或正文。 */
#[Strict]
#[MaxSteps(1)]
final class MasterOutlineAgent implements Agent, HasStructuredOutput
{
    use Promptable;

    /** 全书章数与线索、伏笔开关来自冻结计划。 */
    public function __construct(private TextRequestOptions $options) {}

    /** 程序固定指令，后接作者模板。 */
    public function instructions(): string
    {
        $plan = $this->options->masterOutline;

        return MasterOutline::instructions($plan['total'], $plan['threads'], $plan['foreshadows'], $plan['units'] ?? false, $plan['coarse'] ?? false).$this->options->templateInstructions
            .($this->options->socialOrder ? SocialOrder::planInstructions() : '');
    }

    /** 总纲与分卷结构。
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        $plan = $this->options->masterOutline;

        return MasterOutline::schema($schema, $plan['total'], $plan['threads'], $plan['foreshadows'], $plan['units'] ?? false, $plan['coarse'] ?? false);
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
