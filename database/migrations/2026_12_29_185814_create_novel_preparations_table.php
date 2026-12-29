<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 引导建书的筹备记录：有记录且尚未开书的小说处于「筹备中」，生成流程仍走原有服务。 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('novel_preparations', function (Blueprint $table): void {
            $table->comment('引导建书的筹备记录');
            $table->id()->comment('筹备记录编号');
            $table->foreignId('novel_id')->unique()->comment('筹备中的小说')->constrained('novels')->cascadeOnDelete();
            $table->foreignId('user_id')->comment('开始筹备的账号')->constrained('users')->cascadeOnDelete();
            $table->string('step', 32)->comment('作者当前所在步骤');
            $table->jsonb('draft')->comment('前段填写的内容，另起一份筹备时带回');
            $table->jsonb('review')->nullable()->comment('尚未锁定的回答、设定修改和开书选择');
            $table->timestampTz('launched_at')->nullable()->comment('确认开书的时间，为空表示筹备中');
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('novel_preparations');
    }
};
