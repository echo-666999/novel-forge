<?php

namespace App\Filament\Resources\Novels\Pages;

use App\Filament\Resources\Novels\NovelResource;
use App\Models\NovelDraft;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;

/** 私有小说书架，创建入口与运行状态集中呈现。 */
class ListNovels extends ListRecords
{
    protected static string $resource = NovelResource::class;

    /** 与侧栏名称一致。 */
    protected static ?string $title = '小说书架';

    /** 创建默认走引导建书，另留快速创建和草稿入口；运行恢复在小说的运行详情页处理。
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('resumeDraft')->label(fn (): string => '继续填写（'.$this->drafts()->count().'）')->color('gray')->icon('heroicon-m-pencil-square')
                ->visible(fn (): bool => NovelResource::canCreate() && $this->drafts()->exists())
                ->modalHeading('建书草稿')->modalDescription('这些草稿还没有创建小说，也没有开始生成。')
                ->modalSubmitAction(false)->modalCancelActionLabel('关闭')
                ->modalContent(fn (): View => view('filament.resources.novels.partials.novel-drafts', ['drafts' => $this->drafts()->latest('updated_at')->latest('id')->get()])),
            CreateAction::make('quickCreate')->label('快速创建')->color('gray'),
            Action::make('create')->label('创建小说')->url(NovelResource::getUrl('guide'))->visible(fn (): bool => NovelResource::canCreate()),
        ];
    }

    /** 删除自己的一份建书草稿。 */
    public function deleteDraft(int $id): void
    {
        abort_unless(NovelResource::canCreate(), 403);
        if ($this->drafts()->whereKey($id)->delete() > 0) {
            Notification::make()->success()->title('草稿已删除')->send();
        }
        if (! $this->drafts()->exists()) {
            $this->unmountAction();
        }
    }

    /** @return Builder<NovelDraft> */
    private function drafts(): Builder
    {
        return NovelDraft::query()->ownedBy(Filament::auth()->id());
    }
}
