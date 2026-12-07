<?php

namespace App\Services\Pipeline;

use App\Settings\GeneralSettings;

/**
 * 按步骤选模型：每本书可在 generation_config.stage_models 里为各步骤单独指定模型，没指定的步骤用本书模型。
 * 旧书只有 generation_config.draft_model（正文模型），读取时视同 stage_models.draft。
 * 各步骤在开始时冻结所用模型（设定阶段尝试、大纲计划、正文运行、提交准备），修改只影响之后新开始的请求。
 */
final class StageModels
{
    /** 可单独指定模型的步骤：键 => [名称, 包含的请求]。 */
    public const STAGES = [
        'setting' => ['设定', '设定候选与设定决策'],
        'master_outline' => ['全书大纲与分卷', '总纲、粗卷纲与每卷的细卷纲（单元划分）'],
        'outline' => ['章节大纲', '按卷生成的章纲'],
        'fine' => ['细纲', '正文前的场景细纲'],
        'draft' => ['正文', '首稿、场景修复与修订'],
        'review' => ['检查与评审', '推进检查、事件提取与提交评审'],
        'summary' => ['摘要', '单元摘要与卷摘要（没单独指定时用检查与评审的模型）'],
    ];

    /** 本书为各步骤单独指定的模型；没指定的步骤不出现。
     * @param  array<string, mixed>|null  $config
     * @return array<string, string>
     */
    public static function configured(?array $config): array
    {
        $models = [];
        $stored = is_array($config['stage_models'] ?? null) ? $config['stage_models'] : [];
        foreach (array_keys(self::STAGES) as $stage) {
            $model = trim((string) ($stored[$stage] ?? ($stage === 'draft' ? ($config['draft_model'] ?? '') : '')));
            if ($model !== '') {
                $models[$stage] = $model;
            }
        }

        return $models;
    }

    /** 本书为某步骤单独指定的模型；没指定时为 null。
     * @param  array<string, mixed>|null  $config
     */
    public static function explicit(?array $config, string $stage): ?string
    {
        return self::configured($config)[$stage] ?? null;
    }

    /** 某步骤实际使用的模型：单独指定的模型 > 本次指定的模型 > 本书模型 > 通用设置的默认模型。
     * @param  array<string, mixed>|null  $config
     */
    public static function model(?array $config, string $stage, ?string $fallback = null): string
    {
        $fallback = trim((string) $fallback);

        return self::explicit($config, $stage)
            ?? ($fallback !== '' ? $fallback : (filled($config['model'] ?? null) ? trim($config['model']) : app(GeneralSettings::class)->default_model));
    }

    /** 写回各步骤模型：空值表示与本书模型相同，不保存；旧的 draft_model 字段一并并入。
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $models
     * @return array<string, mixed>
     */
    public static function store(array $config, array $models): array
    {
        $stored = [];
        foreach (array_keys(self::STAGES) as $stage) {
            $model = trim((string) ($models[$stage] ?? ''));
            if ($model !== '' && strlen($model) <= 128) {
                $stored[$stage] = $model;
            }
        }
        unset($config['draft_model'], $config['stage_models']);

        return $stored === [] ? $config : [...$config, 'stage_models' => $stored];
    }

    /** 一行摘要：本书模型，以及与它不同的步骤模型。
     * @param  array<string, mixed>|null  $config
     */
    public static function summary(?array $config): string
    {
        $base = filled($config['model'] ?? null) ? $config['model'] : app(GeneralSettings::class)->default_model;
        $parts = [];
        foreach (self::configured($config) as $stage => $model) {
            if ($model !== $base) {
                $parts[] = self::STAGES[$stage][0].'：'.$model;
            }
        }

        return '模型：'.$base.($parts === [] ? '' : ' · '.implode(' · ', $parts));
    }
}
