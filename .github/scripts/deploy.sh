#!/usr/bin/env bash
# Copy this plugin to one WordPress server over SSH. Run by .github/workflows/deploy.yml.
#
# Env (all required): SSH_HOST SSH_USER PLUGINS_PATH TAG
#   PLUGINS_PATH is relative to the SSH user's home, e.g. <host>/html/wp-content/plugins
# Env (optional): TARGET (label for .version.json), GITHUB_ACTOR, GITHUB_SHA
#
# Steps: stamp the tag into the plugin header (the repo copy is not changed), turn maintenance
# mode on, replace the plugin folder, write .version.json, flush the cache, turn maintenance mode
# off, then check the plugin is active and the site answers. There is no automatic rollback: to
# undo, deploy the previous tag.

set -Eeuo pipefail

SLUG="wordpress-ada-pipeline-plugin"
: "${SSH_HOST:?}" "${SSH_USER:?}" "${PLUGINS_PATH:?}" "${TAG:?}"

VERSION="${TAG#v}"
[[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "::error::Tag '$TAG' is not vX.Y.Z"; exit 1; }
# rm -rf runs on the server, so only accept the shape we expect.
[[ "$PLUGINS_PATH" =~ ^[A-Za-z0-9._/-]+/wp-content/plugins$ && "$PLUGINS_PATH" != /* && "$PLUGINS_PATH" != *..* ]] \
  || { echo "::error::PLUGINS_PATH must be a relative path ending in /wp-content/plugins"; exit 1; }

WP_ROOT="${PLUGINS_PATH%/wp-content/plugins}"
REMOTE_DIR="$PLUGINS_PATH/$SLUG"
SSH_OPTS=(-i "$HOME/.ssh/deploy_key" -o IdentitiesOnly=yes -o BatchMode=yes -o StrictHostKeyChecking=yes)
ssh_run() { ssh "${SSH_OPTS[@]}" "$SSH_USER@$SSH_HOST" "$@"; }
wp_run() { ssh_run "wp --path=\"\$HOME/$WP_ROOT\" $*"; }

echo "[1/7] Building $TAG"
BUILD="$(mktemp -d)"
trap 'rm -rf "$BUILD"' EXIT
# Tracked files only (never local files such as .env), minus the CI folder.
git archive HEAD | tar -xf - -C "$BUILD"
rm -rf "$BUILD/.github"
sed -i -E "s/^( \* Version: ).*/\1${VERSION}/" "$BUILD/$SLUG.php"
grep -qE "^ \* Version: ${VERSION}\$" "$BUILD/$SLUG.php" \
  || { echo "::error::Could not stamp the version into $SLUG.php"; exit 1; }
cat > "$BUILD/.version.json" <<JSON
{
  "plugin": "$SLUG",
  "version": "$TAG",
  "commit": "$(git rev-parse HEAD)",
  "deployed_at": "$(date -u +%Y-%m-%dT%H:%M:%SZ)",
  "deployed_by": "${GITHUB_ACTOR:-$(whoami)}",
  "target": "${TARGET:-}"
}
JSON

echo "[2/7] Maintenance mode on"
wp_run maintenance-mode activate || true
trap 'echo "::error::Deploy failed; turning maintenance mode off"; wp_run maintenance-mode deactivate || true' ERR

echo "[3/7] Replacing $REMOTE_DIR"
ssh_run "rm -rf ~/$REMOTE_DIR && mkdir -p ~/$REMOTE_DIR"
tar -czf - -C "$BUILD" . | ssh_run "tar -xzf - -C ~/$REMOTE_DIR/"

echo "[4/7] Flushing cache"
wp_run cache flush || true

echo "[5/7] Maintenance mode off"
trap - ERR
wp_run maintenance-mode deactivate || true

echo "[6/7] Checking the plugin is active"
wp_run plugin is-active "$SLUG" \
  || { echo "::error::$SLUG is not active on the server. Files are deployed; activate it, or redeploy the previous tag."; exit 1; }

echo "[7/7] Checking the site answers"
SITE_URL="$(wp_run option get home)"
curl -fsS -o /dev/null --max-time 30 "$SITE_URL" \
  || { echo "::error::$SITE_URL did not answer after the deploy. Redeploy the previous tag."; exit 1; }

echo "Deployed $SLUG $TAG to ${TARGET:-$SSH_HOST}"
