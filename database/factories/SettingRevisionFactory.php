<?php

namespace Database\Factories;

use App\Models\Novel;
use App\Models\SettingRevision;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SettingRevision> */
class SettingRevisionFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'novel_id' => Novel::factory(), 'user_id' => User::factory(), 'status' => 'pending',
            'feedback' => '把节奏改快一些。', 'parts' => ['tone'], 'model' => 'gpt-6.1-terra',
            'input' => [], 'base_setting' => [],
        ];
    }
}
