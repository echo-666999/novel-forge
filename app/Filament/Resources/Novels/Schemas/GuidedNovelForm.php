<?php

namespace App\Filament\Resources\Novels\Schemas;

use App\Filament\Resources\Novels\Pages\GuidedCreateNovel;
use App\Services\Pipeline\GuidedPremise;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Components\Wizard\Step;

/** 引导建书的步骤。题材、文风、篇幅、生产方式和确认摘要与快速创建共用。 */
class GuidedNovelForm
{
    /** 步骤键与名称，按填写顺序。
     * @var array<string, string>
     */
    public const STEPS = [
        'idea' => '故事想法',
        'opening' => '主角与开篇',
        'conflict' => '冲突与走向',
        'readers' => '结局与读者',
        'style' => '文风',
        'production' => '篇幅与生产',
        'launch' => '确认启动',
    ];

    /** 整段粘贴时跳过的步骤。 */
    public const SPLIT_STEPS = ['opening', 'conflict'];

    private const LEAVE_BLANK = '没想好的可以留空，交给 AI 在生成设定时起草。';

    /** @return list<string> */
    public static function visibleSteps(bool $pasted): array
    {
        $steps = array_keys(self::STEPS);

        return $pasted ? array_values(array_diff($steps, self::SPLIT_STEPS)) : $steps;
    }

    /** @return list<Step> */
    public static function steps(GuidedCreateNovel $page): array
    {
        $guided = fn (Get $get): bool => $get('guide.mode') !== GuidedPremise::PASTE;
        $pasted = fn (Get $get): bool => $get('guide.mode') === GuidedPremise::PASTE;
        $content = [
            'idea' => [
                NovelForm::titleField()->helperText('可以先起个暂定名，确认启动前都能回来改。'),
                Radio::make('guide.mode')->label('填写方式')->inline()->required()->live()->default(GuidedPremise::GUIDED)
                    ->options([GuidedPremise::GUIDED => '按问题一步步填', GuidedPremise::PASTE => '直接粘贴完整创意']),
                self::question('idea')->required()->visible($guided)->rows(3)
                    ->hintAction(self::assistantAction('idea'))
                    ->validationMessages(['required' => '请先写一句话创意。', 'max' => '一句话创意请写在2000字以内。']),
                Textarea::make('guide.pasted')->label('完整创意')->required()->visible($pasted)->rows(12)->regex('/(*UCP)\S/u')
                    ->placeholder('写下故事背景、人物目标和主要矛盾，保留你希望实现的具体细节。')
                    ->helperText('原样作为原始创意，跳过「主角与开篇」和「冲突与走向」两步。')
                    ->hintAction(self::assistantAction('pasted'))
                    ->validationMessages(['required' => '请粘贴完整创意。', 'regex' => '完整创意不能只包含空白。']),
                Grid::make(2)->schema([
                    NovelForm::genrePackField(),
                    NovelForm::genreField(),
                    NovelForm::storyElementsField(),
                    NovelForm::eraField(),
                ]),
            ],
            'opening' => [
                Text::make(self::LEAVE_BLANK)->color('gray'),
                self::question('protagonist'),
                self::question('situation'),
                self::question('pressure'),
                self::question('desire'),
                self::question('advantage')->visible(fn (): bool => GuidedPremise::hasAdvantage((array) $page->data))
                    ->helperText('重生或穿越的故事会用到。写具体的人、事或手艺，只写「了解未来」不够。'),
            ],
            'conflict' => [
                Text::make(self::LEAVE_BLANK)->color('gray'),
                self::question('opposition'),
                self::question('characters')->rows(4),
                self::question('milestones')->rows(4),
            ],
            'readers' => [
                Text::make('都是选填。结局偏好、目标读者、核心卖点和禁用内容会作为补充创作要求交给模型。')->color('gray'),
                Grid::make(2)->schema([
                    NovelForm::briefField('ending_preference')->columnSpanFull(),
                    NovelForm::briefField('target_readers'),
                    NovelForm::briefField('selling_points'),
                    NovelForm::briefField('forbidden_content')->columnSpanFull(),
                    self::question('preserved')->visible($guided)->rows(4)->columnSpanFull(),
                ]),
            ],
            'style' => [
                NovelForm::styleField(),
                NovelForm::styleIntensity(),
                NovelForm::styleLayers(),
                NovelForm::styleBoosts(),
                NovelForm::briefField('style')->label('文风补充（可选）'),
                NovelForm::styleSampleUpload(),
                NovelForm::briefField('style_sample')->label('文风参考片段（可选）')->rows(5),
            ],
            'production' => [
                Grid::make(3)->schema(NovelForm::lengthFields()),
                ...NovelForm::productionFields(),
            ],
            'launch' => [
                Section::make('预览原始创意')->schema([
                    NovelForm::premiseField()->rows(14)
                        ->helperText(fn (): string => $page->premiseHint())
                        ->hintAction(self::assistantAction('launch')),
                    Callout::make(fn (): string => $page->premiseIsStale() ? '前面的填写改过了，这里还是你之前改好的版本' : '这里用的是改过的版本')
                        ->status(fn (): string => $page->premiseIsStale() ? 'warning' : 'info')
                        ->visible(fn (): bool => $page->premiseWasEdited())
                        ->actions([
                            Action::make('recomposePremise')->label('按前面的填写重新生成')->color('gray')
                                ->requiresConfirmation()->modalHeading('重新生成原始创意')
                                ->modalDescription('这里的内容会换成按前面填写拼出的版本，手改或助手整理的内容不再保留。')
                                ->modalSubmitActionLabel('重新生成')
                                ->action(fn () => $page->recomposePremise()),
                        ]),
                ]),
                Section::make('即将启动')->schema([
                    View::make('filament.resources.novels.partials.launch-summary')
                        ->viewData(fn (Get $get): array => NovelForm::summary($get)),
                ]),
            ],
        ];
        $steps = [];
        foreach (array_keys(self::STEPS) as $key) {
            $step = Step::make(self::STEPS[$key])->key('guide-'.$key, isInheritable: false)->schema($content[$key])
                ->afterValidation(fn () => $page->advanceFrom($key));
            if (in_array($key, self::SPLIT_STEPS, true)) {
                $step->visible($guided);
            }
            $steps[] = $step;
        }

        return $steps;
    }

    private static function question(string $key): Textarea
    {
        [, $label, $hint] = GuidedPremise::QUESTIONS[$key];

        return Textarea::make('guide.'.$key)->label($label)->rows(2)->maxLength(GuidedPremise::ANSWER_LIMIT)->placeholder($hint)
            ->validationMessages(['max' => '这一项请写在2000字以内。']);
    }

    /** 打开现有助手侧栏的「整理创意」。 */
    private static function assistantAction(string $where): Action
    {
        return Action::make('openAssistant_'.$where)->label('用 AI 助手整理')->icon('heroicon-m-sparkles')->action('openPremiseAssistant');
    }
}
