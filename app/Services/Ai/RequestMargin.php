<?php

namespace App\Services\Ai;

use App\Settings\GeneralSettings;

/** 请求余量：在基准输出 Token 上按比例上浮，并保证章节请求额度至少留出同样比例的空位。顶到调用方给出的天花板后不再增加。 */
final class RequestMargin
{
    /** 建议余量。通用设置缺失或超出 0～1 时用这个值。 */
    public const DEFAULT_RATIO = 0.2;

    /** 当前余量比例。 */
    public static function ratio(): float
    {
        $ratio = app(GeneralSettings::class)->request_margin_ratio;

        return $ratio >= 0 && $ratio <= 1 ? $ratio : self::DEFAULT_RATIO;
    }

    /** 基准 Token 上浮后不超过天花板。基准已经顶满时保持原值。 */
    public static function tokens(int $base, int $ceiling): int
    {
        if ($base < 1 || $ceiling < $base) {
            return $base;
        }

        return min($ceiling, max($base, (int) ceil($base * (1 + self::ratio()))));
    }

    /** 章节请求额度里预留的空位。比例为 0 时仍保留原来的 1 次空位。 */
    public static function spare(int $base): int
    {
        return max(1, (int) ceil(max(0, $base) * self::ratio()));
    }
}
