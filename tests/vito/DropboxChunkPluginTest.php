<?php

use App\Facades\SSH;
use App\Vito\Plugins\Kacol24\VitoDropboxChunkPlugin\Plugin;
use App\Vito\Plugins\Kacol24\VitoDropboxChunkPlugin\SSH\Storage\Dropbox as PluginSshDropbox;
use App\Vito\Plugins\Kacol24\VitoDropboxChunkPlugin\StorageProviders\Dropbox as PluginDropbox;
use Illuminate\Support\Facades\Http;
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

it('uploads via SSH and returns the response size', function () {
    Http::fake([
        '*oauth2/token' => Http::response([
            'access_token' => 'fresh-access',
            'expires_in' => 14400,
        ]),
    ]);
    SSH::fake('{"name":"backup.zip","path_lower":"/backups/backup.zip","size":123456}');

    $storageProvider = \App\Models\StorageProvider::factory()->dropbox()->create();
    $storage = $storageProvider->provider()->ssh($this->server);

    expect($storage->upload('/tmp/backup.zip', '/backups/backup.zip'))
        ->toBe(['size' => 123456]);
});

it('throws SSHCommandError when dropbox returns an error', function () {
    Http::fake([
        '*oauth2/token' => Http::response([
            'access_token' => 'fresh-access',
            'expires_in' => 14400,
        ]),
    ]);
    SSH::fake('{"error_summary":"path/conflict/file/","error":{".tag":"path"}}');

    $storageProvider = \App\Models\StorageProvider::factory()->dropbox()->create();
    $storage = $storageProvider->provider()->ssh($this->server);

    expect(fn () => $storage->upload('/tmp/backup.zip', '/backups/backup.zip'))
        ->toThrow(\App\Exceptions\SSHCommandError::class);
});
