<?php

namespace App\Models;

use App\Models\Concerns\PreservesJsonFloats;
use Database\Factories\NovelOutlineChapterFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** 整批通过契约后接纳的章节规划；不会创建正式正文或事件。 */
#[Fillable(['outline_plan_id', 'source_stage_id', 'chapter_number', 'title', 'summary', 'objective', 'conflict', 'hook', 'progression_points', 'rhythm', 'threads', 'advantage_uses'])]
class NovelOutlineChapter extends Model
{
    /** @use HasFactory<NovelOutlineChapterFactory> */
    use HasFactory;

    use PreservesJsonFloats;

    public $timestamps = false;

    /** 成功章节不原地修改或删除，后续修订应创建独立计划版本。 */
    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('已接纳的大纲章节不可覆盖'));
        static::deleting(fn () => throw new LogicException('已接纳的大纲章节不可删除'));
    }

    /** 保留章序与推进点结构。
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['chapter_number' => 'integer', 'progression_points' => 'array', 'rhythm' => 'array', 'threads' => 'array', 'advantage_uses' => 'array'];
    }

    /** 没有爽点节奏、多线编排或主角优势的旧章节不输出这些字段，已冻结的章计划与重建结果保持一致。
     * @return array<string, mixed>
     */
    public function attributesToArray(): array
    {
        $attributes = parent::attributesToArray();
        // 没有多线编排的章节同样不输出该字段。
        foreach (['rhythm', 'threads', 'advantage_uses'] as $field) {
            if (($attributes[$field] ?? null) === null) {
                unset($attributes[$field]);
            }
        }
        // 本章没有用到优势时不输出空列表，已冻结的章计划与没有该字段时一致。
        if (($attributes['advantage_uses'] ?? null) === []) {
            unset($attributes['advantage_uses']);
        }

        return $attributes;
    }

    /** 所属候选计划。
     * @return BelongsTo<NovelOutlinePlan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(NovelOutlinePlan::class, 'outline_plan_id');
    }
}
