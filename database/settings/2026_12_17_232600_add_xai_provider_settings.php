<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    /** 新增 Grok（xAI）供应商设置：密钥按本机环境变量现值初始化（加密保存），地址为官方默认值。 */
    public function up(): void
    {
        if (! $this->migrator->exists('providers.xai_api_key')) {
            $this->migrator->addEncrypted('providers.xai_api_key', trim((string) config('ai.providers.xai.key')) ?: null);
        }
        if (! $this->migrator->exists('providers.xai_url')) {
            $this->migrator->add('providers.xai_url', 'https://api.x.ai/v1');
        }
    }

    public function down(): void
    {
        foreach (['xai_api_key', 'xai_url'] as $name) {
            if ($this->migrator->exists("providers.{$name}")) {
                $this->migrator->delete("providers.{$name}");
            }
        }
    }
};
