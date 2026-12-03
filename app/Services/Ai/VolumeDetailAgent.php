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

/** 细卷纲 Agent：为一卷划分剧情单元，不写章纲或正文。 */
#[Strict]
#[MaxSteps(1)]
final class VolumeDetailAgent implements Agent, HasStructuredOutput
{
    use Promptable;

    /** 本卷粗卷纲与线索开关来自冻结计划。 */
    public function __construct(private TextRequestOptions $options) {}

    /** 程序固定指令，后接作者模板。 */
    public function instructions(): string
    {
        $detail = $this->options->volumeDetail;

        return MasterOutline::volumeDetailInstructions($detail['volume'], $detail['threads']).$this->options->templateInstructions
            .($this->options->socialOrder ? SocialOrder::planInstructions() : '');
    }

    /** 本卷单元结构。
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        $detail = $this->options->volumeDetail;

        return MasterOutline::volumeDetailSchema($schema, (int) $detail['volume']['start'], (int) $detail['volume']['end'], $detail['threads']);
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
