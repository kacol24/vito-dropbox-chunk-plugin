# Vito Dropbox Chunked Upload Plugin

Removes the 150MB Dropbox backup limit in [VitoDeploy](https://vitodeploy.com) 4.x.

Vito's built-in Dropbox provider uploads backups with a single
`files/upload` request, which Dropbox caps at 150MB. This plugin overrides
the built-in `dropbox` storage provider so uploads use
[upload sessions](https://www.dropbox.com/developers/documentation/http/documentation#files-upload_session-start):
`start` → 128MB chunked `append_v2` → `finish`. Any file size, streamed
with `dd` — no temp files on the server.

## Install

**Via Vito UI:** Admin → Plugins → Community → search for
`kacol24/vito-dropbox-chunk-plugin` → Install → Enable.

**Manual / local dev:** clone into
`app/Vito/Plugins/Kacol24/VitoDropboxChunkPlugin`, then Admin → Plugins →
Discover → Install → Enable.

No reconfiguration needed: existing Dropbox storage providers and backups
automatically use chunked uploads once the plugin is enabled. Everything
else (OAuth connect flow, download, restore, delete) is inherited from
Vito's built-in provider unchanged.

## Notes

- **Disabling the plugin** silently reverts to the built-in provider and
  its 150MB limit.
- `curl` buffers one chunk (~128MB) in memory on the managed server during
  upload. On very small servers, set `VITO_DROPBOX_CHUNK_SIZE` (bytes,
  multiple of 4194304) in the server's environment to shrink it — this is
  rarely needed.
- No per-chunk retry: a failed chunk fails the backup, same as the built-in
  provider's failed upload.
- Requires VitoDeploy 4.x.

## Development

Run the upload-script self-check (needs bash):

    bash tests/upload-script.test.sh

`tests/vito/DropboxChunkPluginTest.php` is a Pest test meant to be copied
into a Vito checkout's `tests/Unit/` with the plugin installed.
