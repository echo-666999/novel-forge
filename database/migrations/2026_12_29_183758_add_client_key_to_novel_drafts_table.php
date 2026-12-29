<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 每次打开的引导建书页有固定编号，同时到达的保存请求只会建一份草稿。 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('novel_drafts', function (Blueprint $table): void {
            $table->string('client_key', 36)->nullable()->unique()->comment('新建这份草稿的填写页编号');
        });
    }

    public function down(): void
    {
        Schema::table('novel_drafts', function (Blueprint $table): void {
            $table->dropUnique(['client_key']);
            $table->dropColumn('client_key');
        });
    }
};
