<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 主角优势改为本章会用到的列表。同一项后文还可以再用；旧的单次标记还没有写入过章节。 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('novel_outline_chapters', function (Blueprint $table): void {
            $table->dropColumn('advantage_spend');
        });
        Schema::table('novel_outline_chapters', function (Blueprint $table): void {
            $table->jsonb('advantage_uses')->nullable()->comment('本章会用到的主角优势原文；同一项后文还可以再用');
        });
    }

    public function down(): void
    {
        Schema::table('novel_outline_chapters', function (Blueprint $table): void {
            $table->dropColumn('advantage_uses');
        });
        Schema::table('novel_outline_chapters', function (Blueprint $table): void {
            $table->text('advantage_spend')->nullable()->comment('本章要用掉的主角优势，取设定卡片的原文');
        });
    }
};
