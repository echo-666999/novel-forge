<?php

namespace App\Models;

use Database\Factories\NovelPreparationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 引导建书的筹备记录；开书前小说处于「筹备中」。 */
#[Fillable(['novel_id', 'user_id', 'step', 'draft', 'review', 'launched_at'])]
class NovelPreparation extends Model
{
    /** @use HasFactory<NovelPreparationFactory> */
    use HasFactory;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['novel_id' => 'integer', 'user_id' => 'integer', 'draft' => 'array', 'review' => 'array', 'launched_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Novel, $this> */
    public function novel(): BelongsTo
    {
        return $this->belongsTo(Novel::class);
    }
}
