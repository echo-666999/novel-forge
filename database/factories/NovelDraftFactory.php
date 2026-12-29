<?php

namespace Database\Factories;

use App\Models\NovelDraft;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<NovelDraft> */
class NovelDraftFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(), 'title' => '归舟录', 'step' => 'idea',
            'answers' => ['title' => '归舟录', 'guide' => ['mode' => 'guided', 'idea' => '守灯人每晚收到未来的来信。']],
            'composed_premise' => null,
        ];
    }
}
