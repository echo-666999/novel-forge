<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 引导建书草稿：确认启动前保存各步填写内容和进度，建书成功后删除。 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('novel_drafts', function (Blueprint $table): void {
            $table->comment('引导建书草稿，建书成功后删除');
            $table->id()->comment('草稿编号');
            $table->foreignId('user_id')->comment('填写草稿的账号')->constrained('users')->cascadeOnDelete();
            $table->string('title')->nullable()->comment('草稿里的书名，便于在书架辨认');
            $table->string('step', 32)->comment('当前所在步骤');
            $table->jsonb('answers')->comment('各步填写的内容');
            $table->text('composed_premise')->nullable()->comment('最近一次按回答拼出的原始创意，用来判断作者是否手改过');
            $table->timestampsTz();
            $table->index(['user_id', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('novel_drafts');
    }
};
