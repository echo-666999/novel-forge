<?php

namespace App\Services\Pipeline;

use App\Models\Novel;
use App\Models\StoryStructureVersion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** 卷弧范围校验和冻结服务；历史正式章位不能通过移动节点改写。 */
final class StoryStructure
{
    /** 保存新版本，冻结要求连续覆盖全书且每卷的弧连续覆盖该卷。
     * @param  list<array<string,mixed>>  $volumes
     */
    public function save(int $novelId, User $actor, array $volumes, bool $freeze, string $reason, ?int $expectedId): StoryStructureVersion
    {
        abort_unless($actor->exists, 403);

        return DB::transaction(function () use ($novelId, $actor, $volumes, $freeze, $reason, $expectedId): StoryStructureVersion {
            $novel = Novel::lockForUpdate()->findOrFail($novelId);
            $latest = StoryStructureVersion::where('novel_id', $novelId)->latest('id')->first();
            if ($latest?->id !== $expectedId) {
                throw ValidationException::withMessages(['version' => '分卷已有新版本，请刷新后编辑。']);
            }
            $rules = ['volumes' => 'required|array|min:1|max:100', 'reason' => 'required|string|max:2000'];
            foreach (['volumes.*', 'volumes.*.arcs.*'] as $prefix) {
                foreach (['title', 'goal', 'turning_point', 'climax', 'ending_state'] as $field) {
                    $rules[$prefix.'.'.$field] = 'required|string|max:2000';
                }
                $rules[$prefix.'.start'] = 'required|integer|min:1|max:'.$novel->target_chapters;
                $rules[$prefix.'.end'] = 'required|integer|min:1|max:'.$novel->target_chapters;
            }
            $rules['volumes.*.arcs'] = 'required|array|min:1|max:100';
            // 多线编排：弧上可选标出本弧在走的线索编号。
            foreach (['volumes.*', 'volumes.*.arcs.*'] as $prefix) {
                $rules[$prefix.'.threads_in_play'] = 'nullable|array|max:'.count(OutlineThreads::KEYS);
                $rules[$prefix.'.threads_in_play.*'] = 'string|in:'.implode(',', OutlineThreads::KEYS);
            }
            Validator::make(['volumes' => $volumes, 'reason' => $reason], $rules)->validate();
            // 按作者顺序保存列表，并剔除未声明字段；JSONB对象排序不能改变卷弧顺序。
            $volumes = array_values(array_map(function (array $volume): array {
                $node = $this->node($volume);
                $node['arcs'] = array_values(array_map(fn (array $arc): array => $this->node($arc), $volume['arcs']));

                return $node;
            }, $volumes));
            $this->ranges($volumes, 1, $novel->target_chapters, $freeze);
            foreach ($volumes as $volume) {
                $this->ranges($volume['arcs'], (int) $volume['start'], (int) $volume['end'], $freeze);
            }
            if ($freeze && $novel->chapters_done > 0) {
                $previous = StoryStructureVersion::where('novel_id', $novelId)->where('status', 'frozen')->latest('id')->first();
                if ($previous === null || $this->past($previous->structure, $novel->chapters_done) !== $this->past($volumes, $novel->chapters_done)) {
                    throw ValidationException::withMessages(['volumes' => '涉及已提交章位的规划变化，须走历史变更影响流程，不能在此直接冻结。']);
                }
            }

            return StoryStructureVersion::create(['novel_id' => $novelId, 'parent_id' => $latest?->id, 'status' => $freeze ? 'frozen' : 'draft',
                'structure' => $volumes, 'content_hash' => PlanningJson::hash($volumes), 'reason' => $reason, 'actor_id' => $actor->id, 'created_at' => now()]);
        });
    }

    /** 新运行冻结当前章所在卷弧；没有作者规划时保持旧行为。 */
    public function context(Novel $novel, int $number): ?array
    {
        $version = StoryStructureVersion::where('novel_id', $novel->id)->where('status', 'frozen')->latest('id')->first();
        if ($version === null) {
            return null;
        }
        if (! hash_equals($version->content_hash, PlanningJson::hash($version->structure))) {
            throw ValidationException::withMessages(['structure' => '冻结卷弧摘要损坏，拒绝生成。']);
        }
        foreach ($version->structure as $volume) {
            foreach ($volume['arcs'] as $arc) {
                if ($number >= $arc['start'] && $number <= $arc['end']) {
                    $volumeMetadata = $volume;
                    unset($volumeMetadata['arcs']);

                    return ['version_id' => $version->id, 'content_hash' => $version->content_hash,
                        'visibility' => '作者未来规划，不代表角色已知或已经发生的事实', 'volume' => $volumeMetadata, 'arc' => $arc];
                }
            }
        }
        throw ValidationException::withMessages(['structure' => '冻结卷弧未覆盖当前章节。']);
    }

    /** 冻结结构只接受白名单字段，章号统一转成整数；卷或弧上标了在走的线索时按编号排序保存，没标就不出现该字段。 */
    private function node(array $value): array
    {
        $node = ['title' => $value['title'], 'start' => (int) $value['start'], 'end' => (int) $value['end'],
            'goal' => $value['goal'], 'turning_point' => $value['turning_point'], 'climax' => $value['climax'], 'ending_state' => $value['ending_state']];
        $threads = array_values(array_intersect(OutlineThreads::KEYS, (array) ($value['threads_in_play'] ?? [])));
        if ($threads !== []) {
            $node['threads_in_play'] = $threads;
        }

        return $node;
    }

    /** 全书大纲生成的分卷存为冻结的卷弧规划：卷的"主要对手与矛盾"记在转折一栏；作者之后可在卷弧规划页修改。
     * @param  list<array<string, mixed>>  $volumes
     */
    public function saveGenerated(Novel $novel, User $actor, array $volumes): StoryStructureVersion
    {
        $tree = array_map(fn (array $volume): array => ['title' => $volume['title'], 'start' => $volume['start'], 'end' => $volume['end'], 'goal' => $volume['goal'],
            'turning_point' => '主要对手与矛盾：'.$volume['opponent'], 'climax' => $volume['climax'], 'ending_state' => $volume['ending_state'],
            ...(($volume['threads_in_play'] ?? []) === [] ? [] : ['threads_in_play' => $volume['threads_in_play']]), 'arcs' => $volume['arcs']], $volumes);

        return $this->save($novel->id, $actor, $tree, true, '全书大纲自动生成的分卷', StoryStructureVersion::where('novel_id', $novel->id)->latest('id')->value('id'));
    }

    /** 细卷纲：把一卷的单元写进新的冻结卷弧规划（其余卷不变），之后的章纲按它生成；作者之后仍可在分卷与单元页修改。
     * @param  list<array<string, mixed>>  $units
     */
    public function saveVolumeUnits(Novel $novel, User $actor, int $volumeStart, array $units): StoryStructureVersion
    {
        $latest = StoryStructureVersion::where('novel_id', $novel->id)->where('status', 'frozen')->latest('id')->firstOrFail();
        $volumes = array_map(fn (array $volume): array => (int) $volume['start'] === $volumeStart ? [...$volume, 'arcs' => $units] : $volume, $latest->structure);

        return $this->save($novel->id, $actor, $volumes, true, '细卷纲：第'.$volumeStart.'章起这一卷的单元划分', StoryStructureVersion::where('novel_id', $novel->id)->latest('id')->value('id'));
    }

    /** 冻结卷弧里包含某章的卷；没有冻结规划时为 null。
     * @return array<string, mixed>|null
     */
    public function volumeAt(Novel $novel, int $chapter): ?array
    {
        foreach (StoryStructureVersion::where('novel_id', $novel->id)->where('status', 'frozen')->latest('id')->first()?->structure ?? [] as $volume) {
            if ($chapter >= $volume['start'] && $chapter <= $volume['end']) {
                return $volume;
            }
        }

        return null;
    }

    /** 冻结卷弧里包含某章的单元（卷内的弧）；没有冻结规划时为 null。
     * @return array<string, mixed>|null
     */
    public function unitAt(Novel $novel, int $chapter): ?array
    {
        foreach ($this->volumeAt($novel, $chapter)['arcs'] ?? [] as $unit) {
            if ($chapter >= $unit['start'] && $chapter <= $unit['end']) {
                return $unit;
            }
        }

        return null;
    }

    /** 章节大纲批次的分卷要求：本批所在卷（含与本批重叠的弧）和下一卷的方向。
     * @return array<string, mixed>
     */
    public function volumePlan(Novel $novel, int $from, int $to): array
    {
        $structure = StoryStructureVersion::where('novel_id', $novel->id)->where('status', 'frozen')->latest('id')->first()?->structure ?? [];
        foreach ($structure as $index => $volume) {
            if ($from >= $volume['start'] && $from <= $volume['end']) {
                $current = $volume;
                $current['arcs'] = array_values(array_filter($volume['arcs'], fn (array $arc): bool => $arc['start'] <= $to && $arc['end'] >= $from));
                $next = $structure[$index + 1] ?? null;

                return ['volume_number' => $index + 1, 'volume_count' => count($structure), 'current_volume' => $current,
                    'next_volume' => $next === null ? null : array_intersect_key($next, array_flip(['title', 'start', 'end', 'goal']))];
            }
        }

        return [];
    }

    /** 冻结卷弧里与给定章节范围重叠的弧（只取标了在走线索的），供大纲批次参考；没有冻结规划时为空。
     * @return list<array{title: string, start: int, end: int, threads_in_play: list<string>}>
     */
    public function arcThreads(Novel $novel, int $from, int $to): array
    {
        $version = StoryStructureVersion::where('novel_id', $novel->id)->where('status', 'frozen')->latest('id')->first();
        $arcs = [];
        foreach ($version?->structure ?? [] as $volume) {
            foreach ($volume['arcs'] as $arc) {
                if (isset($arc['threads_in_play']) && $arc['start'] <= $to && $arc['end'] >= $from) {
                    $arcs[] = ['title' => $arc['title'], 'start' => (int) $arc['start'], 'end' => (int) $arc['end'], 'threads_in_play' => $arc['threads_in_play']];
                }
            }
        }

        return $arcs;
    }

    /** 无重叠且顺序递增；冻结时禁止缺章。 */
    private function ranges(array $nodes, int $start, int $end, bool $complete): void
    {
        $next = $start;
        foreach ($nodes as $node) {
            if ($node['start'] < $next || $node['end'] < $node['start'] || $node['end'] > $end || ($complete && $node['start'] != $next)) {
                throw ValidationException::withMessages(['volumes' => '卷弧范围重叠、越界或冻结范围存在缺章。']);
            }
            $next = (int) $node['end'] + 1;
        }
        if ($complete && $next !== $end + 1) {
            throw ValidationException::withMessages(['volumes' => '冻结规划必须连续覆盖目标范围。']);
        }
    }

    /** 对已提交章位涉及的卷与弧完整比较，不能借修改父卷绕过历史边界。 */
    private function past(array $volumes, int $through): string
    {
        $past = [];
        foreach ($volumes as $volume) {
            if ((int) $volume['start'] > $through) {
                continue;
            }
            $volume['arcs'] = array_values(array_filter($volume['arcs'], fn (array $arc): bool => (int) $arc['start'] <= $through));
            $past[] = $volume;
        }

        return PlanningJson::hash($past);
    }
}
