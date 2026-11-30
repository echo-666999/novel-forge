<?php

namespace App\Services\Pipeline;

use App\Models\Chapter;
use App\Models\EntityDefinitionVersion;
use App\Models\Novel;
use App\Models\StoryEntity;
use App\Models\StoryEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * 反复出场却没有人物卡的人物：正式事件里作为行动者或对象出现在至少三章、不在作者确认的人物卡里、也没有作者批准的设定版本。
 * 只用职务或称呼当名字的（如"方家管家""州通判"）单独标出。作者补的简卡走实体设定版本，批准后进入以后新运行的上下文。
 */
final class RecurringCharacters
{
    /** 出场至少几章才提示。 */
    public const MIN_CHAPTERS = 3;

    /** 判定"只有称呼没有名字"的职务和称谓词尾。 */
    private const TITLES = '/(管家|通判|知县|知州|县尉|主簿|科长|主任|主管|厂长|经理|老板|老板娘|掌柜|伙计|师傅|大夫|郎中|幕僚|差役|衙役|小厮|丫鬟|嬷嬷|婆子|大娘|大婶|大爷|老头|老太|少年|姑娘|书生|道士|和尚|将军|校尉|使者|门房|账房|车夫|船夫|工头|班长|组长|队长)$/u';

    /** 需要补卡的人物，出场章数多的在前。
     * @return list<array{entity_id: int, name: string, chapters: list<int>, title_only: bool}>
     */
    public function report(Novel $novel): array
    {
        $carded = EntityDefinitionVersion::where('novel_id', $novel->id)->where('status', 'approved')->pluck('entity_id')->all();
        $numbers = Chapter::where('novel_id', $novel->id)->pluck('number', 'id')->all();
        $rows = [];
        foreach (StoryEntity::where('novel_id', $novel->id)->where('type', 'character')->orderBy('id')->get() as $entity) {
            if (($entity->origin['kind'] ?? null) === 'confirmed_setting' || in_array($entity->id, $carded, true)) {
                continue;
            }
            $chapters = StoryEvent::where('novel_id', $novel->id)->where(fn ($query) => $query->where('actor_entity_id', $entity->id)->orWhereJsonContains('payload->target_refs', 'entity-'.$entity->id))
                ->distinct()->pluck('chapter_id')->map(fn (int $id): int => (int) ($numbers[$id] ?? 0))->filter()->sort()->values()->all();
            if (count($chapters) >= self::MIN_CHAPTERS) {
                $rows[] = ['entity_id' => $entity->id, 'name' => $entity->name, 'chapters' => $chapters, 'title_only' => preg_match(self::TITLES, $entity->name) === 1];
            }
        }
        usort($rows, fn (array $a, array $b): int => count($b['chapters']) <=> count($a['chapters']));

        return $rows;
    }

    /** 作者补简卡：真名记为别名（实体名称是稳定身份，不改名），欲望、小习惯、代表台词写进特征，提交候选并立即以作者身份批准。
     * @param  array{real_name?: ?string, description: string, desire: string, quirks: list<string>, voice_samples: list<string>}  $card
     */
    public function addCard(Novel $novel, int $entityId, User $author, array $card): EntityDefinitionVersion
    {
        $entity = StoryEntity::where('novel_id', $novel->id)->where('type', 'character')->findOrFail($entityId);
        $definitions = app(EntityDefinitions::class);
        $current = $definitions->effective($entity, $novel->chapters_done + 1);
        $realName = trim((string) ($card['real_name'] ?? ''));
        $aliases = array_values(array_unique([...($current['aliases'] ?? []), ...($realName === '' || $realName === $entity->name ? [] : [$realName])]));
        $traits = implode("\n", array_filter([
            '欲望：'.trim($card['desire']),
            $card['quirks'] === [] ? null : '小习惯：'.implode('；', array_map('trim', $card['quirks'])),
            $card['voice_samples'] === [] ? null : '代表台词：'.implode(' / ', array_map('trim', $card['voice_samples'])),
            $realName === '' ? null : '名字：'.$realName.'（正文里称呼他时用这个名字，不只用"'.$entity->name.'"）',
        ]));
        $definition = ['name' => $entity->name, 'type' => 'character', 'aliases' => $aliases, 'description' => trim($card['description']), 'traits' => $traits, 'rules' => '',
            'scope' => '作者补的人物简卡：反复出场的人物，说话和行为按此卡，名字统一', 'relationships' => []];
        $reason = '补人物简卡（出场多章仍无人物卡）';

        return DB::transaction(function () use ($novel, $entity, $author, $definition, $reason, $definitions): EntityDefinitionVersion {
            $candidate = $definitions->propose($novel->id, $author, $definition, $reason, $entity->id,
                EntityDefinitionVersion::where('novel_id', $novel->id)->where('entity_id', $entity->id)->whereNotIn('id', EntityDefinitionVersion::whereNotNull('parent_id')->select('parent_id'))->latest('id')->value('id'));

            return $definitions->approve($novel->id, $candidate->id, $author, $reason, true);
        });
    }
}
