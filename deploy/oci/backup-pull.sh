#!/usr/bin/env bash
# Nightly copy of the VM library back to the PC store (E:\VHHub-store), run from WSL by Windows Task Scheduler.
# Never deletes on the PC: a video removed on the web stays in the backup until it is cleaned up by hand.
set -euo pipefail

HOST=${VHHUB_OCI_HOST:-ubuntu@203.0.113.10}
KEY=${VHHUB_OCI_KEY:-$HOME/.ssh/vhhub_oci}
DEST=${VHHUB_BACKUP_DIR:-/mnt/e/VHHub-store}
LOG=${VHHUB_BACKUP_LOG:-$HOME/vhhub-backup.log}
SSH="ssh -i $KEY -o BatchMode=yes -o ServerAliveInterval=30"
OPTS=(-rtO --partial --no-perms -e "$SSH")
VIDEO_FILTER=(--include='*.[mM][pP]4' --include='*.[mM]4[vV]' --include='*.[mM][oO][vV]' --include='*.[mM][kK][vV]' --include='*.[aA][vV][iI]' --include='*.[wW][eE][bB][mM]' --exclude='*')

exec 9>"$HOME/.vhhub-backup.lock"
flock -n 9 || { echo "$(date -Is) previous backup still running" >>"$LOG"; exit 0; }

{
  echo "$(date -Is) backup start"
  rsync "${OPTS[@]}" "$HOST:/srv/vhhub-store/titles.json" "$DEST/"
  rsync "${OPTS[@]}" --exclude='_list_cache.json' --exclude='.*' "$HOST:/srv/vhhub-store/thumbnails/" "$DEST/thumbnails/"
  rsync "${OPTS[@]}" --stats "${VIDEO_FILTER[@]}" "$HOST:/srv/vhhub-store/videos/" "$DEST/videos/" | grep -E 'Number of regular files transferred|Total transferred file size'
  echo "$(date -Is) backup done"
} >>"$LOG" 2>&1
