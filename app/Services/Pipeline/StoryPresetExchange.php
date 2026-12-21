<?php

namespace App\Services\Pipeline;

use App\Models\StoryPreset;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/** 题材与文风的 JSON 导入导出。已有同键跳过，导入项一律算自建。 */
final class StoryPresetExchange
{
    /** 全部预设，按类别和编号。
     * @return array{version: int, presets: list<array{kind: string, key: string, name: string, description: ?string, content: array<string, mixed>, disabled: bool, priority: int}>}
     */
    public function document(): array
    {
        $presets = StoryPreset::query()->orderBy('kind')->orderBy('id')->get()->map(fn (StoryPreset $preset): array => [
            'kind' => $preset->kind,
            'key' => $preset->key,
            'name' => $preset->name,
            'description' => $preset->description,
            'content' => StoryProfile::normalize($preset->kind, $preset->content ?? []),
            'disabled' => $preset->disabled_at !== null,
            'priority' => (int) $preset->priority,
        ])->all();

        return ['version' => 1, 'presets' => $presets];
    }

    /** 导入版本 1 的预设列表。空列表合法。同类别同标识已存在则跳过，不覆盖。
     * @return array{created: int, skipped: int}
     */
    public function import(mixed $document): array
    {
        $document = $this->decode($document);

        return DB::transaction(function () use ($document): array {
            $created = 0;
            $skipped = 0;
            foreach ($document['presets'] as $row) {
                if (! is_array($row)) {
                    throw new InvalidArgumentException('预设列表里有一项不是对象');
                }
                [$kind, $key] = $this->identity($row);
                if (StoryPreset::query()->where('kind', $kind)->where('key', $key)->exists()) {
                    $skipped++;

                    continue;
                }
                StoryPreset::query()->create([
                    'kind' => $kind,
                    'key' => $key,
                    'name' => $this->name($row),
                    'description' => $this->description($row),
                    'content' => StoryProfile::normalize($kind, $this->content($row)),
                    'is_builtin' => false,
                    'version' => 1,
                    'priority' => $this->priority($row['priority'] ?? 0),
                    'disabled_at' => ($row['disabled'] ?? false) === true ? now() : null,
                ]);
                $created++;
            }

            return ['created' => $created, 'skipped' => $skipped];
        });
    }

    /** @return array{version: int, presets: list<mixed>} */
    private function decode(mixed $document): array
    {
        if (is_string($document)) {
            try {
                $document = json_decode($document, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new InvalidArgumentException('预设文件不是合法的 JSON');
            }
        }
        if (! is_array($document) || ($document['version'] ?? null) !== 1 || ! isset($document['presets']) || ! is_array($document['presets']) || ! array_is_list($document['presets'])) {
            throw new InvalidArgumentException('预设文件须是版本 1，并带有预设列表');
        }

        return $document;
    }

    /** @param  array<string, mixed>  $row
     * @return array{0: string, 1: string}
     */
    private function identity(array $row): array
    {
        $kind = $row['kind'] ?? null;
        $key = $row['key'] ?? null;
        if (! is_string($kind) || ! array_key_exists($kind, StoryPreset::KINDS)) {
            throw new InvalidArgumentException('预设类别不合法');
        }
        if (! is_string($key) || preg_match('/\A[a-z][a-z0-9_]{1,63}\z/', $key) !== 1) {
            throw new InvalidArgumentException('标识用小写字母开头，只含小写字母、数字和下划线');
        }

        return [$kind, $key];
    }

    /** @param  array<string, mixed>  $row */
    private function name(array $row): string
    {
        $name = is_string($row['name'] ?? null) ? trim($row['name']) : '';
        if ($name === '' || mb_strlen($name) > 64) {
            throw new InvalidArgumentException('名称须为 1 到 64 个字');
        }

        return $name;
    }

    /** @param  array<string, mixed>  $row */
    private function description(array $row): ?string
    {
        if (! array_key_exists('description', $row) || $row['description'] === null || $row['description'] === '') {
            return null;
        }
        if (! is_string($row['description']) || mb_strlen($row['description']) > 255) {
            throw new InvalidArgumentException('一句话说明不得超过 255 个字');
        }

        return $row['description'];
    }

    /** @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function content(array $row): array
    {
        if (! array_key_exists('content', $row) || $row['content'] === null) {
            return [];
        }
        if (! is_array($row['content'])) {
            throw new InvalidArgumentException('预设内容格式不正确');
        }

        return $row['content'];
    }

    /** 缺省为 0。超出 0 到 1000 的整数收进这个范围。 */
    private function priority(mixed $value): int
    {
        if (is_string($value) && preg_match('/\A\d+\z/', $value) === 1) {
            $value = (int) $value;
        }
        if (! is_int($value)) {
            throw new InvalidArgumentException('排序权重须是 0 到 1000 的整数');
        }

        return max(0, min(1000, $value));
    }
}
