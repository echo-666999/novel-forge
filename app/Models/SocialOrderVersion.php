<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** 不可覆盖的社会秩序修订版本。 */
#[Fillable(['novel_id', 'parent_id', 'social_order', 'content_hash', 'reason', 'actor_id', 'created_at'])]
class SocialOrderVersion extends Model
{
    /** 版本仅记录创建时间。 */
    public $timestamps = false;

    /** 修订生成新版本，不修改、不删除旧内容。 */
    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('社会秩序版本不可覆盖'));
        static::deleting(fn () => throw new LogicException('社会秩序历史不可删除'));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['social_order' => 'array', 'novel_id' => 'integer', 'parent_id' => 'integer', 'actor_id' => 'integer', 'created_at' => 'immutable_datetime'];
    }
}
