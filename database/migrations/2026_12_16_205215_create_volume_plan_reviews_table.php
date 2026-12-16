<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 卷复盘：一卷写完后对照粗卷纲给出后续各卷的调整建议；作者确认后另存分卷版本，驳回则不改规划。 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('volume_plan_reviews', function (Blueprint $table): void {
            $table->comment('卷复盘建议，作者确认后才改后续卷纲');
            $table->id()->comment('复盘编号');
            $table->foreignId('novel_id')->comment('所属小说')->constrained('novels')->restrictOnDelete();
            $table->unsignedInteger('volume_start')->comment('这一卷的起始章');
            $table->unsignedInteger('volume_end')->comment('这一卷的结束章');
            $table->string('title')->comment('卷名');
            $table->string('status', 16)->comment('proposed 待确认，accepted 已采纳，rejected 已驳回');
            $table->jsonb('differences')->comment('实际与粗卷纲的差别');
            $table->jsonb('adjustments')->comment('建议修改的后续卷');
            $table->string('source_hash', 64)->comment('生成时所依据的分卷版本和摘要');
            $table->string('model', 128)->comment('生成所用模型');
            $table->unsignedBigInteger('cost_log_id')->nullable()->comment('模型请求记录');
            $table->unsignedBigInteger('actor_id')->nullable()->comment('生成或确认的作者账号');
            $table->text('decision_reason')->nullable()->comment('采纳或驳回的原因');
            $table->timestampsTz();
            $table->index(['novel_id', 'volume_start', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('volume_plan_reviews');
    }
};
