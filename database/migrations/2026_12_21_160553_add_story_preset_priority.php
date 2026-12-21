<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 题材与文风的排序权重。已有项为 0，仍按编号排；调大后排到前面。 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('story_presets', function (Blueprint $table): void {
            $table->unsignedInteger('priority')->default(0)->comment('排序权重，越大越靠前');
        });
    }

    public function down(): void
    {
        Schema::table('story_presets', function (Blueprint $table): void {
            $table->dropColumn('priority');
        });
    }
};
