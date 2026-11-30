<?php

namespace Database\Factories;

use App\Models\Erratum;
use App\Models\Novel;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** 隔离测试用的勘误。
 * @extends Factory<Erratum>
 */
class ErratumFactory extends Factory
{
    /** 第一章写错、从第二章起按更正算。
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['novel_id' => Novel::factory(), 'source_chapter' => 1, 'written' => '县衙账上三十七贯', 'correction' => '县衙账上实为二十七贯，三十七贯是虚账',
            'effective_from' => 2, 'status' => 'active', 'created_by' => User::factory()];
    }
}
