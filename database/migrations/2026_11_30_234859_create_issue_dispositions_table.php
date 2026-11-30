<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 问题清单处置：作者对某一正文版本上的问题标"忽略"或"接受（不改）"，之后不再预填进修订。 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('issue_dispositions', function (Blueprint $table): void {
            $table->comment('作者对章节问题的处置');
            $table->id();
            $table->foreignId('chapter_id')->constrained()->cascadeOnDelete()->comment('章节');
            $table->foreignId('version_id')->constrained('chapter_versions')->cascadeOnDelete()->comment('问题所在的正文版本');
            $table->char('issue_hash', 64)->comment('问题文字摘要');
            $table->text('issue')->comment('问题文字');
            $table->string('disposition', 16)->comment('ignored 忽略 / accepted 接受不改');
            $table->foreignId('user_id')->constrained()->comment('处置的作者');
            $table->timestampsTz();
            $table->unique(['version_id', 'issue_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('issue_dispositions');
    }
};
