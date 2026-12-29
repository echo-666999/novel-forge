<?php

namespace App\Models;

use Database\Factories\SettingRevisionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** 按作者意见生成的一轮设定修改稿；作者采纳前不改动审定中的设定。 */
#[Fillable(['novel_id', 'user_id', 'status', 'feedback', 'parts', 'model', 'input', 'base_setting', 'setting', 'summary', 'error', 'outcome_unknown', 'cost_log_id', 'started_at', 'finished_at'])]
class SettingRevision extends Model
{
    /** @use HasFactory<SettingRevisionFactory> */
    use HasFactory;

    /** 还在生成或等作者处理，这期间不能改设定，也不能锁定。 */
    public const OPEN = ['pending', 'running', 'ready'];

    public const LABELS = ['pending' => '排队中', 'running' => '生成中', 'ready' => '待处理', 'adopted' => '已采纳', 'discarded' => '已放弃',
        'undone' => '已撤销', 'unchanged' => '没有改动', 'failed' => '失败', 'cancelled' => '已取消'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['novel_id' => 'integer', 'user_id' => 'integer', 'cost_log_id' => 'integer', 'parts' => 'array', 'input' => 'array',
            'base_setting' => 'array', 'setting' => 'array', 'outcome_unknown' => 'boolean',
            'started_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime'];
    }

    public function isGenerating(): bool
    {
        return in_array($this->status, ['pending', 'running'], true);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }
}
