<?php

namespace App\Filament\Resources\Novels\Schemas;

use App\Filament\Resources\Novels\Pages\GuidedCreateNovel;
use App\Services\Pipeline\GuidedPremise;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Components\Wizard\Step;

/** 引导建书的步骤。题材、文风、篇幅、模型和确认摘要与快速创建共用；生产方式和评审严格度留到确认开书时选。 */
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
        'production' => '篇幅与模型',
        'launch' => '生成设定',
    ];

    /** 整段粘贴时跳过的步骤。 */
    public const SPLIT_STEPS = ['opening', 'conflict'];

    private const LEAVE_BLANK = '没想好的可以留空，交给 AI 在生成设定时起草。也可以点输入框旁的「AI 生成」，按已填内容写这一项；框里已有的文字会被替换。每次生成都会调用模型并产生费用。';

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
                NovelForm::titleField()->helperText('开始生成设定前都能回来改，之后不能再改。'),
                Radio::make('guide.mode')->label('填写方式')->inline()->required()->live()->default(GuidedPremise::GUIDED)
                    ->options([GuidedPremise::GUIDED => '按问题一步步填', GuidedPremise::PASTE => '直接粘贴完整创意']),
                self::question('idea')->required()->visible($guided)->rows(3)
                    ->hintAction(self::assistantAction('idea'))
                    ->validationMessages(['required' => '请先写一句话创意。', 'max' => '一句话创意请写在2000字以内。']),
                Textarea::make('guide.pasted')->label('完整创意')->required()->visible($pasted)->rows(12)->regex('/(*UCP)\S/u')
                    ->placeholder('写下故事背景、人物目标和主要矛盾，保留你希望实现的具体细节。')
                    ->helperText('原样作为原始创意，跳过「主角与开篇」和「冲突与走向」两步。点「AI 生成」会按书名和题材起草一版，并替换框里已有的文字。')
                    ->hintActions([self::generateAction('pasted'), self::assistantAction('pasted')])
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
                Text::make('都是选填。结局偏好、目标读者、核心卖点和禁用内容会作为补充创作要求交给模型。点输入框旁的「AI 生成」会按已填内容写这一项，并替换框里已有的文字。')->color('gray'),
                Grid::make(2)->schema([
                    NovelForm::briefField('ending_preference')->columnSpanFull()->hintAction(self::generateAction('ending_preference')),
                    NovelForm::briefField('target_readers')->hintAction(self::generateAction('target_readers')),
                    NovelForm::briefField('selling_points')->hintAction(self::generateAction('selling_points')),
                    NovelForm::briefField('forbidden_content')->columnSpanFull()->hintAction(self::generateAction('forbidden_content')),
                    self::question('preserved')->visible($guided)->rows(4)->columnSpanFull(),
                ]),
            ],
            'style' => [
                NovelForm::styleField(),
                NovelForm::styleIntensity(),
                NovelForm::styleLayers(),
                NovelForm::styleBoosts(),
                NovelForm::briefField('style')->label('文风补充（可选）')->hintAction(self::generateAction('style')),
                NovelForm::styleSampleUpload(),
                NovelForm::briefField('style_sample')->label('文风参考片段（可选）')->rows(5)->hintAction(self::generateAction('style_sample')),
            ],
            'production' => [
                Grid::make(3)->schema(NovelForm::lengthFields()),
                ...array_slice(NovelForm::productionFields(), 1, 2),
                Text::make('生产方式和评审严格度在审定设定和大纲之后、确认开书时再选。')->color('gray'),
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
                Section::make('即将生成设定')->schema([
                    View::make('filament.resources.novels.partials.launch-summary')
                        ->viewData(fn (Get $get): array => self::summary($get)),
                    Checkbox::make('accept_setting_request')->label('我确认调用模型生成设定并产生费用。')->accepted()
                        ->validationMessages(['accepted' => '请先勾选确认，再开始生成设定。']),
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

    /** 沿用快速创建的摘要，换成筹备流程的说明。
     * @return array{groups: list<array{title: string, rows: list<array{label: string, value: string, note?: string}>}>, notice: string}
     */
    private static function summary(Get $get): array
    {
        $summary = NovelForm::summary($get, preparing: true);
        $summary['groups'][1]['title'] = '模型与预算';
        $summary['groups'][2]['title'] = '本次生成';
        $summary['groups'][2]['rows'][0]['value'] = '只发送1次设定请求。之后依次回答待确认问题、审定设定、全书大纲和开头章纲，每次调用模型前都会先问你。';
        $summary['groups'][2]['rows'][] = ['label' => '之后', 'value' => '生成成功的设定不能重新生成。要大改创意或篇幅，只能另起一份筹备。'];
        $summary['notice'] = '点「开始生成设定」后会调用模型并产生费用。所有请求和失败都会记录在筹备页右上角的「费用明细」。';

        return $summary;
    }

    private static function question(string $key): Textarea
    {
        [, $label, $hint] = GuidedPremise::QUESTIONS[$key];

        return Textarea::make('guide.'.$key)->label($label)->rows(2)->maxLength(GuidedPremise::ANSWER_LIMIT)->placeholder($hint)
            ->hintAction(self::generateAction($key))
            ->validationMessages(['max' => '这一项请写在2000字以内。']);
    }

    /** 按已填内容起草这一项，并写回输入框。 */
    private static function generateAction(string $field): Action
    {
        return Action::make('generateField_'.$field)->label('AI 生成')->icon('heroicon-m-sparkles')
            ->action(fn (GuidedCreateNovel $livewire) => $livewire->generateField($field));
    }

    /** 打开现有助手侧栏的「整理创意」。 */
    private static function assistantAction(string $where): Action
    {
        return Action::make('openAssistant_'.$where)->label('用 AI 助手整理')->icon('heroicon-m-sparkles')->action('openPremiseAssistant');
    }
}
