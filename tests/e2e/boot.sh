#!/usr/bin/env bash
# Builds a throwaway WordPress with this plugin installed as it ships, then serves it until stopped.
# Playwright starts and stops it (playwright.config.js); run it by hand to look at the site yourself.
# The same file in every Honeill plugin: what differs is in plugin.json.
#
# Settings, all optional (environment):
#   WP_VERSION      latest (default), nightly or a version number
#   WP_PORT         default: "port" in plugin.json
#   WP_DB_HOST      default 127.0.0.1:3306      WP_DB_USER      default root
#   WP_DB_PASSWORD  default empty               WP_DB_NAME      default honeill_e2e_<plugin>
#   WP_E2E_DIR      where sites are built; default ~/.cache/honeill-e2e (never inside the repository)
#
#   boot.sh --database   only checks that the database server lets it in, then stops (tests/check.sh asks first)
set -euo pipefail

here=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
repo=$(cd "$here/../.." && pwd)
setting() {
    php -r '$v = json_decode((string) file_get_contents($argv[1]), true)[$argv[2]] ?? ""; echo is_array($v) ? implode("\n", $v) : $v;' "$here/plugin.json" "$1"
}

slug=$(setting slug)
port=${WP_PORT:-$(setting port)}
version=${WP_VERSION:-latest}
db_host=${WP_DB_HOST:-127.0.0.1:3306}
db_user=${WP_DB_USER:-root}
db_password=${WP_DB_PASSWORD:-}
db_name=${WP_DB_NAME:-honeill_e2e_$(echo "${slug#honeill-}" | tr - _)}
root=${WP_E2E_DIR:-${XDG_CACHE_HOME:-$HOME/.cache}/honeill-e2e}
mkdir -p "$root"
root=$(cd "$root" && pwd)
dir=$root/$slug
site=$dir/site

# This script deletes $dir and drops $db_name, so both have to be unmistakably its own.
if [[ ! $db_name =~ ^honeill_e2e_[a-z0-9_]+$ ]]; then
    echo "WP_DB_NAME must start with honeill_e2e_ (the database is dropped and made again): $db_name" >&2
    exit 1
fi
if [[ $dir/ == "$repo"/* ]]; then
    echo "WP_E2E_DIR must be outside the repository: WordPress deletes plugin folders, and the checks read every file here." >&2
    exit 1
fi
if [ -e "$dir" ] && [ ! -e "$dir/.honeill-e2e" ]; then
    echo "$dir exists and this script did not make it: not deleting it." >&2
    exit 1
fi

# Runs a command that downloads something, and tries twice more if it fails.
fetch() {
    "$@" || { sleep 5 && "$@"; } || { sleep 20 && "$@"; }
}

# Signs in to the database server and, given a name, drops that database and makes it again.
database() {
    php -r '
        if (!class_exists("mysqli")) {
            fwrite(STDERR, "This PHP has no mysqli extension, which WordPress needs.\n");
            exit(1);
        }
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        list($host, $rest) = array_pad(explode(":", $argv[1], 2), 2, "");
        try {
            $db = ctype_digit($rest) || $rest === "" ? new mysqli($host, $argv[2], $argv[3], "", (int) $rest ?: 3306) : new mysqli($host, $argv[2], $argv[3], "", 3306, $rest);
            if ($argv[4] !== "") {
                $db->query("DROP DATABASE IF EXISTS `$argv[4]`");
                $db->query("CREATE DATABASE `$argv[4]` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            }
        } catch (mysqli_sql_exception $e) {
            fwrite(STDERR, "The browser tests need a MySQL or MariaDB server, and the one at $argv[1] did not let \"$argv[2]\" in or make the database: " . $e->getMessage() . "\nStart one, or say where it is: WP_DB_HOST (host:port, or localhost:/path/to/its.sock), WP_DB_USER, WP_DB_PASSWORD.\n");
            exit(1);
        }
    ' "$db_host" "$db_user" "$db_password" "${1:-}"
}
if [ "${1:-}" = --database ]; then
    database
    exit
fi
database "$db_name"

if command -v wp >/dev/null 2>&1; then
    wp_cli=(wp)
else
    # In a folder of its own: WordPress adds a site's folders to its address when WP-CLI sits in a folder above it.
    cli=$root/wp-cli/wp-cli.phar
    if [ ! -s "$cli" ]; then
        echo "Downloading WP-CLI"
        mkdir -p "$root/wp-cli"
        phar=https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar
        fetch curl -fsSL -o "$cli.$$" "$phar"
        expected=$(fetch curl -fsSL "$phar.sha512")
        if [ "${expected%% *}" != "$(php -r 'echo hash_file("sha512", $argv[1]);' "$cli.$$")" ]; then
            rm -f "$cli.$$"
            echo "The WP-CLI download does not match its checksum." >&2
            exit 1
        fi
        mv "$cli.$$" "$cli"
    fi
    wp_cli=(php "$cli")
fi

rm -rf "$dir"
mkdir -p "$site"
touch "$dir/.honeill-e2e"

# WP-CLI for this site, for the tests and for looking around by hand: <dir>/wp plugin list
{
    echo '#!/usr/bin/env bash'
    printf 'exec'
    printf ' %q' "${wp_cli[@]}" --allow-root "--path=$site"
    echo ' "$@"'
} > "$dir/wp"
chmod +x "$dir/wp"

echo "WordPress ($version) in $site"
fetch "$dir/wp" core download --version="$version" --force --quiet

"$dir/wp" config create --dbname="$db_name" --dbuser="$db_user" --dbpass="$db_password" --dbhost="$db_host" --skip-check --quiet --extra-php <<PHP
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', '$dir/debug.log' );
define( 'WP_DEBUG_DISPLAY', false );
define( 'SCRIPT_DEBUG', true );
define( 'AUTOMATIC_UPDATER_DISABLED', true );
PHP

# Logins that exist only in this site. tests/e2e/support/site.js signs in with the same three.
"$dir/wp" core install --url="http://127.0.0.1:$port" --title="$slug" --admin_user=admin --admin_password=password --admin_email=admin@example.test --skip-email --quiet
if [ "$("$dir/wp" option get siteurl)" != "http://127.0.0.1:$port" ]; then
    echo "WordPress took its address to be $("$dir/wp" option get siteurl), not http://127.0.0.1:$port." >&2
    exit 1
fi
"$dir/wp" user create editor editor@example.test --role=editor --user_pass=password --quiet
"$dir/wp" user create subscriber subscriber@example.test --role=subscriber --user_pass=password --quiet
# Avatars are pictures from another site, which the browser would fetch itself.
"$dir/wp" option update show_avatars 0 --quiet

# A companion comes from the checkout next to this one when there is one, otherwise from WordPress.org.
for companion in $(setting companions); do
    if [ -d "$repo/../$companion/.git" ]; then
        bash "$repo/tests/package.sh" "$site/wp-content/plugins/$companion" "$repo/../$companion"
    else
        fetch "$dir/wp" plugin install "$companion"   # not --quiet, which hides why it failed
    fi
    "$dir/wp" plugin activate "$companion" --quiet
done

mkdir -p "$site/wp-content/mu-plugins"
cp "$here/test-site.php" "$site/wp-content/mu-plugins/honeill-e2e.php"

# The plugin as it ships: a copy, never a link. WordPress deletes plugin folders when it uninstalls.
bash "$repo/tests/package.sh" "$site/wp-content/plugins/$slug"
"$dir/wp" plugin activate "$slug" --quiet

# Served without PHP's own compiler (JIT), as WordPress hosts run it. setup-php switches it on in GitHub Actions, in a mode
# (1235) in which PHP sometimes gives a wrong result for right code: an array without one of its keys, for example.
mkdir "$dir/php"
echo 'opcache.jit=disable' > "$dir/php/no-jit.ini"
export PHP_INI_SCAN_DIR="${PHP_INI_SCAN_DIR-}:$dir/php"

echo "Serving http://127.0.0.1:$port (admin / password); the server's own output is in $dir/server.log"
exec "$dir/wp" server --host=127.0.0.1 --port="$port" > "$dir/server.log" 2>&1
