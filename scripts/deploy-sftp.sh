#!/usr/bin/env bash
# Uploads the game to an SFTP server. Used by .github/workflows/deploy.yml.
#
#   HOST  SFTP server        USER  SFTP user        PASS  SFTP password
#   DEST  the game's folder on the server: it must already exist and its last
#         part must be "learnwithcats", e.g. /learnwithcats
#   PORT  optional, default 22
#
# What it never does:
#   - delete or rename anything on the server (no --delete, no rm, no mv);
#   - write outside DEST: it changes into DEST first and stops if that fails,
#     then uploads only the files of this repository, by relative paths;
#   - run with an empty, "/" or unusual DEST: it stops with an error instead.
set -euo pipefail

fail() { echo "deploy-sftp: $*" >&2; exit 1; }

for v in HOST USER PASS DEST; do
  [ -n "${!v:-}" ] || fail "$v is empty: set the secret in GitHub before deploying."
done
PORT="${PORT:-22}"

# Only plain folder names, no "." or "..", no quotes or spaces that could
# change the lftp commands, and the last folder must be the game's own.
[[ "$DEST" =~ ^/?([A-Za-z0-9_-][A-Za-z0-9._-]*/)*[A-Za-z0-9_-][A-Za-z0-9._-]*/?$ ]] \
  || fail "IONOS_SFTP_PATH '$DEST' is not a plain folder path (e.g. /learnwithcats)."
IFS=/ read -r -a parts <<< "$DEST"
for p in "${parts[@]}"; do
  [[ "$p" == "." || "$p" == ".." ]] && fail "IONOS_SFTP_PATH must not contain '.' or '..'."
done
last="${DEST%/}"; last="${last##*/}"
[ "$last" = "learnwithcats" ] || fail "IONOS_SFTP_PATH must end with the folder 'learnwithcats', not '$last'."
[[ "$HOST" =~ ^[A-Za-z0-9.-]+$ ]] || fail "IONOS_SFTP_HOST is not a host name."
[[ "$PORT" =~ ^[0-9]+$ ]] || fail "PORT is not a number."

cd "$(dirname "$0")/.."

export LFTP_PASSWORD="$PASS"
lftp --env-password -u "$USER" -p "$PORT" "sftp://$HOST" <<LFTP
set cmd:fail-exit yes
set net:max-retries 2
set sftp:auto-confirm yes
cd "$DEST"
mirror --reverse --verbose --no-perms --only-newer --no-symlinks \
  --exclude-glob .git/ --exclude-glob .github/ --exclude-glob tests/ --exclude-glob scripts/ --exclude-glob docs/ \
  --exclude-glob node_modules/ --exclude-glob '*.sqlite' --exclude-glob '*.sql' \
  --exclude-glob .gitignore --exclude-glob 'package*.json' --exclude api/config.php \
  ./ ./
bye
LFTP
echo "deploy-sftp: uploaded to $DEST"
