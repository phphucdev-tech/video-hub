#!/usr/bin/env bash
# Pushes the app code and server config from this checkout to the OCI VM, then reloads nginx and php-fpm.
# Run from WSL or any Linux shell: deploy/oci/deploy.sh   (override VHHUB_OCI_HOST / VHHUB_OCI_KEY if needed)
# The library itself (videos, thumbnails, titles.json) and /etc/vhhub/env are never touched here.
set -euo pipefail

HOST=${VHHUB_OCI_HOST:-ubuntu@203.0.113.10}
KEY=${VHHUB_OCI_KEY:-$HOME/.ssh/vhhub_oci}
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
SSH="ssh -i $KEY -o BatchMode=yes -o ServerAliveInterval=30"
APP_DIR=/srv/vhhub/app
STAGE=/tmp/vhhub-deploy

# Only files the web server runs. config.php comes from the example: the PC copy carries local fallbacks,
# and on the VM every setting arrives through the php-fpm pool environment.
rsync -rtO --delete --chmod=D2750,F640 -e "$SSH" \
  --include='/assets/***' --include='/partials/***' \
  --include='/index.php' --include='/api.php' --include='/player.php' --include='/share.php' \
  --include='/logout.php' --include='/auth.php' --include='/lib.php' \
  --exclude='*' \
  "$ROOT/" "$HOST:$APP_DIR/"
rsync -tO --chmod=F640 -e "$SSH" "$ROOT/config.example.php" "$HOST:$APP_DIR/config.php"
rsync -rtO -e "$SSH" "$ROOT/deploy/oci/" "$HOST:$STAGE/"

$SSH "$HOST" STAGE="$STAGE" bash -s <<'REMOTE'
set -euo pipefail
# A missing password would make config.php fall back to "change-me" on a public site: refuse to go live.
sudo grep -qE '^VHHUB_PASSWORD=.+' /etc/vhhub/env || { echo 'Missing VHHUB_PASSWORD in /etc/vhhub/env' >&2; exit 1; }
sudo grep -qE '^VHHUB_SECRET=.{32,}' /etc/vhhub/env || { echo 'Missing VHHUB_SECRET in /etc/vhhub/env' >&2; exit 1; }
sudo install -m 644 "$STAGE/nginx-vhhub.conf" /etc/nginx/sites-available/vhhub
sudo ln -sfn /etc/nginx/sites-available/vhhub /etc/nginx/sites-enabled/vhhub
sudo rm -f /etc/nginx/sites-enabled/default
sudo install -m 644 "$STAGE/php-fpm-vhhub.conf" /etc/php/8.3/fpm/pool.d/vhhub.conf
sudo rm -f /etc/php/8.3/fpm/pool.d/www.conf
sudo install -D -m 644 "$STAGE/php-fpm-env.conf" /etc/systemd/system/php8.3-fpm.service.d/vhhub.conf
rm -rf "$STAGE"
sudo systemctl daemon-reload
sudo php-fpm8.3 -t 2>&1 | tail -1
sudo nginx -t 2>&1 | tail -1
sudo systemctl restart php8.3-fpm
sudo systemctl reload nginx
curl -fsS -o /dev/null -w 'health %{http_code}\n' 'http://127.0.0.1:8080/api.php?action=health'
REMOTE
