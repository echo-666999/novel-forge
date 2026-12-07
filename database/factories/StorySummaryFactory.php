<?php

namespace Database\Factories;

use App\Models\Novel;
use App\Models\StorySummary;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<StorySummary> */
class StorySummaryFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['novel_id' => Novel::factory(), 'scope' => 'unit', 'start_chapter' => 1, 'end_chapter' => 10, 'title' => '第一单元',
            'summary' => '主角保住了名额，摆起了卤菜摊。', 'ending_state' => '摊子站稳，后妈开始盯上她。', 'carry_over' => ['钱有福还在找把柄'],
            'source_hash' => str_repeat('a', 64), 'model' => 'gpt-4.1', 'created_at' => now()];
    }

    /** 卷摘要。 */
    public function volume(): static
    {
        return $this->state(['scope' => 'volume', 'title' => '第一卷']);
    }
}
