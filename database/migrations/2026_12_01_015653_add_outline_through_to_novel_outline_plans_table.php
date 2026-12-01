<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 按卷滚动生成章节大纲：本轮生成到第几章为止（当前卷加下一卷的末章）；旧计划为空，一次排满全书。 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('novel_outline_plans', function (Blueprint $table): void {
            $table->unsignedInteger('outline_through')->nullable()->comment('按卷滚动：本轮章节大纲生成到第几章');
        });
    }

    public function down(): void
    {
        Schema::table('novel_outline_plans', function (Blueprint $table): void {
            $table->dropColumn('outline_through');
        });
    }
};
