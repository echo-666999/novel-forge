<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 正式正文是否被人改过。只记有或没有，不记次数，也不另存一版。 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chapter_versions', function (Blueprint $table): void {
            $table->boolean('manually_edited')->default(false)->comment('正式稿是否经过人工编辑');
        });
    }

    public function down(): void
    {
        Schema::table('chapter_versions', function (Blueprint $table): void {
            $table->dropColumn('manually_edited');
        });
    }
};
