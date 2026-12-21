<?php

namespace App\Models;

use App\Models\Concerns\PreservesJsonFloats;
use Database\Factories\CanonicalCommitFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use LogicException;
use WeakMap;

/** 不可变章节正式提交回执；章位按所属基线解释，修订与重挂提交记录来源提交。 */
#[Fillable(['submission_run_id', 'novel_id', 'chapter_id', 'version_id', 'validation_id', 'previous_state_version', 'state_version', 'idempotency_key', 'request_hash', 'committed_by', 'reason', 'approvals', 'result', 'created_at', 'baseline_id', 'chapter_number', 'origin', 'source_commit_id'])]
class CanonicalCommit extends Model
{
    /** 工厂只用于隔离测试，不触发外部请求。
     * @use HasFactory<CanonicalCommitFactory>
     */
    use HasFactory;

    use PreservesJsonFloats;

    public $timestamps = false;

    /** 本次请求里获准只改回执正文摘要的实例。不写入数据库。
     * @var WeakMap<self, true>|null
     */
    private static ?WeakMap $formalBodyHashes = null;

    /** 禁止覆盖历史。正式正文被原位替换时，只允许回执里的正文摘要跟着变。 */
    protected static function booted(): void
    {
        static::updating(function (CanonicalCommit $commit): void {
            if ($commit->consumesFormalBodyHash() && $commit->onlyBodyHashChanged()) {
                return;
            }

            throw new LogicException('正式或候选审计产物不可覆盖');
        });
        static::deleting(fn () => throw new LogicException('故事提交历史不可删除'));
    }

    /** 把回执中的正文摘要换成当前正式正文的摘要，其余回执字段不动。 */
    public function replaceFormalBodyHash(string $hash): void
    {
        if (strlen($hash) !== 64 || ! ctype_xdigit($hash)) {
            throw new InvalidArgumentException('正式回执与当前正文不一致');
        }
        $result = $this->result;
        if (! is_array($result)) {
            throw new InvalidArgumentException('正式回执与当前正文不一致');
        }
        $result['body_hash'] = $hash;
        $this->permitFormalBodyHash();
        try {
            $this->result = $result;
            $this->save();
        } finally {
            self::forgetFormalBodyHash($this);
        }
    }

    /** 只放行紧接着的这一次保存。 */
    private function permitFormalBodyHash(): void
    {
        self::$formalBodyHashes ??= new WeakMap;
        self::$formalBodyHashes[$this] = true;
    }

    /** 取出并取消放行。 */
    private function consumesFormalBodyHash(): bool
    {
        if (self::$formalBodyHashes === null || ! isset(self::$formalBodyHashes[$this])) {
            return false;
        }
        unset(self::$formalBodyHashes[$this]);

        return true;
    }

    /** 保存结束或失败后清掉放行。 */
    private static function forgetFormalBodyHash(self $commit): void
    {
        if (self::$formalBodyHashes !== null) {
            unset(self::$formalBodyHashes[$commit]);
        }
    }

    /** 脏字段只能是回执，且回执里只有正文摘要变了。 */
    private function onlyBodyHashChanged(): bool
    {
        if (array_keys($this->getDirty()) !== ['result']) {
            return false;
        }
        $original = $this->getOriginal('result');
        if (is_string($original)) {
            $original = json_decode($original, true);
        }
        $next = $this->result;
        if (! is_array($original) || ! is_array($next) || ! is_string($next['body_hash'] ?? null)) {
            return false;
        }
        $expected = $original;
        $expected['body_hash'] = $next['body_hash'];

        return $expected === $next && strlen($next['body_hash']) === 64 && ctype_xdigit($next['body_hash']);
    }

    /** 保留结构化快照、整数和不可变时间类型。
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['submission_run_id' => 'integer', 'novel_id' => 'integer', 'chapter_id' => 'integer', 'version_id' => 'integer', 'validation_id' => 'integer', 'previous_state_version' => 'integer', 'state_version' => 'integer', 'baseline_id' => 'integer', 'chapter_number' => 'integer', 'source_commit_id' => 'integer', 'approvals' => 'array', 'result' => 'array', 'created_at' => 'immutable_datetime'];
    }
}
