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
FINISH=$(curl -s --location --request POST 'https://content.dropboxapi.com/2/files/upload_session/finish' \
--header "Authorization: Bearer $TOKEN" \
--header 'Dropbox-API-Arg: {"cursor":{"session_id":"'"$SESSION_ID"'","offset":'"$SIZE"'},"commit":{"path":"'"$DEST"'","mode":"add"}}' \
--header 'Content-Type: application/octet-stream')
case "$FINISH" in *'"error"'*) echo "$FINISH"; exit 1;; esac
echo "$FINISH"
