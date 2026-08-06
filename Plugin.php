<?php

namespace App\Vito\Plugins\Kacol24\VitoDropboxChunkPlugin;

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\Plugins\AbstractPlugin;
use App\Plugins\RegisterStorageProvider;
use App\Plugins\RegisterViews;
use App\Vito\Plugins\Kacol24\VitoDropboxChunkPlugin\StorageProviders\Dropbox;

class Plugin extends AbstractPlugin
{
    protected string $name = 'Dropbox Chunked Upload';

    protected string $description = 'Replaces the built-in Dropbox storage provider with upload sessions (chunked), removing the 150MB backup size limit.';

    public function boot(): void
    {
        RegisterViews::make('dropbox-chunk')
            ->path(__DIR__.'/views')
            ->register();

        // Same id as the built-in provider: plugins boot after core
        // providers, so this replaces the handler for all existing
        // Dropbox storage providers and backups.
        RegisterStorageProvider::make(Dropbox::id())
            ->label('Dropbox')
            ->handler(Dropbox::class)
            ->form(
                DynamicForm::make([
                    DynamicField::make('app_key')
                        ->text()
                        ->label('App key'),
                    DynamicField::make('app_secret')
                        ->password()
                        ->label('App secret'),
                ])
            )
            ->register();
    }
}
