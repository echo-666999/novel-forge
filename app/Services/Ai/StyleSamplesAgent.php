<?php

namespace App\Services\Ai;

use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;

/** 文风示范：一次写出三段短正文。不使用连通测试的 128 Token 上限。 */
#[MaxTokens(2048)]
#[MaxSteps(1)]
final class StyleSamplesAgent implements Agent
{
    use Promptable;

    /** 只约束段数和格式。文风要求在当次用户提示里。 */
    public function instructions(): string
    {
        return '你只写三段原创示范正文。每段一行，段与段之间空一行。每段60到120个汉字。不要编号、标题、解释，也不要在正文外加说明。';
    }
}
