<?php

namespace App\Services\Pipeline;

use App\Models\CanonicalCommit;
use App\Models\Chapter;
use App\Models\ChapterVersion;
use App\Models\Novel;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** 用作者改过的正文覆盖当前正式稿。不另存版本，不启动模型，也不限制保存次数。 */
final class FormalBodyEdit
{
    /** 只接受本章当前正式稿；空白正文拒绝，保存后回执摘要与正文保持一致。 */
    public function replace(ChapterVersion $version, string $body): ChapterVersion
    {
        $body = str_replace(["\r\n", "\r"], "\n", $body);
        $count = ContentSchema::count($body);
        if ($count < 1) {
            throw new InvalidArgumentException('正文不能为空');
        }
        $hash = hash('sha256', $body);

        return DB::transaction(function () use ($version, $body, $count, $hash): ChapterVersion {
            $chapterId = ChapterVersion::query()->whereKey($version->id)->value('chapter_id');
            $novelId = $chapterId === null ? null : Chapter::query()->whereKey($chapterId)->value('novel_id');
            if ($chapterId === null || $novelId === null) {
                throw new InvalidArgumentException('只有已经正式提交的正文可以编辑');
            }
            $novel = Novel::lockForUpdate()->findOrFail($novelId);
            $chapter = Chapter::lockForUpdate()->findOrFail($chapterId);
            $locked = ChapterVersion::lockForUpdate()->findOrFail($version->id);
            if ($chapter->formal_version_id !== $locked->id || $chapter->canonical_commit_id === null || $chapter->number > $novel->chapters_done) {
                throw new InvalidArgumentException('只有已经正式提交的正文可以编辑');
            }
            $commit = CanonicalCommit::lockForUpdate()->findOrFail($chapter->canonical_commit_id);
            if ($commit->version_id !== $locked->id || $commit->chapter_id !== $chapter->id || $commit->novel_id !== $novel->id) {
                throw new InvalidArgumentException('正式回执与当前正文不一致');
            }
            if (! hash_equals($locked->body_hash, $hash)) {
                DB::table('search_documents')->where('commit_id', $commit->id)->where('version_id', $locked->id)->delete();
            }
            $locked->replaceFormalBody($body, $hash, $count);
            $commit->replaceFormalBodyHash($hash);

            return $locked->fresh();
        });
    }
}
