#!/usr/bin/env bash
# 每月 1 号 04:10 由 /etc/cron.d/zerolab-backup 拉起：
# 把 1Panel 当前备份整份快照到 /root/backup-archive/<上月>/，
# 绕过 1Panel 网站备份的 7 天轮转，长期留存。并生成 SHA256SUMS 便于校验。
set -euo pipefail

SRC=/opt/1panel/backup
ARCHIVE_DIR=/root/backup-archive
DEST="$ARCHIVE_DIR/$(date -d 'yesterday' +%Y-%m)"
LOG=/var/log/zerolab-backup-archive.log

echo "[$(date '+%F %T')] start: $SRC -> $DEST"
mkdir -p "$DEST/backup"
[ -f "$ARCHIVE_DIR/.since" ] || echo "$(date -d 'yesterday' +%Y-%m)" > "$ARCHIVE_DIR/.since"
cp -a "$SRC"/. "$DEST/backup"/
( cd "$DEST/backup" && find . -type f -print0 | sort -z | xargs -0 sha256sum ) > "$DEST/SHA256SUMS"
echo "[$(date '+%F %T')] done: $(du -sh "$DEST" | cut -f1), $(wc -l < "$DEST/SHA256SUMS") files"
