#!/bin/bash
# Installed as a root-owned script. Publish and rotate only after both archives pass.
set -euo pipefail
umask 077
app=$1
backups=$2
config=$3
database=$4
exec 9>"$backups/.lock"
flock -n 9
day=$(date +%F)
stage=$(mktemp -d "$backups/.pending.XXXXXXXX")
trap 'rm -f "$stage/db.gz" "$stage/files.tar.gz"; rmdir "$stage"' EXIT
mysqldump --defaults-extra-file="$config" --single-transaction --no-tablespaces "$database" | gzip > "$stage/db.gz"
[[ $(gzip -dc "$stage/db.gz" | wc -c) -gt 0 ]]
tar czf "$stage/files.tar.gz" --exclude=storage/backups -C "$app" storage
tar tzf "$stage/files.tar.gz" > /dev/null
mv -f "$stage/db.gz" "$backups/db-$day.sql.gz"
mv -f "$stage/files.tar.gz" "$backups/files-$day.tar.gz"
find "$backups" -maxdepth 1 -type f \( -name 'db-*.sql.gz' -o -name 'files-*.tar.gz' \) -mtime +14 -delete
