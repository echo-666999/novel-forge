<?php

namespace App\Models;

use App\Services\Pipeline\ContentSchema;
use Database\Factories\ChapterVersionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;
use LogicException;
use WeakMap;

/** 不可变正文候选，检查失败或修订不能覆盖历史。正式稿只允许原位替换标题和正文。 */
#[Fillable(['chapter_id', 'run_id', 'source_stage_id', 'parent_version_id', 'version', 'title', 'body', 'body_hash', 'character_count', 'count_version', 'manually_edited', 'created_at'])]
class ChapterVersion extends Model
{
    /** 隔离测试数据工厂。
     * @use HasFactory<ChapterVersionFactory>
     */
    use HasFactory;

    public $timestamps = false;

    /** 本次请求里获准原位替换正式正文的实例。不写入数据库。
     * @var WeakMap<self, true>|null
     */
    private static ?WeakMap $formalBodyReplacements = null;

    /** 保护冻结来源和历史产物。正式正文原位替换只改标题、正文、摘要、字数和人工编辑标记。 */
    protected static function booted(): void
    {
        static::updating(function (ChapterVersion $version): void {
            $allowed = $version->consumesFormalBodyReplacement();
            $dirty = array_keys($version->getDirty());
            if ($allowed && $dirty !== [] && array_diff($dirty, ['title', 'body', 'body_hash', 'character_count', 'manually_edited']) === []) {
                return;
            }

            throw new LogicException('成功保存的候选或检查不可覆盖');
        });
        static::deleting(fn () => throw new LogicException('首章历史不可删除'));
    }

    /** 覆盖当前正式标题和正文。摘要必须等于正文，字数沿用正文计数。 */
    public function replaceFormalBody(string $title, string $body, string $hash, int $count): void
    {
        if ($count < 1 || ! hash_equals(hash('sha256', $body), $hash) || $count !== ContentSchema::count($body)) {
            throw new InvalidArgumentException('正文不能为空');
        }
        $this->permitFormalBodyReplacement();
        try {
            $this->forceFill([
                'title' => $title,
                'body' => $body,
                'body_hash' => $hash,
                'character_count' => $count,
                'manually_edited' => true,
            ])->save();
        } finally {
            self::forgetFormalBodyReplacement($this);
        }
    }

    /** 保持结构化数据、计数和时间类型。
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['version' => 'integer', 'character_count' => 'integer', 'manually_edited' => 'boolean', 'created_at' => 'immutable_datetime'];
    }

    /** 只放行紧接着的这一次保存。 */
    private function permitFormalBodyReplacement(): void
    {
        self::$formalBodyReplacements ??= new WeakMap;
        self::$formalBodyReplacements[$this] = true;
    }

    /** 取出并取消放行，避免同一次实例之后改到别的字段。 */
    private function consumesFormalBodyReplacement(): bool
    {
        if (self::$formalBodyReplacements === null || ! isset(self::$formalBodyReplacements[$this])) {
            return false;
        }
        unset(self::$formalBodyReplacements[$this]);

        return true;
    }

    /** 保存结束或失败后清掉放行。 */
    private static function forgetFormalBodyReplacement(self $version): void
    {
        if (self::$formalBodyReplacements !== null) {
            unset(self::$formalBodyReplacements[$version]);
        }
    }

    /** 展示章内真实版本号，保留全局记录编号供审计定位。 */
    public function displayVersion(): string
    {
        return 'V'.$this->version.'（记录 #'.$this->id.'）';
    }

    /** 所属稳定章节节点。
     * @return BelongsTo<Chapter, $this>
     */
    public function chapter(): BelongsTo
    {
        return $this->belongsTo(Chapter::class);
    }
}
