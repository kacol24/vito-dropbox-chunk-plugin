# Server-prefixed Dropbox paths Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Every Dropbox path the plugin sends (upload, download, delete) is prefixed with the slugged server name and the server id, so backups from different servers cannot collide.

**Architecture:** `SSH\Storage\Dropbox` (extends Vito core's `App\SSH\Storage\Dropbox`) gets one private method that maps a core path to `/<server-slug>-<server-id>/<path>`. `upload()` applies it to `$dest`; new `download()` and `delete()` overrides apply it to the remote path and call the parent. No core changes.

**Tech Stack:** PHP, Laravel (Vito 4.3.0 plugin), Pest tests run inside a Vito checkout with `SSH::fake`.

**Spec:** `docs/superpowers/specs/2026-12-17-server-prefixed-dropbox-paths-design.md`

## Global Constraints

- Prefix is `Str::slug($server->name).'-'.$server->id`; if the slug is empty, `server-<id>` (`$server->id`).
- The prefix must be a pure function of `$this->server`: `download()`/`delete()` get only core's path string.
- Core's interface (Vito 4.3.0): `upload(string $src, string $dest): array`, `download(string $src, string $dest): void`, `delete(string $src): void`. Confirm the parent's exact signatures in the Vito checkout before overriding.
- No fallback to the old unprefixed path (Kevin's decision).
- Out of scope: site/folder separation, any change to Vito core.
- Commits: atomic, Conventional Commits, 3 sentences total (subject plus two body sentences), no attribution lines. Never run `git commit` unless Kevin says so.
- This repo has no `composer.json`, Pint or PHPStan config: say so in the phase report instead of running them.

## Review Focus

- Server name with spaces, capitals or a slash (`"EU / Web 01"`): slugged to `eu-web-01-<id>`, never a nested Dropbox folder.
- Two servers whose names slug the same ("Web 01" and "web-01"): different prefixes because of the id.
- Server name that slugs to empty (`"!!!"`): falls back to `server-<id>`.
- Core path with or without a leading slash, or with a doubled slash: result has exactly one slash after the prefix.
- Round trip: the same core path gives the same prefixed path in `upload()`, `download()` and `delete()`.
- Server renamed after upload: earlier files become unreachable. Accepted and documented in the README, not testable.

---

### Task 1: Prefix paths in the SSH storage class, with tests

**Files:**
- Modify: `SSH/Storage/Dropbox.php` (class docblock, `upload()` at `:20-41`, new `remotePath()`, new `download()` and `delete()`)
- Test: `tests/vito/DropboxChunkPluginTest.php` (append tests; the existing view-render test passes `dest` straight to the view and stays unchanged)

**Interfaces:**
- Produces: `private function remotePath(string $path): string` returns `'/'.Str::slug($this->server->name).'-'.$this->server->id.'/'.ltrim($path, '/')`, or `'/server-'.$this->server->id.'/'.ltrim($path, '/')` when the slug is empty. Collapse a doubled leading slash via `ltrim`.
- Produces: `public function download(string $src, string $dest): void` calls `parent::download($this->remotePath($src), $dest)`; `public function delete(string $src): void` calls `parent::delete($this->remotePath($src))`.
- Consumes: parent `App\SSH\Storage\Dropbox` (`download`, `delete`) from the Vito checkout. If the parent's signatures differ, follow the parent's.

- [ ] **Step 1: Implement in `SSH/Storage/Dropbox.php`.**
  Add the three methods above; in `upload()` pass `'dest' => $this->remotePath($dest)` to the view. Add `use Illuminate\Support\Str;`. Put a class docblock on the decisions, in one or two sentences each: slug plus id: readable folders, and same-named servers never collide; a server rename orphans earlier files (accepted); same-server collisions are not handled (same folder name, same run second; workaround is staggering schedules with a Custom cron, since Vito's Daily/Weekly/Monthly presets all fire at `00:00`); no fallback to old paths (Kevin's decision); upload, download and delete must stay in step because core recomputes the same path for restore and retention delete.

- [ ] **Step 2: Write the tests in `tests/vito/DropboxChunkPluginTest.php`**, using the existing `Http::fake` + `SSH::fake` setup of the success-path test, with `$this->server->name` set in each test:
  - `it('prefixes the upload destination with the server prefix')`: name `Web Server 01`, `upload('/tmp/backup.tar.gz', '/app/app-20261213000007.tar.gz')`, then `SSH::assertExecutedContains("DEST='/web-server-01-<id>/app/app-20261213000007.tar.gz'")`.
  - `it('prefixes download and delete with the same prefix')`: same name, call `download('/app/app-20261213000007.tar.gz', '/home/vito/x.tar.gz')` and `delete('/app/app-20261213000007.tar.gz')`; assert the executed commands contain `/web-server-01-<id>/app/app-20261213000007.tar.gz`.
  - `it('slugs names with spaces, capitals and slashes')`: name `EU / Web 01` gives `/eu-web-01-<id>/app/x.tar.gz`.
  - `it('gives servers whose names slug the same different prefixes')`: names `Web 01` and `web-01` with different ids give different prefixes.
  - `it('falls back to server-<id> when the name slugs to nothing')`: name `!!!` gives `/server-<id>/app/x.tar.gz` with the server's id.
  - `it('keeps exactly one slash after the prefix')`: paths `app/x.tar.gz` and `//app/x.tar.gz` both give `/web-server-01-<id>/app/x.tar.gz`.
  If the Vito checkout's fake uses a different assertion name than `assertExecutedContains`, use its equivalent.

- [ ] **Step 3: Phase-end verification** (run once, after Task 2; tasks inside a phase run no tests).
  Copy `tests/vito/DropboxChunkPluginTest.php` into the Vito checkout's `tests/Unit/` with the plugin installed (Kevin supplies the checkout path), then run `./vendor/bin/pest tests/Unit/DropboxChunkPluginTest.php`. Expected: all tests pass, including the five new ones. Also run `bash tests/upload-script.test.sh` in this repo (unchanged, must still pass). Report pass counts. Report that Pint and PHPStan were skipped because the repo has neither.

- [ ] **Step 4: Checkpoint** (do not commit). The `chores` agent stages `SSH/Storage/Dropbox.php` and `tests/vito/DropboxChunkPluginTest.php` and drafts this message, then stop for review:
  `feat: prefix Dropbox paths with the server name`
  `Upload, download and delete now send /<server-slug>-<server-id>/<path>, so backups from different servers no longer share a Dropbox folder. Core recomputes the same path for restore and retention delete, so all three methods apply the prefix and the class docblock records the decisions.`

### Task 2: README notes

**Files:**
- Modify: `README.md` (`## Notes` section; also fix the line stating that download and delete are inherited unchanged, since they now apply the prefix)

- [ ] **Step 1: Add a bullet group to `## Notes`** covering: the new layout `/<server-slug>-<server-id>/<folder>/<name>.tar.gz`; renaming a server in Vito orphans that server's earlier files; files uploaded before this version stay at the old paths, Vito can no longer restore or delete them, and they must be moved or removed in Dropbox by hand; two backups on one server with the same folder name running in the same second can still collide, so stagger their schedules with a Custom cron interval (the Daily, Weekly and Monthly presets all fire at `00:00`). Edit the "inherited unchanged" sentence so it names the path prefix.

- [ ] **Step 2: Checkpoint** (do not commit). Staged by `chores`, message:
  `docs: document server-prefixed Dropbox paths`
  `The README describes the new path layout and what happens to earlier uploads after a server rename. It also explains the same-server collision limit and the staggered-schedule workaround.`

## Self-review

- Spec coverage: prefix in all three methods (Task 1), slug and fallback (Task 1 tests), docblock decisions (Task 1 step 1), README (Task 2), no fallback (constraint), tests including the round trip (Task 1). The spec's line "update existing unprefixed `DEST` assertions" needs no work: the only such assertion renders the view directly and is unaffected.
- Known unknown: the parent `download()`/`delete()` signatures and `SSH::fake` assertion names are verified only inside the Vito checkout; both steps say to follow the checkout.
