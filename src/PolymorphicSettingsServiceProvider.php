<?php

namespace SiteSource\PolymorphicSettings;

use SiteSource\PolymorphicSettings\Commands\InstallCommand;
use SiteSource\PolymorphicSettings\Commands\PurgeCacheCommand;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class PolymorphicSettingsServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('polymorphic-settings')
            ->hasConfigFile()
            ->hasMigration('create_polymorphic_settings_table')
            ->hasCommands([InstallCommand::class, PurgeCacheCommand::class]);
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(PolymorphicSettings::class);
        $this->app->alias(PolymorphicSettings::class, 'polymorphic-settings');
    }
}
