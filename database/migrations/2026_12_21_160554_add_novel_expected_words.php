<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 作者填写的总字数。只用来估算目标章数和展示，不进入设定、大纲和正文的生成输入。 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('novels', function (Blueprint $table): void {
            $table->unsignedInteger('expected_words')->nullable()->comment('作者填写的总字数，只用于估算章数，不进入生成输入');
        });
    }

    public function down(): void
    {
        Schema::table('novels', function (Blueprint $table): void {
            $table->dropColumn('expected_words');
        });
    }
};
