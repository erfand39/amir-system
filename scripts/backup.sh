#!/usr/bin/env bash
# Run from cron as the hosting account. Never pass the database password on the command line.
set -euo pipefail
umask 077
fail() { printf 'Amir backup: %s\n' "$*" >&2; exit 1; }
[[ $# -ge 3 && $# -le 4 ]] || fail "usage: backup.sh /private/client.cnf database /private/ops [retention-days]"
root=$(cd "$(dirname "$0")/.." && pwd -P)
config=$(realpath "$1")
db=$2
dir=$(realpath "$3")
keep=${4:-14}
[[ $db =~ ^[A-Za-z0-9_][A-Za-z0-9_-]*$ ]] || fail "invalid database name"
[[ $keep =~ ^[1-9][0-9]{0,2}$ ]] || fail "invalid retention"
[[ "$config" != "$root/"* && "$dir/" != "$root/"* ]] || fail "use private paths outside the release"
[[ -f "$config" && -O "$config" && $(stat -c %a "$config") == 600 ]] || fail "client file must be owner-only (600)"
[[ -d "$dir" && -O "$dir" && $(stat -c %a "$dir") == 700 ]] || fail "create private operations directory (700)"
dump=$(command -v mariadb-dump || command -v mysqldump) || fail "no database dump utility"
exec 9>"$dir/$db.backup.lock"
flock -n 9 || fail "backup already running"
name="amir-${db}-$(date -u +%Y%m%dT%H%M%SZ).sql.gz"
[[ ! -e "$dir/$name" ]] || fail "duplicate backup time"
stage=$(mktemp -d "$dir/.backup.XXXXXXXX")
trap 'rm -f -- "$stage/$name" "$stage/checksum" "$stage/latest"; rmdir "$stage"' EXIT
"$dump" --defaults-file="$config" --single-transaction --quick --skip-lock-tables --no-tablespaces \
    --hex-blob --default-character-set=utf8mb4 --skip-add-drop-table "$db" | gzip -6 > "$stage/$name"
gzip -t "$stage/$name"
# Consume the entire stream, even after finding the required tables.
gzip -cd "$stage/$name" | awk '/^CREATE TABLE .settings./ {s=1} /^CREATE TABLE .orders./ {o=1} END {exit !(s && o)}' || fail "incomplete store dump"
(cd "$stage" && sha256sum "$name" > checksum && sha256sum -c checksum >/dev/null)
printf '%s\n' "$name" > "$stage/latest"
mv "$stage/$name" "$dir/$name"
mv "$stage/checksum" "$dir/$name.sha256"
mv "$stage/latest" "$dir/$db.latest"
# Only rotate completed pairs generated for this database, after the new backup passed validation.
while IFS= read -r -d '' old; do
    [[ ${old##*/} =~ ^amir-${db}-[0-9]{8}T[0-9]{6}Z\.sql\.gz$ ]] || continue
    [[ -f "$old.sha256" && "$old" != "$dir/$name" ]] || continue
    rm -f -- "$old" "$old.sha256"
done < <(find "$dir" -maxdepth 1 -type f -name "amir-$db-*.sql.gz" -mtime +"$keep" -print0)
