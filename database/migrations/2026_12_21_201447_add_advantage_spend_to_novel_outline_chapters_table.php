<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 大纲章节安排的主角优势：取设定卡片的原文；旧章节为空，已冻结的章计划不补这个字段。 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('novel_outline_chapters', function (Blueprint $table): void {
            $table->text('advantage_spend')->nullable()->comment('本章要用掉的主角优势，取设定卡片的原文');
        });
    }

    public function down(): void
    {
        Schema::table('novel_outline_chapters', function (Blueprint $table): void {
            $table->dropColumn('advantage_spend');
        });
    }
};
