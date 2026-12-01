<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** 按卷滚动生成章节大纲：计划状态增加 volume_ready（已生成到下一卷）。只在主库调整检查约束。 */
return new class extends Migration
{
    public function up(): void
    {
        $this->constraint("'pending','running','paused','error','completed','volume_ready'");
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql' && DB::table('novel_outline_plans')->where('status', 'volume_ready')->exists()) {
            throw new RuntimeException('已有按卷滚动中的大纲计划，拒绝回滚状态约束');
        }
        $this->constraint("'pending','running','paused','error','completed'");
    }

    /** 重建计划状态检查约束，其余条件不变。 */
    private function constraint(string $statuses): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }
        $plans = DB::connection()->getQueryGrammar()->wrapTable('novel_outline_plans');
        DB::statement("ALTER TABLE {$plans} DROP CONSTRAINT IF EXISTS b03_plan_values_check");
        DB::statement("ALTER TABLE {$plans} ADD CONSTRAINT b03_plan_values_check CHECK (target_chapters > 0 AND next_chapter >= 1 AND next_chapter::bigint <= target_chapters::bigint + 1 AND status IN ({$statuses}))");
    }
};
