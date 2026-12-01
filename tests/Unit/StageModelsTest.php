<?php

namespace Tests\Unit;

use App\Services\Pipeline\StageModels;
use Tests\TestCase;

/** 按步骤选模型：读取顺序、旧正文模型兼容与写回。 */
class StageModelsTest extends TestCase
{
    /** 单独指定的模型优先，其次本次指定的模型、本书模型；旧书的 draft_model 视同正文模型。 */
    public function test_model_precedence_and_legacy_draft_model(): void
    {
        $config = ['model' => 'book', 'draft_model' => 'legacy', 'stage_models' => ['fine' => ' fine ', 'review' => '']];
        $this->assertSame(['fine' => 'fine', 'draft' => 'legacy'], StageModels::configured($config));
        $this->assertSame('fine', StageModels::model($config, 'fine', 'override'));
        $this->assertSame('legacy', StageModels::model($config, 'draft'));
        $this->assertSame('override', StageModels::model($config, 'review', 'override'));
        $this->assertSame('book', StageModels::model($config, 'outline'));
        $this->assertNull(StageModels::explicit($config, 'setting'));
        $this->assertSame('模型：book · 细纲：fine · 正文：legacy', StageModels::summary($config));
    }

    /** 写回时空值不保存、未知步骤丢掉，旧正文模型字段并入；全部为空时不留 stage_models。 */
    public function test_store_merges_and_clears(): void
    {
        $stored = StageModels::store(['model' => 'book', 'draft_model' => 'legacy'], ['draft' => 'new', 'outline' => '', 'unknown' => 'x']);
        $this->assertSame(['model' => 'book', 'stage_models' => ['draft' => 'new']], $stored);
        $this->assertSame(['model' => 'book'], StageModels::store($stored, ['draft' => null]));
    }
}
