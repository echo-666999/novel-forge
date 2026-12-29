<?php

namespace App\Filament\Resources\Novels\Pages;

use App\Enums\GenerationMode;
use App\Enums\Stage;
use App\Enums\StageStatus;
use App\Filament\Resources\Novels\NovelResource;
use App\Filament\Resources\Novels\Schemas\SettingConfirmationForm;
use App\Models\RequirementVersion;
use App\Services\Pipeline\ConfirmSettingService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** 设定确认独立成页：完整候选表单不再塞进弹窗，避免一次注入过大的修订界面。 */
class ConfirmSettingVersion extends Page
{
    use InteractsWithRecord;

    /** 归属于小说的权限与面包屑。 */
    protected static string $resource = NovelResource::class;

    /** 不进入子导航，从概览或设定版本进入。 */
    protected static bool $shouldRegisterNavigation = false;

    /** 页面标题与原来的确认按钮一致。 */
    protected static ?string $title = '审阅并保存确认版本';

    /** 表单状态只由本页填写和提交。 */
    public ?array $data = [];

    /** 没有可确认的真实设定时不能打开本页。 */
    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        abort_unless(NovelResource::canView($this->getRecord()), 403);
        if ($this->getRecord()->isPreparing()) {
            $this->redirect(NovelResource::getUrl('prepare', ['record' => $this->getRecord()]));

            return;
        }
        abort_unless($this->canConfirm(), 403);
        $this->form->fill(app(ConfirmSettingService::class)->draft($this->getRecord()));
    }

    /** 覆盖待办、受影响大纲和完整修订表单。 */
    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            TextEntry::make('coverage')->label('要求覆盖待办')->state(function (): string {
                $latest = RequirementVersion::where('novel_id', $this->getRecord()->id)->whereIn('id', RequirementVersion::selectRaw('MAX(id)')->where('novel_id', $this->getRecord()->id)->groupBy('requirement_key'))->get();

                return $latest->isEmpty() ? '尚未登记覆盖矩阵，不能据此认定无缺失。' : $latest->whereIn('status', ['unresolved', 'conflict'])->map(fn ($r): string => '#'.$r->id.' '.$r->description)->implode("\n");
            }),
            TextEntry::make('impact')->label('已有大纲（不会自动替换）')->state(fn (): string => $this->getRecord()->outlinePlans()->pluck('id')->implode('、') ?: '尚无'),
            ...SettingConfirmationForm::components(),
        ]);
    }

    /** 表单和底部保存，长页改完不必回到页顶。 */
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedSchema::make('form'),
            Actions::make([
                Action::make('saveBottom')->label('保存确认版本')->action('save'),
            ]),
        ]);
    }

    /** 保存另存确认版本；返回设定版本继续查看。 */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('save')->label('保存确认版本')->action('save'),
            Action::make('back')->label('返回设定版本')->color('gray')->url(fn (): string => NovelResource::getUrl('blueprints', ['record' => $this->getRecord()])),
        ];
    }

    /** 确认与付费启动分离，不改写原始候选，也不调用模型。 */
    public function save(): void
    {
        abort_unless($this->canConfirm(), 403);
        $data = $this->form->getState();
        try {
            $confirmation = app(ConfirmSettingService::class)->confirm($this->getRecord(), Filament::auth()->user(), $data);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['setting' => '设定结构或必填内容不完整，请检查后再确认。']);
        }
        Notification::make()->success()->title('设定版本已确认')->body('确认编号：'.$confirmation->id.'。尚未调用模型，请另行点击“生成大纲”。')->send();
        $this->redirect(NovelResource::getUrl('blueprints', ['record' => $this->getRecord()]));
    }

    /** 仅成功的真实设定且尚未建立大纲时允许确认。 */
    private function canConfirm(): bool
    {
        $novel = $this->getRecord();

        return $novel->generation_mode === GenerationMode::SettingReal && ! $novel->isPreparing() && ! $novel->outlinePlans()->exists()
            && $novel->stages()->where('stage', Stage::Setting->value)->where('status', StageStatus::Completed->value)->exists();
    }
}
