#!/bin/bash
# Supreme atomic deploy. Usage:
#   tools/deploy.sh <repo-relative-file> [more files...]   deploy
#   tools/deploy.sh --rollback <timestamp>                 undo a deploy
# Guarantees: git is pushed first, PHP files are linted ON THE SERVER before
# anything swaps, swaps are atomic renames inside the container, caches flush,
# and a smoke check of home/shop/product/cart/checkout runs after. No file in
# docroot is ever left half-written; a lint or push failure stops before any swap.
set -euo pipefail
cd "$(dirname "$0")/.."
HOST=root@5.183.33.198
CONTAINER=supreme-migration-wordpress-1
DOCROOT=/var/www/html
SITE=https://www.supremeautoparts.co.ke
export SSH_ASKPASS_REQUIRE=force DISPLAY=x
SSHO="-o StrictHostKeyChecking=no -o ConnectTimeout=15"
ssh_run(){ ssh $SSHO $HOST "$@"; }
scp_up(){ scp $SSHO "$@"; }

if [ "${1:-}" = "--rollback" ]; then
  TS="${2:?timestamp from the deploy output}"
  D=/tmp/sa-deploy-$TS
  ssh_run "docker exec $CONTAINER sh -c 'for b in $D/rollback/*/*; do [ -f \"\$b\" ] || continue; rel=\${b#$D/rollback/}; mv \"\$b\" $DOCROOT/\"\$rel\"; done; chown -R www-data:www-data $DOCROOT/wp-content 2>/dev/null || true'"
  echo "Rolled back $TS. Flushing cache:"
  echo '<?php wp_cache_flush();' | ssh_run "docker exec -i $CONTAINER wp --allow-root eval-file -"
  exit 0
fi

[ $# -ge 1 ] || { echo "no files given"; exit 1; }
FILES=("$@")

# 1. Everything to be deployed must be committed and on origin/main.
for f in "${FILES[@]}"; do
  [ -f "$f" ] || { echo "missing: $f"; exit 1; }
  git ls-files --error-unmatch "$f" >/dev/null 2>&1 || { echo "untracked in git: $f - commit first"; exit 1; }
  git diff --quiet -- "$f" && git diff --cached --quiet -- "$f" || { echo "uncommitted changes in $f - commit first"; exit 1; }
done
LOCAL=$(git rev-parse HEAD); REMOTE=$(git rev-parse origin/main)
[ "$LOCAL" = "$REMOTE" ] || { echo "HEAD not pushed to origin/main - push first"; exit 1; }

TS=$(date +%Y%m%d%H%M%S)
D=/tmp/sa-deploy-$TS
echo "deploy $TS: ${FILES[*]}"
for f in "${FILES[@]}"; do scp_up "$f" "$HOST:$D-in/$(basename "$f")"; done 2>/dev/null || {
  ssh_run "mkdir -p $D-in"
  for f in "${FILES[@]}"; do scp_up "$f" "$HOST:$D-in/$(basename "$f")"; done
}

# 2. Copy into the container's /tmp and lint PHP BEFORE any swap. Abort on any error.
ssh_run "docker exec $CONTAINER mkdir -p $D/stage $D/rollback"
for f in "${FILES[@]}"; do
  ssh_run "docker cp $D-in/$(basename "$f") $CONTAINER:$D/stage/$(basename "$f")"
  case "$f" in *.php)
    ssh_run "docker exec $CONTAINER php -l $D/stage/$(basename "$f")" >/dev/null || { echo "LINT FAILED: $f - nothing was swapped"; ssh_run "rm -rf $D $D-in"; exit 1; } ;;
  esac
done

# 3. Back up current docroot copies, then atomic rename each into place.
for f in "${FILES[@]}"; do
  ssh_run "docker exec $CONTAINER sh -c 'mkdir -p $D/rollback/$(dirname "$f"); cp $DOCROOT/$f $D/rollback/$f 2>/dev/null || true; mv $D/stage/$(basename "$f") $DOCROOT/$f; chown www-data:www-data $DOCROOT/$f'"
done
ssh_run "rm -rf $D-in"

# 4. Cache flush.
echo '<?php wp_cache_flush(); if(function_exists("opcache_reset")) opcache_reset();' | ssh_run "docker exec -i $CONTAINER wp --allow-root eval-file -" >/dev/null

# 5. Smoke check. Any non-200 prints the rollback hint.
FAIL=0
for u in "/" "/shop/" "/product/bosch-map-sensor-0281002401/" "/cart/" "/checkout/"; do
  code=$(curl -sL -o /dev/null -w "%{http_code}" -m 20 "$SITE$u" || echo 000)
  echo "$code $u"; [ "$code" = 200 ] || FAIL=1
done
if [ $FAIL = 1 ]; then
  echo "SMOKE FAILED - rollback with: tools/deploy.sh --rollback $TS"; exit 1
fi
echo "OK $TS (rollback kept at $D/rollback on the server)"
