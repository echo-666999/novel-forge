<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** 作者对某一正文版本上一条问题的处置：忽略或接受（不改）。 */
#[Fillable(['chapter_id', 'version_id', 'issue_hash', 'issue', 'disposition', 'user_id'])]
class IssueDisposition extends Model
{
    public const LABELS = ['ignored' => '忽略', 'accepted' => '接受（不改）'];

    /** 问题文字的稳定摘要，同一版本同一问题只记一次。 */
    public static function hashOf(string $issue): string
    {
        return hash('sha256', trim($issue));
    }

    /** 时间字段。
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
