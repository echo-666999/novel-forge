<?php

namespace App\Services\Pipeline;

use App\Models\CanonicalCommit;
use App\Models\Chapter;
use App\Models\ChapterVersion;
use App\Models\Novel;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** 用作者改过的标题和正文覆盖当前正式稿。不另存版本，不启动模型，也不限制保存次数。 */
final class FormalBodyEdit
{
    /** 只接受本章当前正式稿；空白标题或正文拒绝，保存后回执摘要与正文保持一致。 */
    public function replace(ChapterVersion $version, string $title, string $body): ChapterVersion
    {
        $title = trim($title);
        try {
            ContentSchema::text($title);
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException('标题不能为空');
        }
        if (mb_strlen($title) > 255 || preg_match('/^第\s*[0-9一二三四五六七八九十百]+\s*章\s*$/u', $title) === 1) {
            throw new InvalidArgumentException('章名为空泛占位或超长');
        }
        $body = $this->storedBody($body);
        $count = ContentSchema::count($body);
        if ($count < 1) {
            throw new InvalidArgumentException('正文不能为空');
        }
        $hash = hash('sha256', $body);

        return DB::transaction(function () use ($version, $title, $body, $count, $hash): ChapterVersion {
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
            app(ForeshadowLedger::class)->assertQuotesSurvive($locked, $body);
            if (! hash_equals($locked->body_hash, $hash)) {
                DB::table('search_documents')->where('commit_id', $commit->id)->where('version_id', $locked->id)->delete();
            }
            $locked->replaceFormalBody($title, $body, $hash, $count);
            $commit->replaceFormalBodyHash($hash);
            if ($chapter->title !== $title) {
                $chapter->update(['title' => $title]);
            }

            return $locked->fresh();
        });
    }

    /** 保存格式：去掉每段首尾空白（含全角空格）与空行，每段一行。 */
    private function storedBody(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $lines = array_map(fn (string $line): string => (string) preg_replace('/^[\s\x{3000}]+|[\s\x{3000}]+$/u', '', $line), preg_split('/\R/u', $text) ?: []);

        return implode("\n", array_values(array_filter($lines, fn (string $line): bool => $line !== '')));
    }
}
