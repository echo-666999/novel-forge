<?php

namespace App\Services\Pipeline;

use App\Models\Erratum;
use App\Models\Novel;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/** 勘误表：错了不回头重算，往后修正。登记与撤回只影响以后新开始的运行，已冻结的运行和旧章正文不变。 */
final class ErrataLedger
{
    /** 登记勘误：写错的章必须已经生成，生效章不早于下一章未写的章。 */
    public function record(Novel $novel, User $author, int $sourceChapter, string $written, string $correction): Erratum
    {
        $written = trim($written);
        $correction = trim($correction);
        if ($sourceChapter < 1 || ! $novel->chapters()->where('number', $sourceChapter)->exists()) {
            throw ValidationException::withMessages(['source_chapter' => '只能为已经生成的章节登记勘误。']);
        }
        if ($written === '' || $correction === '' || mb_strlen($written) > 2000 || mb_strlen($correction) > 2000) {
            throw ValidationException::withMessages(['correction' => '请填写旧章写了什么和以后按什么算（各不超过2000字）。']);
        }

        return Erratum::create(['novel_id' => $novel->id, 'source_chapter' => $sourceChapter, 'written' => $written, 'correction' => $correction,
            'effective_from' => (int) $novel->chapters()->max('number') + 1, 'status' => 'active', 'created_by' => $author->id]);
    }

    /** 撤回：以后的新运行不再带这条勘误。 */
    public function withdraw(Erratum $erratum): void
    {
        $erratum->update(['status' => 'withdrawn']);
    }

    /** 新运行冻结的勘误：已生效、未撤回的条目；没有时返回空。
     * @return list<array{id: int, source_chapter: int, written: string, correction: string}>
     */
    public function context(Novel $novel, int $chapterNumber): array
    {
        return Erratum::where('novel_id', $novel->id)->where('status', 'active')->where('effective_from', '<=', $chapterNumber)->orderBy('id')->get()
            ->map(fn (Erratum $erratum): array => ['id' => $erratum->id, 'source_chapter' => $erratum->source_chapter, 'written' => $erratum->written, 'correction' => $erratum->correction])->all();
    }

    /** 细纲、首稿、修订和检查附加：勘误是作者认定的事实，优先于前文原文。
     * @param  list<array{id: int, source_chapter: int, written: string, correction: string}>  $errata
     */
    public static function instructions(array $errata, string $step): string
    {
        if ($errata === []) {
            return '';
        }
        $list = implode('；', array_map(fn (array $item): string => '第'.$item['source_chapter'].'章写的“'.preg_replace('/。+$/u', '', $item['written']).'”，以后按“'.preg_replace('/。+$/u', '', $item['correction']).'”算', $errata));

        return "\n作者勘误（优先于前文原文）：".$list.'。'.($step === 'check'
            ? '检查时以勘误为准：正文按勘误写不算与前文冲突，仍按旧写法写才算问题。'
            : '本章涉及这些内容时一律按勘误写，不解释为什么和前文不一样，也不回头改写旧章。');
    }
}
