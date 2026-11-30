<?php

namespace App\Models;

use Database\Factories\ChapterReadingScoreFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 作者给某一正文版本打的阅读体验分，与模型评分并列展示，用来校准。 */
#[Fillable(['chapter_id', 'version_id', 'user_id', 'scores', 'note'])]
class ChapterReadingScore extends Model
{
    /** @use HasFactory<ChapterReadingScoreFactory> */
    use HasFactory;

    /** 各维度分数。
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['scores' => 'array', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** 所属章节。
     * @return BelongsTo<Chapter, $this>
     */
    public function chapter(): BelongsTo
    {
        return $this->belongsTo(Chapter::class);
    }
}
