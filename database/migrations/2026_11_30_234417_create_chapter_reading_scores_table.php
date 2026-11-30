<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 作者给章节正文打的阅读体验分，用来校准模型评分；同一作者对同一正文版本只保留最新一份。 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chapter_reading_scores', function (Blueprint $table): void {
            $table->comment('作者阅读体验评分');
            $table->id();
            $table->foreignId('chapter_id')->constrained()->cascadeOnDelete()->comment('章节');
            $table->foreignId('version_id')->constrained('chapter_versions')->cascadeOnDelete()->comment('评分时的正文版本');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete()->comment('打分的作者');
            $table->jsonb('scores')->comment('各维度1至5分');
            $table->text('note')->nullable()->comment('作者备注');
            $table->timestampsTz();
            $table->unique(['version_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chapter_reading_scores');
    }
};
