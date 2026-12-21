<?php

namespace App\Services\Pipeline;

use App\Models\CanonicalBaseline;
use App\Models\CanonicalCommit;
use App\Models\Chapter;
use App\Models\ChapterVersion;
use App\Models\Novel;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use ZipArchive;

/** 按正式回执冻结连续章节，下载期间不再查询可变候选或章节标题。 */
final class FormalChapterExport
{
    /** 下载格式。Word 用 ZIP 里的 OOXML，不另加依赖。 */
    public const FORMATS = [
        'txt' => 'TXT（UTF-8）',
        'md' => 'Markdown（UTF-8）',
        'docx' => 'Word（.docx）',
    ];

    private const DOCX_MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    /** 固定压缩包里的修改时间，同一清单两次生成的字节一致。 */
    private const DOCX_TIME = 1700000000;

    /** 在正式提交使用的小说锁内构造完整文件，任何缺章或来源损坏均拒绝整次导出。
     * @return array{filename: string, mime: string, content: string, manifest: array}
     */
    public function build(int $novelId, int $endChapter, string $format, ?int $baselineId = null): array
    {
        if (! array_key_exists($format, self::FORMATS) || $endChapter < 1) {
            throw new InvalidArgumentException('请选择TXT、Markdown或Word格式，并指定有效的截至章号');
        }

        return DB::transaction(function () use ($novelId, $endChapter, $format, $baselineId): array {
            $novel = Novel::lockForUpdate()->findOrFail($novelId);
            // 默认导出活动基线；也可导出已被替换或候选的基线，正文按该基线提交链取。
            $baselines = app(CanonicalBaselines::class);
            $baseline = $baselineId === null ? $baselines->current($novel) : CanonicalBaseline::where('novel_id', $novel->id)->findOrFail($baselineId);
            if ($baseline === null || $endChapter > $baselines->length($baseline)) {
                throw new InvalidArgumentException('导出范围超出已正式提交的连续章节');
            }
            $active = $baseline->status === 'active';
            $manifest = [];
            $chapters = [];
            foreach ($baselines->chain($baseline, $endChapter) as $index => $commit) {
                $number = $index + 1;
                $chapter = Chapter::where('novel_id', $novel->id)->find($commit->chapter_id);
                $version = ChapterVersion::find($commit->version_id);
                if ($chapter === null || $chapter->number !== $number || $version === null
                    || $commit->novel_id !== $novel->id || $version->chapter_id !== $chapter->id
                    || ($active && ($chapter->canonical_commit_id !== $commit->id || $chapter->formal_version_id !== $version->id))
                    || ($commit->result['body_hash'] ?? null) !== $version->body_hash
                    || hash('sha256', $version->body) !== $version->body_hash) {
                    throw new InvalidArgumentException('第'.$number.'章正式回执、版本或正文摘要不一致');
                }
                $chapters[] = ['title' => $this->chapterTitle($number, $version->title), 'body' => $version->body];
                $manifest[] = ['number' => $number, 'commit_id' => $commit->id, 'version_id' => $version->id,
                    'title' => $version->title, 'body_hash' => $version->body_hash];
            }
            $packaged = $this->package($this->singleLine($novel->title), $chapters, $format);

            return ['filename' => 'novel-'.$novel->id.'-chapters-1-'.$endChapter.'.'.$format,
                'mime' => $packaged['mime'], 'content' => $packaged['content'], 'manifest' => $manifest];
        });
    }

    /** 从已冻结的正式清单重建文件，不改用当前候选，也不读取后来修改的书名。
     * @return array{filename: string, mime: string, content: string, manifest: array}
     */
    public function fromManifest(int $novelId, string $bookTitle, array $manifest, string $format): array
    {
        if (! array_key_exists($format, self::FORMATS) || $manifest === [] || ! array_is_list($manifest)) {
            throw new InvalidArgumentException('冻结导出清单或格式无效');
        }
        $chapters = [];
        $previousState = 0;
        foreach ($manifest as $index => $entry) {
            $number = $index + 1;
            $version = ChapterVersion::find($entry['version_id']);
            $commit = CanonicalCommit::find($entry['commit_id']);
            if ($entry['number'] !== $number || $version === null || $commit === null || $commit->novel_id !== $novelId
                || $commit->version_id !== $version->id || $commit->chapter_id !== $version->chapter_id
                || ! Chapter::where('novel_id', $novelId)->where('number', $number)->whereKey($commit->chapter_id)->exists()
                || $commit->chapter_number !== $number || $commit->previous_state_version !== $previousState
                || $version->title !== $entry['title'] || $version->body_hash !== $entry['body_hash']
                || ($commit->result['body_hash'] ?? null) !== $version->body_hash || hash('sha256', $version->body) !== $version->body_hash) {
                throw new InvalidArgumentException('冻结清单与正式来源不一致');
            }
            $previousState = $commit->state_version;
            $chapters[] = ['title' => $this->chapterTitle($number, $version->title), 'body' => $version->body];
        }
        $packaged = $this->package($this->singleLine($bookTitle), $chapters, $format);

        return ['filename' => 'novel-'.$novelId.'-chapters-1-'.count($manifest).'.'.$format,
            'mime' => $packaged['mime'], 'content' => $packaged['content'], 'manifest' => $manifest];
    }

    /** 同一份章节拼成 TXT、Markdown 或 Word。文本格式的换行与转义保持原样。
     * @param  list<array{title: string, body: string}>  $chapters
     * @return array{mime: string, content: string}
     */
    private function package(string $bookTitle, array $chapters, string $format): array
    {
        if ($format === 'docx') {
            return ['mime' => self::DOCX_MIME, 'content' => $this->docx($bookTitle, $chapters)];
        }
        $toc = [];
        $sections = [];
        foreach ($chapters as $chapter) {
            $title = $chapter['title'];
            $toc[] = $format === 'md' ? '- '.$this->markdown($title) : $title;
            $sections[] = ($format === 'md' ? '## '.$this->markdown($title) : $title)."\n\n".$chapter['body'];
        }
        $heading = $format === 'md' ? '# '.$this->markdown($bookTitle) : $bookTitle;
        $tocHeading = $format === 'md' ? '## 目录' : '目录';

        return [
            'mime' => $format === 'txt' ? 'text/plain; charset=UTF-8' : 'text/markdown; charset=UTF-8',
            'content' => $heading."\n\n".$tocHeading."\n\n".implode("\n", $toc)."\n\n".implode("\n\n", $sections)."\n",
        ];
    }

    /** 书名、目录、各章标题和按换行拆开的正文。空行保留。
     * @param  list<array{title: string, body: string}>  $chapters
     */
    private function docx(string $bookTitle, array $chapters): string
    {
        if (! class_exists(ZipArchive::class)) {
            throw new InvalidArgumentException('当前 PHP 不能生成 Word 文件');
        }
        $paragraphs = [$bookTitle, '', '目录'];
        foreach ($chapters as $chapter) {
            $paragraphs[] = $chapter['title'];
        }
        $paragraphs[] = '';
        foreach ($chapters as $index => $chapter) {
            $paragraphs[] = $chapter['title'];
            $paragraphs[] = '';
            $lines = preg_split("/\r\n|\n|\r/u", $chapter['body']);
            foreach ($lines === false ? [] : $lines as $line) {
                $paragraphs[] = $line;
            }
            if ($index !== array_key_last($chapters)) {
                $paragraphs[] = '';
            }
        }
        $body = '';
        foreach ($paragraphs as $paragraph) {
            $body .= '<w:p><w:r><w:t xml:space="preserve">'.$this->xmlText($paragraph).'</w:t></w:r></w:p>';
        }
        $files = [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                .'<Default Extension="xml" ContentType="application/xml"/>'
                .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
                .'<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>'
                .'</Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
                .'</Relationships>',
            'word/document.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'.$body
                .'<w:sectPr><w:pgSz w:w="11906" w:h="16838"/></w:sectPr></w:body></w:document>',
            'word/_rels/document.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
                .'</Relationships>',
            'word/styles.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
                .'<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/>'
                .'<w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri" w:eastAsia="宋体"/></w:rPr></w:style></w:styles>',
        ];
        $path = tempnam(sys_get_temp_dir(), 'docx');
        if ($path === false) {
            throw new InvalidArgumentException('当前 PHP 不能生成 Word 文件');
        }
        unlink($path);
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE) !== true) {
            throw new InvalidArgumentException('当前 PHP 不能生成 Word 文件');
        }
        $closed = false;
        try {
            foreach ($files as $name => $xml) {
                if ($zip->addFromString($name, $xml) !== true || $zip->setMtimeName($name, self::DOCX_TIME) !== true) {
                    throw new InvalidArgumentException('当前 PHP 不能生成 Word 文件');
                }
            }
            if ($zip->close() !== true) {
                throw new InvalidArgumentException('当前 PHP 不能生成 Word 文件');
            }
            $closed = true;
            $bytes = file_get_contents($path);
        } finally {
            if (! $closed) {
                $zip->close();
            }
            if (is_file($path)) {
                unlink($path);
            }
        }
        if (! is_string($bytes) || $bytes === '') {
            throw new InvalidArgumentException('当前 PHP 不能生成 Word 文件');
        }

        return $bytes;
    }

    /** 正式章名可能已带中文章号；只规范展示编号。 */
    private function chapterTitle(int $number, string $storedTitle): string
    {
        $name = preg_replace('/^第[〇零一二三四五六七八九十百千万两0-9]+[章节回][\s：:、.\-]*/u', '', $this->singleLine($storedTitle));

        return '第'.$number.'章 '.$name;
    }

    /** 标题只占一行，避免把标题中的换行注入目录结构。 */
    private function singleLine(string $title): string
    {
        return trim(preg_replace('/[\r\n]+/u', ' ', $title));
    }

    /** 标题中的Markdown控制字符按字面显示，不执行HTML。 */
    private function markdown(string $title): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], preg_replace('/([\\\\`*_{}\[\]()#+.!|~\-])/u', '\\\\$1', $title));
    }

    /** 去掉 XML 不允许的字符后再转义。 */
    private function xmlText(string $text): string
    {
        $text = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text) ?? '';

        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
