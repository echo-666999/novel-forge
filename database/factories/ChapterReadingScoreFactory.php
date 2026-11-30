<?php

namespace Database\Factories;

use App\Models\ChapterReadingScore;
use App\Models\ChapterVersion;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** 隔离测试用的作者评分：各维度 3 分。
 * @extends Factory<ChapterReadingScore>
 */
class ChapterReadingScoreFactory extends Factory
{
    /** 评分绑定一个正文版本及其章节。
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['version_id' => ChapterVersion::factory(), 'chapter_id' => fn (array $a): int => ChapterVersion::findOrFail($a['version_id'])->chapter_id,
            'user_id' => User::factory(), 'scores' => ['payoff' => 3, 'emotion' => 3, 'voice' => 3, 'pacing' => 3, 'style_fit' => 3, 'ai_tone' => 3], 'note' => null];
    }
}
