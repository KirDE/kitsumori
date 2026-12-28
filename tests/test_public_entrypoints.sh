#!/bin/sh
# Serves the engine tree with a real Apache and checks which scripts are reachable.
# No PHP handler is configured: only the access decision matters.
set -eu
if ! command -v apache2 >/dev/null; then
    [ -z "${CI:-}" ] || { echo 'FAIL: apache2 is required in CI'; exit 1; }
    echo 'SKIP: apache2 is not installed'
    exit 0
fi
work=$(mktemp -d)
trap 'kill "$(cat "$work/pid" 2>/dev/null)" 2>/dev/null || true; rm -rf "$work"' EXIT
mkdir "$work/root"
git archive HEAD | tar -x -C "$work/root"
# Test the working tree, not only the last commit.
cp -R Helpers log-viewer public-entrypoints.json "$work/root/"
php -r 'require $argv[1]."/Helpers/PublicEntrypoints.php"; kirde\KobametalBot\Helpers\PublicEntrypoints::install($argv[1], "/nonexistent/config.php");' "$work/root"
echo fixture > "$work/root/.youtube-api-key"
chmod -R a+rX "$work"
modules=/usr/lib/apache2/modules
cat > "$work/apache.conf" <<CONF
ServerRoot "$work"
ServerName localhost
DefaultRuntimeDir "$work"
Listen 127.0.0.1:18089
PidFile "$work/pid"
ErrorLog "$work/error.log"
LoadModule mpm_event_module $modules/mod_mpm_event.so
LoadModule authz_core_module $modules/mod_authz_core.so
LoadModule env_module $modules/mod_env.so
LoadModule dir_module $modules/mod_dir.so
DirectoryIndex index.php
DocumentRoot "$work/root"
<Directory "$work/root">
    AllowOverride All
    Require all granted
</Directory>
CONF
apache2 -f "$work/apache.conf"
status() { curl --silent --retry 10 --retry-connrefused --retry-delay 1 --output /dev/null --write-out '%{http_code}' "http://127.0.0.1:18089/$1"; }
expect() {
    actual=$(status "$2")
    [ "$actual" = "$1" ] || { echo "FAIL: /$2 returned $actual instead of $1"; cat "$work/error.log"; exit 1; }
    echo "PASS: /$2 $1"
}
for path in '' index.php log-viewer/ log-viewer/index.php log-viewer/api.php log-viewer/js/app.js; do expect 200 "$path"; done
# The generated rules must not lift a restriction that an operator added.
echo 'Require all denied' > "$work/root/log-viewer/.htaccess"
expect 403 log-viewer/api.php
for path in Bot.php Spotify.php Instagram.php register.php alerts.php cli_platform.php Bot.php/index.php \
    Helpers/RuntimeConfig.php Modules/AiModule.php scratch/test_rich_formatting.php tests/test_migration_checksums.php \
    translations/en/common.php logs/index.php .htaccess .youtube-api-key; do expect 403 "$path"; done
