<?php

namespace App\Filament\Support;

use App\Filament\Resources\Novels\Schemas\NovelForm;
use App\Models\Novel;
use App\Models\StoryPreset;
use App\Services\Pipeline\StageModels;
use App\Services\Pipeline\StoryProfile;
use App\Settings\GeneralSettings;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use InvalidArgumentException;

/** 工作台概览与筹备页共用的本书设置动作。 */
final class NovelSettingsActions
{
    /** @param  Closure(): Novel  $resolve */
    public static function retargetProfile(Closure $resolve): Action
    {
        return Action::make('retargetProfile')->label('调整题材与文风')->visible(fn (): bool => $resolve()->settingConfirmations()->doesntExist())
            ->modalHeading('锁定前调整题材与文风')
            ->modalDescription('核心设定确认后不能再改。已经生成的设定稿不会自动重写；之后新的大纲和正文按这次选择。')
            ->fillForm(fn (): array => [
                'genre_pack' => $resolve()->story_profile['genre']['key'] ?? null,
                'style_preset' => $resolve()->story_profile['style']['key'] ?? null,
                'style_layers' => array_column($resolve()->story_profile['style_layers'] ?? [], 'key'),
                'style_boosts' => $resolve()->story_profile['style_boosts'] ?? [],
                'story_elements' => array_column($resolve()->story_profile['elements'] ?? [], 'key'),
                'era_preset' => $resolve()->story_profile['era']['key'] ?? null,
                'style_intensity' => StoryProfile::intensityPosition($resolve()->story_profile['style_intensity'] ?? 'mid'),
            ])
            ->schema([
                Select::make('genre_pack')->label('题材包')->options(fn (): array => StoryPreset::options('genre'))->native(false)->placeholder('不使用'),
                Select::make('style_preset')->label('文风')->options(fn (): array => StoryPreset::options('style'))->native(false)->required()->live()
                    ->afterStateUpdated(function (?string $state, Get $get, Set $set): void {
                        $set('style_layers', array_values(array_filter((array) $get('style_layers'), fn (mixed $key): bool => $key !== $state)));
                    }),
                NovelForm::styleLayers(),
                NovelForm::styleBoosts(),
                Select::make('story_elements')->label('叠加设定元素')->multiple()->maxItems(3)->options(fn (): array => StoryPreset::options('genre'))->native(false),
                Select::make('era_preset')->label('时代资料')->options(fn (): array => StoryPreset::options('era'))->native(false)->placeholder('不使用'),
                NovelForm::styleIntensity(),
            ])->action(function (array $data) use ($resolve): void {
                try {
                    StoryProfile::retarget($resolve(), $data['genre_pack'] ?? null, $data['style_preset'] ?? null, array_values($data['story_elements'] ?? []), $data['era_preset'] ?? null, $data['style_intensity'] ?? 'mid', array_values($data['style_layers'] ?? []), array_values($data['style_boosts'] ?? []));
                } catch (InvalidArgumentException $exception) {
                    Notification::make()->danger()->title('题材与文风未改')->body($exception->getMessage())->send();

                    return;
                }
                Notification::make()->success()->title('题材与文风已更新')->send();
            });
    }

    /** @param  Closure(): Novel  $resolve */
    public static function stageModels(Closure $resolve, string $effect = '只影响之后新开始的请求：设定在重试时生效；章节大纲在“继续大纲”或生成下一卷时生效；细纲、正文、检查与评审在之后新开始的章节生效。已在进行的请求沿用原来的模型。'): Action
    {
        return Action::make('adjustStageModels')->label('各步骤模型')->modalHeading('设置各步骤模型')
            ->visible(fn (): bool => $resolve()->generation_config !== null)
            ->modalDescription(fn (): string => '没选的步骤用本书模型（'.($resolve()->generation_config['model'] ?? app(GeneralSettings::class)->default_model).'）。'
                .$effect)
            ->fillForm(fn (): array => ['stage_models' => StageModels::configured($resolve()->generation_config)])
            ->schema(fn (): array => NovelForm::stageModelFields(StageModels::configured($resolve()->generation_config)))
            ->action(function (array $data) use ($resolve): void {
                $resolve()->update(['generation_config' => StageModels::store($resolve()->generation_config, (array) ($data['stage_models'] ?? []))]);
                Notification::make()->success()->title('各步骤模型已保存')->body(StageModels::summary($resolve()->generation_config))->send();
            });
    }
}
