<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** 作者对社会秩序的修订版本：大纲生成后也能改，之后新开始的大纲批次和章节按最新版本写和检查；旧运行继续用原快照。 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_order_versions', function (Blueprint $table): void {
            $table->comment('社会秩序修订版本，旧运行继续使用原快照');
            $table->id()->comment('版本编号');
            $table->foreignId('novel_id')->comment('所属小说')->constrained('novels')->restrictOnDelete();
            $table->unsignedBigInteger('parent_id')->nullable()->comment('所修订的上一版本');
            $table->jsonb('social_order')->comment('时代常理、机构职权与时代用语');
            $table->string('content_hash', 64)->comment('内容稳定摘要');
            $table->text('reason')->comment('修订原因');
            $table->unsignedBigInteger('actor_id')->comment('作者账号');
            $table->timestampTz('created_at')->comment('版本建立时间');
            $table->index('novel_id');
        });
    }

    /** 保护已有作者修订历史。 */
    public function down(): void
    {
        if (DB::table('social_order_versions')->exists()) {
            throw new RuntimeException('已有社会秩序版本，拒绝删除');
        }
        Schema::dropIfExists('social_order_versions');
    }
};
