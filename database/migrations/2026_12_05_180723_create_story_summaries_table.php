<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 单元摘要与卷摘要：单元、卷写完后按已提交正文生成，供之后章节的前文上下文分层使用；可重算，每次重算新增一行，同一范围以最新一行为准。 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('story_summaries', function (Blueprint $table): void {
            $table->comment('单元摘要与卷摘要，可重算，同一范围以最新一行为准');
            $table->id()->comment('摘要编号');
            $table->foreignId('novel_id')->comment('所属小说')->constrained('novels')->restrictOnDelete();
            $table->string('scope', 16)->comment('unit 单元或 volume 卷');
            $table->unsignedInteger('start_chapter')->comment('起始章');
            $table->unsignedInteger('end_chapter')->comment('结束章');
            $table->string('title')->comment('单元或卷名');
            $table->text('summary')->comment('这段剧情的摘要');
            $table->text('ending_state')->comment('段末人物处境');
            $table->jsonb('carry_over')->comment('带到后文的未了事项');
            $table->string('source_hash', 64)->comment('所依据的正式提交（或单元摘要）的稳定摘要');
            $table->string('model', 128)->comment('生成所用模型');
            $table->unsignedBigInteger('cost_log_id')->nullable()->comment('模型请求记录');
            $table->unsignedBigInteger('actor_id')->nullable()->comment('手动重算的作者账号；自动生成为空');
            $table->timestampTz('created_at')->comment('生成时间');
            $table->index(['novel_id', 'scope', 'start_chapter']);
        });
    }

    /** 摘要可由正式正文重算，回滚时直接删除。 */
    public function down(): void
    {
        Schema::dropIfExists('story_summaries');
    }
};
