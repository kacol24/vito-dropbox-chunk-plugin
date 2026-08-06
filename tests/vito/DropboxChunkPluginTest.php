<?php

use App\Vito\Plugins\Kacol24\VitoDropboxChunkPlugin\Plugin;
use App\Vito\Plugins\Kacol24\VitoDropboxChunkPlugin\SSH\Storage\Dropbox as PluginSshDropbox;
use App\Vito\Plugins\Kacol24\VitoDropboxChunkPlugin\StorageProviders\Dropbox as PluginDropbox;
use Illuminate\Support\Facades\View;

beforeEach(function () {
    // Boot the plugin directly: the test app doesn't run Vito's
    // install/enable machinery, and PluginsServiceProvider loads view
    // namespaces before this boot() runs, so add the namespace manually.
    (new Plugin)->boot();
    View::addNamespace('dropbox-chunk', config('plugins.views')['dropbox-chunk']);
});

it('overrides the dropbox storage provider handler', function () {
    expect(config('storage-provider.providers.dropbox.handler'))
        ->toBe(PluginDropbox::class);
});

it('resolves existing dropbox records to the plugin classes', function () {
    $model = new \App\Models\StorageProvider(['provider' => 'dropbox']);

    expect($model->provider())->toBeInstanceOf(PluginDropbox::class)
        ->and($model->provider()->ssh(new \App\Models\Server))
        ->toBeInstanceOf(PluginSshDropbox::class);
});

it('renders the chunked upload script', function () {
    $script = view('dropbox-chunk::upload', [
        'src' => '/tmp/backup.zip',
        'dest' => '/backups/backup.zip',
        'token' => 'test-token',
    ])->render();

    expect($script)
        ->toContain('upload_session/start')
        ->toContain('upload_session/append_v2')
        ->toContain('upload_session/finish')
        ->toContain("SRC='/tmp/backup.zip'")
        ->toContain("DEST='/backups/backup.zip'")
        ->toContain("TOKEN='test-token'");
});
