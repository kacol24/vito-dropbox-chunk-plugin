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
else (the OAuth connect flow) is inherited from Vito's built-in provider
unchanged. Upload, download, delete and restore all apply the server-name
path prefix described in the notes below.

## Notes

- **Disabling the plugin** silently reverts to the built-in provider and
  its 150MB limit. Vito then looks for files at the old unprefixed paths, so
  backups made while the plugin was on can't be restored or deleted by Vito
  until the plugin is enabled again.
- `curl` buffers one chunk (~128MB) in memory on the managed server during
  upload. On very small servers, set `VITO_DROPBOX_CHUNK_SIZE` (bytes,
  multiple of 4194304) in the server's environment to shrink it — this is
  rarely needed.
- No per-chunk retry: a failed chunk fails the backup, same as the built-in
  provider's failed upload.
- **Paths are prefixed with the server name.** Backups are stored at
  `/<server-slug>-<server-id>/<folder>/<name>.tar.gz`, so servers no longer
  share one Dropbox folder. It applies to every backup this plugin handles,
  file and database backups alike.
- The prefix is the slugged server name plus the server id (e.g.
  `/web-server-01-7/`), or `server-<id>` if the name slugs to nothing. The id
  keeps servers with the same or similar names apart.
- Renaming a server in Vito orphans that server's earlier files: the slug part
  of the prefix changes, new backups go under the new prefix, and Vito can no
  longer find the old ones.
- Files uploaded before this version, file and database backups alike, stay at
  their old paths. Vito can no longer restore or delete them; move or remove
  them in Dropbox by hand.
- Retention does not clean up files orphaned by a rename or by upgrading, so
  they pile up in Dropbox until removed by hand.
- Restoring a database backup onto another server works: the path prefix
  follows the server the backup was made on, not the restore target. Two
  same-named backups made in the same second on different servers can resolve
  to the wrong one.
- Two backups on one server with the same folder name that run in the same
  second can still collide. The Daily, Weekly and Monthly presets all fire at
  `00:00`, so give such backups a Custom cron interval with a different minute
  each (e.g. `0 0 * * *` and `10 0 * * *`).
- Requires VitoDeploy 4.x.

## Development

Run the upload-script self-check (needs bash):

    bash tests/upload-script.test.sh

`tests/vito/DropboxChunkPluginTest.php` is a Pest test meant to be copied
into a Vito checkout's `tests/Unit/` with the plugin installed.
