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
    if [ -n "${FAIL_FINISH:-}" ]; then
      echo "finish-error $apiarg" >> "$CURL_LOG"
      printf '{"error_summary":"invalid_commit_info/","error":{".tag":"invalid_commit_info"}}'
      exit 0
    fi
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

# --- Error path: a failed finish aborts with the error JSON ---
: > "$CURL_LOG"
set +e
OUT3=$(PATH="$WORK/bin:$PATH" FAIL_FINISH=1 VITO_DROPBOX_CHUNK_SIZE=4194304 bash "$WORK/upload.sh")
RC=$?
set -e
if [ "$RC" -eq 0 ]; then echo "FAIL: script should exit non-zero on finish error"; exit 1; fi
case "$OUT3" in
  *invalid_commit_info*) ;;
  *) echo "FAIL: finish error output not surfaced: $OUT3"; exit 1;;
esac

echo "PASS"
