# Vito Dropbox Chunked Upload Plugin — Design

**Date:** 2026-08-06
**Repo:** `kacol24/vito-dropbox-chunk-plugin`
**Target:** VitoDeploy 4.x

## Problem

Vito's built-in Dropbox storage provider uploads backups with a single
`files/upload` request ([upload.blade.php](https://github.com/vitodeploy/vito/blob/4.x/resources/views/ssh/storage/dropbox/upload.blade.php)),
which Dropbox caps at 150MB. Backups larger than that fail. Dropbox's
supported path for large files is an upload session:
`upload_session/start` → `upload_session/append_v2` (per chunk) →
`upload_session/finish`.

## Decision summary

| Decision | Choice |
|---|---|
| Provider mode | **Override** the built-in `dropbox` provider (same id) — existing providers/backups get chunking with zero reconfiguration |
| Upload path | **Always** use an upload session, for every file size (one code path) |
| Chunk size | **Fixed 128MB** (multiple of 4MB, under the 150MB per-request cap) |
| Code reuse | **Thin extension** — subclass core's two Dropbox classes, override only `ssh()` and `upload()` |
| Retries | None in v1 — a failed chunk fails the backup, matching current core behavior |

## Why override works (verified against 4.x source)

- Plugins boot inside `$app->booted(...)` (`PluginsServiceProvider`), i.e.
  **after** `StorageProviderServiceProvider` registers built-ins.
  `RegisterStorageProvider` writes to a config array keyed by name, so
  re-registering `dropbox` replaces the handler.
- `StorageProvider::provider()` resolves the handler class from config **at
  call time**, so existing DB records (`provider = 'dropbox'`) route through
  the plugin's subclass.
- The OAuth connect flow (`ConnectDropbox` action, redirect/callback routes)
  is keyed on the id string `'dropbox'` and on handler methods our subclass
  inherits (`validationRules`, `credentialData`, `connect`), so it keeps
  working untouched.
- `SSH::exec` defaults to timeout 0 (unlimited) — long uploads are safe.

## Structure

Repo root is the plugin root, installed at
`app/Vito/Plugins/Kacol24/VitoDropboxChunkPlugin`, namespace
`App\Vito\Plugins\Kacol24\VitoDropboxChunkPlugin`.

```
Plugin.php                      # boot(): RegisterViews + RegisterStorageProvider
StorageProviders/Dropbox.php    # extends App\StorageProviders\Dropbox
SSH/Storage/Dropbox.php         # extends App\SSH\Storage\Dropbox
views/upload.blade.php          # chunked-upload bash script
README.md
```

### Plugin.php

`boot()`:

1. `RegisterViews::make('dropbox-chunk')->path(__DIR__.'/views')->register()`
   → the upload script renders as `view('dropbox-chunk::upload', ...)`.
2. `RegisterStorageProvider::make('dropbox')` with label `Dropbox`, handler
   `StorageProviders\Dropbox::class` (plugin subclass), and the same connect
   form as core (`app_key` text field, `app_secret` password field) so the UI
   is unchanged. Edit form comes from inherited `editFields()` automatically.

### StorageProviders/Dropbox.php

Extends core `App\StorageProviders\Dropbox`. Overrides **only**:

```php
public function ssh(Server $server): Storage
{
    return new \App\Vito\Plugins\Kacol24\VitoDropboxChunkPlugin\SSH\Storage\Dropbox(
        $server, $this->storageProvider
    );
}
```

Inherited unchanged: `id()` (`'dropbox'`), OAuth token refresh + caching,
`editFields`, `validationRules`, `credentialData`, `connect`.

### SSH/Storage/Dropbox.php

Extends core `App\SSH\Storage\Dropbox`. Overrides **only** `upload()`:

- Renders `dropbox-chunk::upload` with `src`, `dest`, `token`.
- Executes over SSH with the same log label `'upload-to-dropbox'`.
- Same result contract as core: `json_decode` output; if `error` key present,
  log + throw `SSHCommandError`; return `['size' => $data['size'] ?? null]`.
- Includes a small private token getter replicating the parent's (parent's
  `accessToken()` is `private`): get `$this->storageProvider->provider()`,
  assert `instanceof` core `App\StorageProviders\Dropbox` (the plugin
  subclass passes), return `->accessToken()`.

`download()` and `delete()` are inherited and keep using core's blade views.

### views/upload.blade.php

Bash script executed on the managed server (minimal Ubuntu: `curl`, `dd`,
`stat`, `sed` only — **no `jq`**). Blade variables: `$src`, `$dest`, `$token`.

```
CHUNK=134217728                                  # 128MB, 4MB-aligned
SIZE=$(stat -c%s "$src")

1. POST upload_session/start (empty body, octet-stream)
   → parse session_id via sed 's/.*"session_id" *: *"\([^"]*\)".*/\1/'
   → if output contains "error" or session_id empty: echo output, exit 1

2. OFFSET=0; while OFFSET < SIZE:
     dd if="$src" bs=4194304 skip=$((OFFSET/4194304)) count=32 2>/dev/null \
       | curl -s https://content.dropboxapi.com/2/files/upload_session/append_v2 \
           --header 'Dropbox-API-Arg: {"cursor":{"session_id":"...","offset":OFFSET},"close":false}' \
           --header 'Content-Type: application/octet-stream' \
           --data-binary @-
     → append_v2 returns empty on success; if output contains "error":
       echo output, exit 1
     OFFSET=$((OFFSET+CHUNK))                    # loop condition handles final partial chunk

3. POST upload_session/finish with
   {"cursor":{"session_id":"...","offset":SIZE},
    "commit":{"path":"$dest","mode":"add"}}
   → echo response (contains "size") as the script's final output
```

Notes:

- `dd` streams chunks directly into curl — no temp files, no extra disk usage
  (backups already consume disk for the zip itself).
- The final `finish` response is the only output on success, so the PHP side's
  existing `json_decode` + `error`-key check works identically to core.
- No per-chunk retry (`ponytail:` comment in script — add append retry with
  `upload_session/append_v2` offset recovery if flaky networks show up).

## Error handling

Identical surface to core, by design:

- Dropbox API error at any step → script echoes the error JSON and exits →
  PHP sees `error` key → logs + throws `SSHCommandError` → backup marked
  failed (existing Vito behavior).
- Token refresh failure → `RuntimeException` from inherited provider code
  before SSH runs.
- Plugin disabled/uninstalled → Vito falls back to the built-in provider
  (150MB limit returns). Documented in README.

## Testing

- **Script check (repo, no Vito needed):** a small runnable bash test that
  fakes `curl`/`stat` and asserts chunk math — offsets advance by 128MB, the
  final partial chunk is handled, session_id parsing works, an error mid-append
  aborts. This is the one self-check for the non-trivial logic.
- **Unit tests (inside a Vito checkout, Pest — mirrors `DropboxTest`):**
  - after plugin boot, `config('storage-provider.providers.dropbox.handler')`
    is the plugin subclass;
  - `ssh()` returns the plugin SSH storage class;
  - rendered `dropbox-chunk::upload` view contains the three session endpoints
    and the token/path substitutions.
- **Manual acceptance:** install on a Vito 4.x instance, connect Dropbox, run
  a backup >150MB, confirm the file lands in Dropbox; run a small backup to
  confirm the single-append path.

## Out of scope

- Chunked/ranged download (downloads have no 150MB limit).
- Configurable chunk size, parallel chunk upload, per-chunk retry.
- Changes to `download()`/`delete()` — inherited from core.

## Publishing

Public GitHub repo `kacol24/vito-dropbox-chunk-plugin` with the
`vitodeploy-plugin` topic; versioned via GitHub tags/releases per Vito's
plugin docs.
