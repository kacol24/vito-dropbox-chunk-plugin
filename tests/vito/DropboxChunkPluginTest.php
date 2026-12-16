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

// Builds the plugin SSH storage for a server with the given name; the fake
// answers the upload script with a valid Dropbox response.
function dropboxChunkPrefixedStorage(string $name): PluginSshDropbox
{
    Http::fake([
        '*oauth2/token' => Http::response([
            'access_token' => 'fresh-access',
            'expires_in' => 14400,
        ]),
    ]);
    SSH::fake('{"name":"x","size":1}');

    test()->server->name = $name;

    return \App\Models\StorageProvider::factory()->dropbox()->create()
        ->provider()->ssh(test()->server);
}

it('prefixes the upload destination with the server slug and id', function () {
    $storage = dropboxChunkPrefixedStorage('Web Server 01');

    $storage->upload('/tmp/backup.tar.gz', '/app/app-20261213000007.tar.gz');

    SSH::assertExecutedContains("DEST='/web-server-01-{$this->server->id}/app/app-20261213000007.tar.gz'");
});

it('prefixes the download source with the server slug and id', function () {
    $storage = dropboxChunkPrefixedStorage('Web Server 01');

    $storage->download('/app/app-20261213000007.tar.gz', '/home/vito/x.tar.gz');

    SSH::assertExecutedContains('/web-server-01-'.$this->server->id.'/app/app-20261213000007.tar.gz');
    SSH::assertExecutedContains('/home/vito/x.tar.gz');
});

it('prefixes the delete path with the server slug and id', function () {
    $storage = dropboxChunkPrefixedStorage('Web Server 01');

    // Core 4.3.0 deletes over SSH (ssh.storage.dropbox.delete-file).
    $storage->delete('/app/old.tar.gz');

    SSH::assertExecutedContains('/web-server-01-'.$this->server->id.'/app/old.tar.gz');
});

it('slugs names with spaces, capitals and slashes', function () {
    $storage = dropboxChunkPrefixedStorage('EU / Web 01');

    $storage->upload('/tmp/backup.tar.gz', '/app/x.tar.gz');

    SSH::assertExecutedContains("DEST='/eu-web-01-{$this->server->id}/app/x.tar.gz'");
});

it('falls back to server-<id> when the name slugs to nothing', function () {
    $storage = dropboxChunkPrefixedStorage('!!!');

    $storage->upload('/tmp/backup.tar.gz', '/app/x.tar.gz');

    SSH::assertExecutedContains("DEST='/server-{$this->server->id}/app/x.tar.gz'");
});

it('keeps exactly one slash after the prefix', function () {
    $storage = dropboxChunkPrefixedStorage('Web Server 01');

    $storage->upload('/tmp/backup.tar.gz', 'app/x.tar.gz');
    SSH::assertExecutedContains("DEST='/web-server-01-{$this->server->id}/app/x.tar.gz'");

    $storage->upload('/tmp/backup.tar.gz', '//app/y.tar.gz');
    SSH::assertExecutedContains("DEST='/web-server-01-{$this->server->id}/app/y.tar.gz'");
});

it('gives servers whose names slug the same different prefixes', function () {
    $storage = dropboxChunkPrefixedStorage('Web 01');
    $firstId = $this->server->id;

    $storage->upload('/tmp/backup.tar.gz', '/app/x.tar.gz');
    SSH::assertExecutedContains("DEST='/web-01-{$firstId}/app/x.tar.gz'");

    // Same storage object, a different server (same slug, other id).
    $this->server->name = 'web-01';
    $this->server->id = $firstId + 1;

    $storage->upload('/tmp/backup.tar.gz', '/app/x.tar.gz');
    SSH::assertExecutedContains('DEST=\'/web-01-'.($firstId + 1).'/app/x.tar.gz\'');
});

// Assumptions (no Vito checkout to verify): Server and StorageProvider
// factories work with these overrides; Backup/BackupFile columns are as below.
function dropboxChunkBackupFor(\App\Models\Server $owner, \App\Models\StorageProvider $storage, string $name): void
{
    $backup = \App\Models\Backup::forceCreate([
        'type' => 'file',
        'server_id' => $owner->id,
        'storage_id' => $storage->id,
        'database_id' => null,
        'path' => '/home/vito/app',
        'interval' => '0 0 * * *',
        'keep_backups' => 7,
        'status' => 'running',
    ]);

    \App\Models\BackupFile::forceCreate([
        'backup_id' => $backup->id,
        'name' => $name,
        'size' => 1,
        'status' => 'created',
    ]);
}

it('downloads from the backup server prefix when restoring onto another server', function () {
    Http::fake(['*oauth2/token' => Http::response(['access_token' => 'fresh-access', 'expires_in' => 14400])]);
    SSH::fake('{"name":"x","size":1}');

    $serverA = $this->server;
    $serverA->update(['name' => 'Web A']);
    $serverB = \App\Models\Server::factory()->create([
        'name' => 'Web B',
        'project_id' => $serverA->project_id,
    ]);
    $storageProvider = \App\Models\StorageProvider::factory()->dropbox()->create();
    dropboxChunkBackupFor($serverA, $storageProvider, 'app-20261213000007');

    // Restore onto server B: core passes B's SSH, the path must stay under A.
    $storageProvider->provider()->ssh($serverB)
        ->download('/app/app-20261213000007.tar.gz', '/home/vito/x.tar.gz');

    SSH::assertExecutedContains('/web-a-'.$serverA->id.'/app/app-20261213000007.tar.gz');
});

it('prefers the SSH server own backup when two servers have a same-named file', function () {
    Http::fake(['*oauth2/token' => Http::response(['access_token' => 'fresh-access', 'expires_in' => 14400])]);
    SSH::fake('{"name":"x","size":1}');

    $serverA = $this->server;
    $serverA->update(['name' => 'Web A']);
    $serverB = \App\Models\Server::factory()->create([
        'name' => 'Web B',
        'project_id' => $serverA->project_id,
    ]);
    $storageProvider = \App\Models\StorageProvider::factory()->dropbox()->create();
    dropboxChunkBackupFor($serverA, $storageProvider, 'app-20261213000007');
    dropboxChunkBackupFor($serverB, $storageProvider, 'app-20261213000007'); // newest id

    SSH::fake('{"name":"x","size":1}');
    $storageProvider->provider()->ssh($serverA)
        ->download('/app/app-20261213000007.tar.gz', '/home/vito/x.tar.gz');
    SSH::assertExecutedContains('/web-a-'.$serverA->id.'/app/app-20261213000007.tar.gz');

    SSH::fake('{"name":"x","size":1}'); // fresh fake: B's assertion must come from B's call only
    $storageProvider->provider()->ssh($serverB)
        ->download('/app/app-20261213000007.tar.gz', '/home/vito/y.tar.gz');
    SSH::assertExecutedContains('/web-b-'.$serverB->id.'/app/app-20261213000007.tar.gz');
});

it('falls back to the SSH server prefix when no backup file matches', function () {
    $storage = dropboxChunkPrefixedStorage('Web Server 01');

    $storage->download('/app/app-20990101000000.tar.gz', '/home/vito/x.tar.gz');

    SSH::assertExecutedContains('/web-server-01-'.$this->server->id.'/app/app-20990101000000.tar.gz');
});
