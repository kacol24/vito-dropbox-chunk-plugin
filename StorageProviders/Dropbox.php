<?php

namespace App\Vito\Plugins\Kacol24\VitoDropboxChunkPlugin\StorageProviders;

use App\Models\Server;
use App\SSH\Storage\Storage;
use App\StorageProviders\Dropbox as BaseDropbox;
use App\Vito\Plugins\Kacol24\VitoDropboxChunkPlugin\SSH\Storage\Dropbox as DropboxStorage;

class Dropbox extends BaseDropbox
{
    public function ssh(Server $server): Storage
    {
        return new DropboxStorage($server, $this->storageProvider);
    }
}
