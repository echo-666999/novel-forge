<?php

namespace App\Models;

use Database\Factories\StorySummaryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** 单元摘要或卷摘要；重算时新增一行，不覆盖旧摘要。 */
#[Fillable(['novel_id', 'scope', 'start_chapter', 'end_chapter', 'title', 'summary', 'ending_state', 'carry_over', 'source_hash', 'model', 'cost_log_id', 'actor_id', 'created_at'])]
class StorySummary extends Model
{
    /** @use HasFactory<StorySummaryFactory> */
    use HasFactory;

    /** 只记录生成时间。 */
    public $timestamps = false;

    /** 摘要生成后不修改；重算另起一行。 */
    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('摘要不可覆盖，请重算'));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['novel_id' => 'integer', 'start_chapter' => 'integer', 'end_chapter' => 'integer', 'carry_over' => 'array', 'cost_log_id' => 'integer', 'actor_id' => 'integer', 'created_at' => 'immutable_datetime'];
    }
}
