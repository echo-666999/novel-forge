<?php

namespace App\Services\Pipeline;

use App\Models\Novel;
use App\Models\SocialOrderVersion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * 社会秩序修订：作者在大纲生成后也能改社会秩序，保存为新版本（不覆盖旧版本）。
 * 之后新开始的大纲批次和章节运行按最新版本写和检查（冻结进各自的输入）；已开始的运行和已提交章节不变。
 * 没有修订版本时，以本书最新确认设定里的社会秩序为准。
 */
final class SocialOrderVersions
{
    /** 本书当前生效的社会秩序：最新修订版本，否则最新确认设定里的；都没有时为 null。
     * @return array{version_id: ?int, order: array<string, mixed>}|null
     */
    public function current(Novel $novel): ?array
    {
        $version = $this->latest($novel);
        if ($version !== null) {
            return ['version_id' => $version->id, 'order' => $version->social_order];
        }
        $setting = $novel->settingConfirmations()->latest('id')->first()?->setting;

        return SocialOrder::present($setting) ? ['version_id' => null, 'order' => $setting['social_order']] : null;
    }

    /** 最新修订版本。 */
    public function latest(Novel $novel): ?SocialOrderVersion
    {
        return SocialOrderVersion::where('novel_id', $novel->id)->latest('id')->first();
    }

    /** 保存修订：按社会秩序的规则整理，内容没变时不新建版本；并发保存时要求基于最新版本。
     * @param  array<string, mixed>  $order
     */
    public function save(Novel $novel, User $actor, array $order, string $reason, ?int $expectedId): SocialOrderVersion
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => '请写明修订原因。']);
        }
        try {
            $order = SocialOrder::parse($order);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['social_order' => $exception->getMessage()]);
        }

        return DB::transaction(function () use ($novel, $actor, $order, $reason, $expectedId): SocialOrderVersion {
            Novel::query()->lockForUpdate()->findOrFail($novel->id);
            $latest = $this->latest($novel);
            if ($latest?->id !== $expectedId) {
                throw ValidationException::withMessages(['social_order' => '社会秩序已被修改，请刷新后基于最新版本再改。']);
            }
            $current = $this->current($novel);
            if ($current !== null && PlanningJson::hash($current['order']) === PlanningJson::hash($order)) {
                throw ValidationException::withMessages(['social_order' => '内容没有变化。']);
            }

            return SocialOrderVersion::create(['novel_id' => $novel->id, 'parent_id' => $latest?->id, 'social_order' => $order,
                'content_hash' => PlanningJson::hash($order), 'reason' => trim($reason), 'actor_id' => $actor->id, 'created_at' => now()]);
        });
    }

    /** 新运行冻结的修订：有修订版本时返回版本号和内容，供快照单独保存（不改动确认设定的副本）；没有时为 null。
     * @return array{version_id: int, order: array<string, mixed>}|null
     */
    public function freeze(Novel $novel): ?array
    {
        $version = $this->latest($novel);

        return $version === null ? null : ['version_id' => $version->id, 'order' => $version->social_order];
    }

    /** 大纲批次输入：有修订版本时用它覆盖确认设定里的社会秩序，并记下版本号；没有时不覆盖。
     * @param  array<string, mixed>  $snapshot  计划冻结的输入
     * @return array<string, mixed>
     */
    public function outlineOverride(Novel $novel, array $snapshot): array
    {
        $revision = $this->freeze($novel);
        if ($revision === null || ! is_array($snapshot['confirmed_setting'] ?? null)) {
            return [];
        }

        return ['confirmed_setting' => [...$snapshot['confirmed_setting'], 'social_order' => $revision['order']], 'social_order_version_id' => $revision['version_id']];
    }
}
