<?php

namespace Database\Factories;

use App\Models\Novel;
use App\Models\VolumePlanReview;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<VolumePlanReview> */
class VolumePlanReviewFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'novel_id' => Novel::factory(), 'volume_start' => 1, 'volume_end' => 10, 'title' => '第一卷', 'status' => 'proposed',
            'differences' => ['实际结局和粗卷纲不同'], 'adjustments' => [],
            'source_hash' => str_repeat('a', 64), 'model' => 'deepseek-flash',
        ];
    }
}
