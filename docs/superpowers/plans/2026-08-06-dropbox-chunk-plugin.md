# Vito Dropbox Chunked Upload Plugin Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A VitoDeploy 4.x plugin that overrides the built-in Dropbox storage provider so backup uploads use Dropbox upload sessions (chunked), removing the 150MB single-request limit.

**Architecture:** Two thin subclasses of Vito's core Dropbox classes (override only `ssh()` and `upload()`) plus one Blade-templated bash script that runs on the managed server over SSH: `upload_session/start` → `dd`-streamed 128MB `append_v2` chunks → `upload_session/finish`. `Plugin.php` re-registers the `dropbox` provider id (plugins boot after built-ins, so the config-keyed registration replaces the core handler) and registers the plugin view namespace.

**Tech Stack:** PHP 8.2+ (Vito 4.x / Laravel), Blade, bash + curl/dd/stat/sed (managed-server side), Pest (integration tests inside a Vito checkout), plain bash for the script self-check.

**Spec:** `docs/superpowers/specs/2026-08-06-dropbox-chunk-plugin-design.md`

## Global Constraints

- Repo root **is** the plugin root; installed path is `app/Vito/Plugins/Kacol24/VitoDropboxChunkPlugin`, PHP namespace exactly `App\Vito\Plugins\Kacol24\VitoDropboxChunkPlugin`.
- Provider id stays `dropbox` (inherited from core `App\StorageProviders\Dropbox::id()`) — this is what makes the override work. Never register a new id.
- View namespace is `dropbox-chunk`; the upload view is referenced as `dropbox-chunk::upload`.
- Chunk size: default `134217728` (128MB), overridable via `VITO_DROPBOX_CHUNK_SIZE` env var (test seam); `dd` block size fixed at `4194304` (4MB), so any override must be a multiple of 4MB.
- The bash script may only use `curl`, `dd`, `stat`, `sed`, `printf` — **no `jq`** (target servers are minimal Ubuntu).
- All `.sh` and `.blade.php` files must be committed with LF line endings (enforced via `.gitattributes`) — CRLF breaks bash on the managed server.
- Match core Vito conventions: same SSH log label `'upload-to-dropbox'`, same JSON `error`-key failure contract, same `['size' => ...]` return shape.
- This is a Windows dev machine: run bash steps via Git Bash (the Bash tool), PHP lint via `php -l`.

---

### Task 1: Chunked upload script with bash self-check

**Files:**
- Create: `.gitattributes`
- Create: `tests/upload-script.test.sh`
- Create: `views/upload.blade.php`

**Interfaces:**
- Consumes: nothing (first task).
- Produces: Blade view rendered later as `view('dropbox-chunk::upload', ['src' => string, 'dest' => string, 'token' => string])`. On success the script's stdout is the Dropbox `upload_session/finish` JSON response (contains `"size"`); on any Dropbox error the script echoes the error JSON and exits non-zero. Env override `VITO_DROPBOX_CHUNK_SIZE` (bytes, multiple of 4194304).

- [ ] **Step 1: Create `.gitattributes`**

```gitattributes
* text=auto
*.sh text eol=lf
*.blade.php text eol=lf
```

- [ ] **Step 2: Write the failing test**

Create `tests/upload-script.test.sh`:

```bash
#!/usr/bin/env bash
# Self-check for views/upload.blade.php: renders the blade vars with sed,
# runs the script against a fake curl, asserts chunk offsets/sizes and
# the error-abort path.
set -euo pipefail
cd "$(dirname "$0")"

WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT

# "Render" the blade template: substitute the three blade variables.
sed -e "s|{{ \$src }}|$WORK/backup.zip|g" \
    -e "s|{{ \$dest }}|/backups/backup.zip|g" \
    -e "s|{{ \$token }}|test-token|g" \
    ../views/upload.blade.php > "$WORK/upload.sh"

# 10MB test file -> with 4MB chunks: appends of 4MB, 4MB, 2MB.
dd if=/dev/zero of="$WORK/backup.zip" bs=1048576 count=10 2>/dev/null

# Fake curl: records endpoint + Dropbox-API-Arg + stdin byte count per call.
mkdir "$WORK/bin"
cat > "$WORK/bin/curl" <<'EOF'
#!/usr/bin/env bash
args="$*"
apiarg=""
prev=""
for a in "$@"; do
  if [ "$prev" = "--header" ]; then
    case "$a" in Dropbox-API-Arg:*) apiarg="${a#Dropbox-API-Arg: }";; esac
  fi
  prev="$a"
done
case "$args" in
  *upload_session/start*)
    echo "start $apiarg" >> "$CURL_LOG"
    printf '{"session_id":"sess-123"}'
    ;;
  *upload_session/append_v2*)
    if [ -n "${FAIL_APPEND:-}" ]; then
      cat > /dev/null
      echo "append-error $apiarg" >> "$CURL_LOG"
      printf '{"error_summary":"incorrect_offset/","error":{".tag":"incorrect_offset"}}'
      exit 0
    fi
    bytes=$(wc -c | tr -d ' \t')
    echo "append $apiarg bytes=$bytes" >> "$CURL_LOG"
    ;;
  *upload_session/finish*)
    echo "finish $apiarg" >> "$CURL_LOG"
    printf '{"name":"backup.zip","path_lower":"/backups/backup.zip","size":10485760}'
    ;;
esac
EOF
chmod +x "$WORK/bin/curl"

export CURL_LOG="$WORK/curl.log"

# --- Happy path: 4MB chunks over a 10MB file ---
OUT=$(PATH="$WORK/bin:$PATH" VITO_DROPBOX_CHUNK_SIZE=4194304 bash "$WORK/upload.sh")

grep -qF 'start {"close":false}' "$CURL_LOG"
grep -qF '"session_id":"sess-123","offset":0}' "$CURL_LOG"
grep -qF '"offset":0},"close":false} bytes=4194304' "$CURL_LOG"
grep -qF '"offset":4194304},"close":false} bytes=4194304' "$CURL_LOG"
grep -qF '"offset":8388608},"close":false} bytes=2097152' "$CURL_LOG"
grep -qF 'finish {"cursor":{"session_id":"sess-123","offset":10485760},"commit":{"path":"/backups/backup.zip","mode":"add"}}' "$CURL_LOG"
case "$OUT" in
  *'"size":10485760'*) ;;
  *) echo "FAIL: script output missing finish response: $OUT"; exit 1;;
esac

# --- Error path: a failed append aborts with the error JSON ---
: > "$CURL_LOG"
set +e
OUT2=$(PATH="$WORK/bin:$PATH" FAIL_APPEND=1 VITO_DROPBOX_CHUNK_SIZE=4194304 bash "$WORK/upload.sh")
RC=$?
set -e
if [ "$RC" -eq 0 ]; then echo "FAIL: script should exit non-zero on append error"; exit 1; fi
case "$OUT2" in
  *incorrect_offset*) ;;
  *) echo "FAIL: error output not surfaced: $OUT2"; exit 1;;
esac
if grep -qF 'finish' "$CURL_LOG"; then echo "FAIL: finish must not run after append error"; exit 1; fi

echo "PASS"
```

- [ ] **Step 3: Run the test to verify it fails**

Run (Git Bash): `bash tests/upload-script.test.sh`
Expected: FAIL — sed cannot open `../views/upload.blade.php` (No such file or directory), non-zero exit.

- [ ] **Step 4: Write the upload script**

Create `views/upload.blade.php`:

```blade
TOKEN='{{ $token }}'
SRC='{{ $src }}'
DEST='{{ $dest }}'
CHUNK_SIZE="${VITO_DROPBOX_CHUNK_SIZE:-134217728}"
BS=4194304
BLOCKS=$((CHUNK_SIZE / BS))
SIZE=$(stat -c%s "$SRC")

START=$(curl -s --location --request POST 'https://content.dropboxapi.com/2/files/upload_session/start' \
--header "Authorization: Bearer $TOKEN" \
--header 'Dropbox-API-Arg: {"close":false}' \
--header 'Content-Type: application/octet-stream')
case "$START" in *'"error"'*) echo "$START"; exit 1;; esac

SESSION_ID=$(printf '%s' "$START" | sed -n 's/.*"session_id" *: *"\([^"]*\)".*/\1/p')
if [ -z "$SESSION_ID" ]; then echo "$START"; exit 1; fi

OFFSET=0
while [ "$OFFSET" -lt "$SIZE" ]; do
APPEND=$(dd if="$SRC" bs=$BS skip=$((OFFSET / BS)) count=$BLOCKS 2>/dev/null | curl -s --location --request POST 'https://content.dropboxapi.com/2/files/upload_session/append_v2' \
--header "Authorization: Bearer $TOKEN" \
--header 'Dropbox-API-Arg: {"cursor":{"session_id":"'"$SESSION_ID"'","offset":'"$OFFSET"'},"close":false}' \
--header 'Content-Type: application/octet-stream' \
--data-binary @-)
case "$APPEND" in *'"error"'*) echo "$APPEND"; exit 1;; esac
OFFSET=$((OFFSET + CHUNK_SIZE))
done

# ponytail: no per-chunk retry; add append_v2 offset-recovery retry if uploads prove flaky
curl -s --location --request POST 'https://content.dropboxapi.com/2/files/upload_session/finish' \
--header "Authorization: Bearer $TOKEN" \
--header 'Dropbox-API-Arg: {"cursor":{"session_id":"'"$SESSION_ID"'","offset":'"$SIZE"'},"commit":{"path":"'"$DEST"'","mode":"add"}}' \
--header 'Content-Type: application/octet-stream'
```

Notes for the implementer (do not skip):
- Blade only substitutes `{{ ... }}` sequences; `${VITO_...}`, `$((...))`, and the JSON `{"..."}` literals contain no `{{`, so they pass through untouched.
- Single-quoted Blade vars (`TOKEN='{{ $token }}'`) mirror core's quoting style in `resources/views/ssh/storage/dropbox/upload.blade.php`.
- The last `dd` chunk is naturally partial: `count=$BLOCKS` stops at EOF; the `while OFFSET < SIZE` condition ends the loop.
- `append_v2` returns an empty/`null` body on success — only the `"error"` substring aborts.
- The `finish` response is the script's only stdout on success; the PHP side `json_decode`s it.

- [ ] **Step 5: Run the test to verify it passes**

Run (Git Bash): `bash tests/upload-script.test.sh`
Expected: `PASS`, exit 0.

- [ ] **Step 6: Commit**

```bash
git add .gitattributes tests/upload-script.test.sh views/upload.blade.php
git commit -m "feat: chunked Dropbox upload script with self-check"
```

---

### Task 2: SSH storage class (upload override)

**Files:**
- Create: `SSH/Storage/Dropbox.php`

**Interfaces:**
- Consumes: `dropbox-chunk::upload` view from Task 1; core `App\SSH\Storage\Dropbox` (parent), core `App\StorageProviders\Dropbox::accessToken(): string`.
- Produces: `App\Vito\Plugins\Kacol24\VitoDropboxChunkPlugin\SSH\Storage\Dropbox` with constructor `(Server $server, StorageProvider $storageProvider)` (inherited) and `upload(string $src, string $dest): array` returning `['size' => int|null]`. Task 3 instantiates this class.

- [ ] **Step 1: Write the class**

Create `SSH/Storage/Dropbox.php`:

```php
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
```

Notes: `download()` and `delete()` are inherited from core and keep using core's blade views. The `! is_array($data)` guard is a deliberate tightening over core (non-JSON script output must not count as success).

- [ ] **Step 2: Lint**

Run: `php -l SSH/Storage/Dropbox.php`
Expected: `No syntax errors detected`.

- [ ] **Step 3: Commit**

```bash
git add SSH/Storage/Dropbox.php
git commit -m "feat: SSH storage class using chunked upload view"
```

---

### Task 3: Storage provider handler class

**Files:**
- Create: `StorageProviders/Dropbox.php`

**Interfaces:**
- Consumes: `App\Vito\Plugins\Kacol24\VitoDropboxChunkPlugin\SSH\Storage\Dropbox` from Task 2; core `App\StorageProviders\Dropbox` (parent, protected `$storageProvider`).
- Produces: `App\Vito\Plugins\Kacol24\VitoDropboxChunkPlugin\StorageProviders\Dropbox` with `ssh(Server $server): Storage`. Inherits `id()` → `'dropbox'`, OAuth token handling, `editFields()`, `validationRules()`, `credentialData()`, `connect()`. Task 4 registers this class as the handler.

- [ ] **Step 1: Write the class**

Create `StorageProviders/Dropbox.php`:

```php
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
```

- [ ] **Step 2: Lint**

Run: `php -l StorageProviders/Dropbox.php`
Expected: `No syntax errors detected`.

- [ ] **Step 3: Commit**

```bash
git add StorageProviders/Dropbox.php
git commit -m "feat: storage provider handler returning chunked SSH storage"
```

---

### Task 4: Plugin.php registration

**Files:**
- Create: `Plugin.php`

**Interfaces:**
- Consumes: `App\Vito\Plugins\Kacol24\VitoDropboxChunkPlugin\StorageProviders\Dropbox` from Task 3; Vito's `App\Plugins\{AbstractPlugin, RegisterStorageProvider, RegisterViews}` and `App\DTOs\{DynamicForm, DynamicField}`.
- Produces: bootable `Plugin` class; after `boot()`, `config('storage-provider.providers.dropbox.handler')` is the plugin handler and view namespace `dropbox-chunk` is registered in `config('plugins.views')`. Task 5's tests boot this.

- [ ] **Step 1: Write the class**

Create `Plugin.php`:

```php
<?php

namespace App\Vito\Plugins\Kacol24\VitoDropboxChunkPlugin;

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\Plugins\AbstractPlugin;
use App\Plugins\RegisterStorageProvider;
use App\Plugins\RegisterViews;
use App\Vito\Plugins\Kacol24\VitoDropboxChunkPlugin\StorageProviders\Dropbox;

class Plugin extends AbstractPlugin
{
    protected string $name = 'Dropbox Chunked Upload';

    protected string $description = 'Replaces the built-in Dropbox storage provider with upload sessions (chunked), removing the 150MB backup size limit.';

    public function boot(): void
    {
        RegisterViews::make('dropbox-chunk')
            ->path(__DIR__.'/views')
            ->register();

        // Same id as the built-in provider: plugins boot after core
        // providers, so this replaces the handler for all existing
        // Dropbox storage providers and backups.
        RegisterStorageProvider::make(Dropbox::id())
            ->label('Dropbox')
            ->handler(Dropbox::class)
            ->form(
                DynamicForm::make([
                    DynamicField::make('app_key')
                        ->text()
                        ->label('App key'),
                    DynamicField::make('app_secret')
                        ->password()
                        ->label('App secret'),
                ])
            )
            ->register();
    }
}
```

Note: the connect form fields intentionally mirror core's `StorageProviderServiceProvider::dropbox()` exactly (`app_key` text, `app_secret` password) — the OAuth redirect flow supplies the refresh token and is keyed on the `'dropbox'` id string, so it works unchanged.

- [ ] **Step 2: Lint**

Run: `php -l Plugin.php`
Expected: `No syntax errors detected`.

- [ ] **Step 3: Commit**

```bash
git add Plugin.php
git commit -m "feat: register plugin, override dropbox storage provider"
```

---

### Task 5: Integration test inside a Vito checkout

**Files:**
- Create: `tests/vito/DropboxChunkPluginTest.php` (lives in this repo; copied into a Vito checkout to run)

**Interfaces:**
- Consumes: `Plugin`, both handler classes, and the `dropbox-chunk::upload` view from Tasks 1–4.
- Produces: a Pest test file proving the override wiring against real Vito code. No later task consumes it.

A Vito 4.x checkout already exists at
`C:/Users/Kevin/AppData/Local/Temp/claude/D---envkit-projects-vito-dropbox-chunk-plugin/661bc149-a435-45ed-a320-7c2fd0962399/scratchpad/vito`
(shallow clone; re-clone with `git clone --depth 1 --branch 4.x https://github.com/vitodeploy/vito.git <dir>` if it is gone).

- [ ] **Step 1: Write the test file**

Create `tests/vito/DropboxChunkPluginTest.php`:

```php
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
```

- [ ] **Step 2: Install the plugin into the Vito checkout**

Run (Git Bash; `VITO` = the checkout path above):

```bash
VITO="C:/Users/Kevin/AppData/Local/Temp/claude/D---envkit-projects-vito-dropbox-chunk-plugin/661bc149-a435-45ed-a320-7c2fd0962399/scratchpad/vito"
mkdir -p "$VITO/app/Vito/Plugins/Kacol24/VitoDropboxChunkPlugin"
cp -r Plugin.php SSH StorageProviders views "$VITO/app/Vito/Plugins/Kacol24/VitoDropboxChunkPlugin/"
cp tests/vito/DropboxChunkPluginTest.php "$VITO/tests/Unit/"
```

- [ ] **Step 3: Install Vito's dependencies (once)**

Run: `cd "$VITO" && composer install --no-interaction --no-scripts -q && cp .env.example .env 2>/dev/null; php artisan key:generate 2>/dev/null || true`
Expected: vendor/ present. If PHP or Composer is unavailable on this machine, STOP and report blocked — do not fake this step.

- [ ] **Step 4: Run the tests**

Run: `cd "$VITO" && php artisan test --filter=DropboxChunkPluginTest`
Expected: 3 passed. If Vito's test suite needs additional env setup, follow the errors (its `phpunit.xml` defaults to sqlite `:memory:`); fix the test file if the failure is ours, report upstream requirements if not.

- [ ] **Step 5: Commit**

```bash
git add tests/vito/DropboxChunkPluginTest.php
git commit -m "test: integration test proving handler override in a Vito checkout"
```

---

### Task 6: README and publishing metadata

**Files:**
- Create: `README.md`

**Interfaces:**
- Consumes: everything above (documents it).
- Produces: user-facing docs. Nothing consumes it.

- [ ] **Step 1: Write README.md**

```markdown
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
```

- [ ] **Step 2: Commit**

```bash
git add README.md
git commit -m "docs: README with install, behavior, and caveats"
```

- [ ] **Step 3: Publishing reminder (manual, after pushing to GitHub)**

Not automatable here: create the public repo `kacol24/vito-dropbox-chunk-plugin`, push, add the `vitodeploy-plugin` GitHub topic, and tag a release (e.g. `v1.0.0`). Vito's community plugin list is driven by that topic.

---

## Manual acceptance (after all tasks)

On a real Vito 4.x instance: install + enable the plugin, connect a Dropbox
storage provider (or reuse an existing one), run a backup **>150MB** and
confirm the file appears in Dropbox with the right size; run a small backup
to confirm the single-append path also lands.
