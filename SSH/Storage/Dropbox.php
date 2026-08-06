<?php

namespace App\Vito\Plugins\Kacol24\VitoDropboxChunkPlugin\SSH\Storage;

use App\Exceptions\SSHCommandError;
use App\Exceptions\SSHError;
use App\SSH\Storage\Dropbox as BaseDropbox;
use App\StorageProviders\Dropbox as DropboxProvider;
use Illuminate\Support\Facades\Log;
use RuntimeException;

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
                'dest' => $dest,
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
