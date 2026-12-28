<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        foreach (['contact_email', 'contact_phone', 'house_rules_url', 'privacy_policy_url'] as $name) {
            $this->migrator->add("pricing.{$name}", '');
        }
    }

    public function down(): void
    {
        foreach (['contact_email', 'contact_phone', 'house_rules_url', 'privacy_policy_url'] as $name) {
            $this->migrator->deleteIfExists("pricing.{$name}");
        }
    }
};
