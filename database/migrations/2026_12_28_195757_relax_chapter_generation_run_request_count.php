<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** 章节请求次数只记账。已领用次数可以超过创建时记下的数字。 */
return new class extends Migration
{
    /** 去掉“已领用不得超过请求上限”的数据库约束，其余运行字段约束保持不变。 */
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        $runs = DB::connection()->getQueryGrammar()->wrapTable('chapter_generation_runs');
        DB::statement("ALTER TABLE {$runs} DROP CONSTRAINT b04_run_values");
        DB::statement("ALTER TABLE {$runs} ADD CONSTRAINT b04_run_values CHECK (requests_used >= 0 AND retry_count >= 0 AND length_repair_count BETWEEN 0 AND 2 AND status IN ('pending','running','paused','error','completed') AND next_step IN ('fine','draft','check','revise','length_repair'))");
    }

    /** 已有运行的已领用次数若已超过记下的数字，不能恢复旧约束。 */
    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        if (DB::table('chapter_generation_runs')->whereColumn('requests_used', '>', 'request_limit')->exists()) {
            throw new RuntimeException('已有运行的已领用次数超过记下的数字，拒绝回滚');
        }
        $runs = DB::connection()->getQueryGrammar()->wrapTable('chapter_generation_runs');
        DB::statement("ALTER TABLE {$runs} DROP CONSTRAINT b04_run_values");
        DB::statement("ALTER TABLE {$runs} ADD CONSTRAINT b04_run_values CHECK (requests_used >= 0 AND request_limit >= requests_used AND retry_count >= 0 AND length_repair_count BETWEEN 0 AND 2 AND status IN ('pending','running','paused','error','completed') AND next_step IN ('fine','draft','check','revise','length_repair'))");
    }
};
