<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 筹备时按作者意见让 AI 修改设定的每一轮记录。 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('setting_revisions', function (Blueprint $table): void {
            $table->comment('按作者意见生成的设定修改稿');
            $table->id()->comment('修改稿编号');
            $table->foreignId('novel_id')->comment('所属小说')->constrained('novels')->cascadeOnDelete();
            $table->foreignId('user_id')->comment('提出意见的账号')->constrained('users')->cascadeOnDelete();
            $table->string('status', 16)->comment('pending、running、ready、adopted、discarded、undone、unchanged、failed、cancelled');
            $table->text('feedback')->comment('作者的修改意见');
            $table->jsonb('parts')->comment('允许修改的设定分段');
            $table->string('model', 128)->comment('本轮使用的模型');
            $table->jsonb('input')->comment('发起时冻结的作者资料、回答和已采纳的意见');
            $table->jsonb('base_setting')->comment('修改前的设定');
            $table->jsonb('setting')->nullable()->comment('修改后的完整设定');
            $table->text('summary')->nullable()->comment('模型对这次修改的说明');
            $table->text('error')->nullable()->comment('没有得到修改稿的原因');
            $table->boolean('outcome_unknown')->default(false)->comment('这次请求的结果是否未知');
            $table->foreignId('cost_log_id')->nullable()->comment('请求费用')->constrained('cost_logs')->nullOnDelete();
            $table->timestampTz('started_at')->nullable()->comment('开始请求的时间');
            $table->timestampTz('finished_at')->nullable()->comment('请求结束的时间');
            $table->timestampsTz();
            $table->index(['novel_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('setting_revisions');
    }
};
