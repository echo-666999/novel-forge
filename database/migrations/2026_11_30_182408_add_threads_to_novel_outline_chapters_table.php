<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 大纲章节的多线编排：主推线索、视角人物与短切镜头；旧章节为空，冻结的章计划保持不变。 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('novel_outline_chapters', function (Blueprint $table): void {
            $table->jsonb('threads')->nullable()->comment('多线编排：主推线索、视角人物与短切镜头');
        });
    }

    public function down(): void
    {
        Schema::table('novel_outline_chapters', function (Blueprint $table): void {
            $table->dropColumn('threads');
        });
    }
};
