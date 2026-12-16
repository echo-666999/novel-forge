<?php

namespace App\Models;

use Database\Factories\VolumePlanReviewFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 一卷写完后的复盘建议；确认后才改后续卷纲。 */
#[Fillable(['novel_id', 'volume_start', 'volume_end', 'title', 'status', 'differences', 'adjustments', 'source_hash', 'model', 'cost_log_id', 'actor_id', 'decision_reason'])]
class VolumePlanReview extends Model
{
    /** @use HasFactory<VolumePlanReviewFactory> */
    use HasFactory;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'novel_id' => 'integer', 'volume_start' => 'integer', 'volume_end' => 'integer',
            'differences' => 'array', 'adjustments' => 'array', 'cost_log_id' => 'integer', 'actor_id' => 'integer',
        ];
    }

    /** @return BelongsTo<Novel, $this> */
    public function novel(): BelongsTo
    {
        return $this->belongsTo(Novel::class);
    }
}
