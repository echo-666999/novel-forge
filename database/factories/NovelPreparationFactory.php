<?php

namespace Database\Factories;

use App\Models\Novel;
use App\Models\NovelPreparation;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<NovelPreparation> */
class NovelPreparationFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'novel_id' => Novel::factory(), 'user_id' => User::factory(), 'step' => 'generate',
            'draft' => ['answers' => ['title' => '归舟录', 'guide' => ['mode' => 'guided', 'idea' => '守灯人每晚收到未来的来信。']], 'composed_premise' => null],
            'review' => null, 'launched_at' => null,
        ];
    }
}
