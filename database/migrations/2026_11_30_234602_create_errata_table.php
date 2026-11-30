<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 勘误表：作者登记"第N章写了X，以后按Y算"。不改旧章，从生效章起作为作者约束注入以后的新运行。 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('errata', function (Blueprint $table): void {
            $table->comment('作者勘误表');
            $table->id();
            $table->foreignId('novel_id')->constrained()->cascadeOnDelete()->comment('小说');
            $table->unsignedInteger('source_chapter')->comment('写错的章节号');
            $table->text('written')->comment('旧章里写的内容');
            $table->text('correction')->comment('以后按什么算');
            $table->unsignedInteger('effective_from')->comment('从第几章起生效');
            $table->string('status', 16)->default('active')->comment('active 生效 / withdrawn 已撤回');
            $table->foreignId('created_by')->constrained('users')->comment('登记的作者');
            $table->timestampsTz();
            $table->index(['novel_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('errata');
    }
};
