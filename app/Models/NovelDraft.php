<?php

namespace App\Models;

use Database\Factories\NovelDraftFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 引导建书草稿；只保存作者输入，不触发任何生成。 */
#[Fillable(['user_id', 'client_key', 'title', 'step', 'answers', 'composed_premise'])]
class NovelDraft extends Model
{
    /** @use HasFactory<NovelDraftFactory> */
    use HasFactory;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['user_id' => 'integer', 'answers' => 'array'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** 每个账号只看到自己的草稿。
     * @param  Builder<NovelDraft>  $query
     */
    #[Scope]
    protected function ownedBy(Builder $query, int|string|null $userId): void
    {
        $query->where('user_id', $userId);
    }

    /** 书架上显示的名称。 */
    public function displayTitle(): string
    {
        return filled($this->title) ? $this->title : '未命名草稿';
    }
}
