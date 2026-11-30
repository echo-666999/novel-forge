<?php

namespace App\Models;

use Database\Factories\ErratumFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 一条勘误：旧章写了什么、以后按什么算、从第几章起生效；撤回后不再进入新运行。 */
#[Fillable(['novel_id', 'source_chapter', 'written', 'correction', 'effective_from', 'status', 'created_by'])]
class Erratum extends Model
{
    /** @use HasFactory<ErratumFactory> */
    use HasFactory;

    protected $table = 'errata';

    /** 章号为整数。
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['source_chapter' => 'integer', 'effective_from' => 'integer', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** 所属小说。
     * @return BelongsTo<Novel, $this>
     */
    public function novel(): BelongsTo
    {
        return $this->belongsTo(Novel::class);
    }
}
