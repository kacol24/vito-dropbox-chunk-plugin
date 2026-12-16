<?php

namespace App\Vito\Plugins\Kacol24\VitoDropboxChunkPlugin\SSH\Storage;

use App\Exceptions\SSHCommandError;
use App\Exceptions\SSHError;
use App\Models\BackupFile;
use App\Models\Server;
use App\SSH\Storage\Dropbox as BaseDropbox;
use App\StorageProviders\Dropbox as DropboxProvider;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Prefixes every Dropbox path with `<server-name-slug>-<server-id>`, so backups
 * from different servers no longer share a Dropbox folder.
 *
 * Decisions:
 * - The prefix is the slug of the server name plus the server id: readable
 *   Dropbox folders, and the id means two servers with the same name never
 *   collide. An empty slug falls back to `server-<id>`.
 * - Renaming a server changes the slug part and orphans its earlier files;
 *   accepted.
 * - Same-server collisions are not handled: the same folder name in the same
 *   run second still conflicts. Workaround: stagger schedules with a Custom
 *   cron, since Vito's Daily/Weekly/Monthly presets all fire at `00:00`.
 * - No fallback to the old unprefixed paths (owner's decision); files uploaded
 *   before this change can no longer be restored or deleted by Vito.
 * - download() takes the prefix from the backup's own server, because database
 *   restore passes the target server's SSH. The lookup is by file name plus
 *   storage; it prefers the match whose backup server is the SSH server, else
 *   the newest, so two same-named backups in one second on different servers
 *   can still resolve to the wrong server when restoring onto a third one (same
 *   limit as core's naming); with no match it falls back to the SSH server.
 * - upload(), download() and delete() must stay in step: core recomputes the
 *   same path for restore and retention delete, so all three apply the prefix.
 */
class Dropbox extends BaseDropbox
{
    /**
     * Uploads via a Dropbox upload session (chunked) instead of the
     * single-request files/upload, which is capped at 150MB.
     *
     * @throws SSHError
     */
    public function upload(string $src, string $dest): array
    {
        $upload = $this->server->ssh()->exec(
            view('dropbox-chunk::upload', [
                'src' => $src,
                'dest' => $this->remotePath($dest),
                'token' => $this->token(),
            ]),
            'upload-to-dropbox'
        );

        $data = json_decode($upload, true);

        if (! is_array($data) || isset($data['error'])) {
            Log::error('Failed to upload to Dropbox', ['output' => $upload]);
            throw new SSHCommandError('Failed to upload to Dropbox');
        }

        return [
            'size' => $data['size'] ?? null,
        ];
    }

    public function download(string $src, string $dest): void
    {
        parent::download($this->remotePath($src, $this->backupServer($src)), $dest);
    }

    public function delete(string $src): void
    {
        parent::delete($this->remotePath($src));
    }

    private function backupServer(string $src): Server
    {
        $name = preg_replace('/\.(tar|sql)\.gz$/', '', basename($src));

        $files = BackupFile::query()
            ->where('name', $name)
            ->whereHas('backup', fn ($q) => $q->where('storage_id', $this->storageProvider->id))
            ->with('backup.server')
            ->latest('id')
            ->get();

        $file = $files->first(fn ($f) => $f->backup->server_id === $this->server->id) ?? $files->first();

        return $file?->backup->server ?? $this->server;
    }

    private function remotePath(string $path, ?Server $server = null): string
    {
        $server ??= $this->server;
        $slug = Str::slug($server->name);
        $prefix = ($slug === '' ? 'server' : $slug).'-'.$server->id;

        return '/'.$prefix.'/'.ltrim($path, '/');
    }

    // Parent's accessToken() is private, so replicate it here.
    private function token(): string
    {
        $provider = $this->storageProvider->provider();

        if (! $provider instanceof DropboxProvider) {
            throw new RuntimeException('Storage provider is not Dropbox.');
        }

        return $provider->accessToken();
    }
}
