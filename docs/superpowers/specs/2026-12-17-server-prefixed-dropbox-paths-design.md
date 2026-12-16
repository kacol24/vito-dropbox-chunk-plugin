# Server-prefixed Dropbox paths

Status: approved by Kevin on 2026-12-17 (design and "skip the fallback").

## Intent and why

Vito core (4.3.0) builds the Dropbox path of a file backup in `BackupFile::path()` as
`/<basename of backed-up folder>/<basename>-<YmdHis>.tar.gz`. Two folders with the same
last segment (e.g. `/home/nexi/receptionist-api.nex.healthcare/storage/app` and
`/home/magihae/magihae.com/storage/app`, both `app`) share one Dropbox directory. If their
runs start in the same second, the names are identical and Dropbox (`mode: "add"`)
rejects the second upload with `path/conflict/file`. Nothing in the path says which server
the backup came from.

Fix: put the server name in front of every path this plugin sends to Dropbox.

## Goals

- `/app/app-20261213000007.tar.gz` becomes `/<server-slug>-<server-id>/app/app-20261213000007.tar.gz`
  (e.g. `/web-server-01-7/app/app-20261213000007.tar.gz`).
- Backups from different servers can no longer collide.
- Dropbox folders become browsable by server.

## Non-goals

- Separating sites or folders on the same server. The plugin never sees the site or the
  backed-up folder, only `$src`/`$dest` strings and `$this->server`.
- Any change to Vito core.
- A fallback to the old unprefixed path (declined by Kevin).

## Anti-goals

- A rename that applies only to `upload()`. Core recomputes the same path for download,
  restore and retention delete (`BackupFile::deleteFile()` calls `$storage->delete($this->path())`),
  so all three must apply the same prefix or restore and cleanup break.

## Constraints

- Core's `Storage` interface: `upload(string $src, string $dest): array`,
  `download(string $src, string $dest): void`, `delete(string $src): void`.
- The prefix must be a pure function of `$this->server`, because `delete()` and
  `download()` receive only core's path string.

## Approaches considered

1. **Server-name prefix in the plugin (chosen).** Small, symmetric in all three methods,
   no core lookups. Leaves same-server collisions open.
2. Server plus site/folder from the plugin. Needs a `BackupFile` lookup by name, which is
   ambiguous exactly when names collide, and depends on core internals and on paths shaped
   like `/home/<user>/<domain>/...`. Rejected.
3. Change `BackupFile::path()` in core (backup id or site in the path). The only complete
   fix, but outside this repo. Upstream PR #1307 ("optional backup file name prefixes") may
   overlap. Not pursued here.

## Decisions (record these in the code docblock)

- Prefix is the slugged server name plus the server id (`Str::slug($server->name).'-'.$server->id`),
  because duplicate or similar names would otherwise share a folder. The slug part still
  changes on rename, so renames orphan files. If the slug is empty, use `server-<id>`.
  (Calls made by me, Kevin approved the design.)
- Changed on 2026-12-17 after final review: the id was added to the prefix at the owner's request.
- Renaming a server in Vito orphans that server's earlier files. Accepted and documented.
- Known limit: two backups on the same server with the same folder name and the same
  run second still collide. Workaround: stagger the schedules with a Custom cron interval.
  Vito's presets Daily/Weekly/Monthly all fire at `00:00`.
- No fallback: files uploaded before this change sit at the old paths, and Vito can no
  longer restore or delete them. Kevin chose this.
- `download()` takes the prefix from the backup's own server, not from the SSH server:
  core 4.3.0 database restore may restore onto a different server and then downloads over
  the target server's SSH. The backup's server is looked up from the `BackupFile` by file
  name plus storage (newest match), falling back to the SSH server when nothing matches.
  `upload()` and `delete()` use the SSH server, because core uses the backup's server for
  them. File restores always use the backup's server. Limit: two same-named backups made
  in the same second on different servers can resolve to the wrong one.
  Added 2026-12-17 after finding that database restore can target another server.

## Design

In `SSH/Storage/Dropbox.php`, add one private method that turns a core path into the
prefixed path (`'/'.$slug.'-'.$id.'/'.ltrim($path, '/')`), and apply it to `$dest` in `upload()`
and to the remote path in `download()` and `delete()`. The class docblock records the
decisions above. `download()` and `delete()` are inherited from core's Dropbox class today;
override them and call the parent with the prefixed remote path (the builder confirms the
parent's signatures against Vito 4.3.0). `download()` derives the prefix from the backup's
server, found by looking up the `BackupFile` by file name plus storage (newest match), and
falls back to the SSH server when nothing matches.

## Tests

- `upload()`: the rendered script contains the prefixed `DEST`.
- `download()` and `delete()`: the same prefix reaches the rendered script or API call.
- Restore onto another server: `download()` uses the backup server's prefix, not the SSH
  server's. No matching backup falls back to the SSH server's prefix.
- Slug fallback when the server name slugs to an empty string.
- Same name, different id gives different prefixes.
- Update the existing assertions that expect an unprefixed `DEST='/backups/backup.zip'`.

## README

Add a short section: the new path layout, the same-server limit with the staggering
workaround, that renaming a server orphans earlier files, and that files uploaded before
this version must be moved or removed in Dropbox by hand.

## Left to the builder

Exact method name, how `download()`/`delete()` are wired to the parent, and the test
structure, following the existing `SSH::fake` tests in `tests/vito/DropboxChunkPluginTest.php`.
