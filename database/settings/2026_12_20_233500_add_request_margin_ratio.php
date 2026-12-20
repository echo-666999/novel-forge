<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        if (! $this->migrator->exists('general.request_margin_ratio')) {
            $this->migrator->add('general.request_margin_ratio', 0.2);
        }
    }

    public function down(): void
    {
        if ($this->migrator->exists('general.request_margin_ratio')) {
            $this->migrator->delete('general.request_margin_ratio');
        }
    }
};
