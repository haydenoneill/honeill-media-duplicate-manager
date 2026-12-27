#!/usr/bin/env bash
# Everything CI checks but WordPress's Plugin Check, in one command. The same file in every Honeill plugin.
#
#   tests/check.sh             every check below, in this order, stopping at the first that fails
#   tests/check.sh --quick     the same without the browser tests
#   tests/check.sh <check>...  only the checks named; CI runs them this way, one a job
#
#   syntax     every PHP file parses, on the PHP that runs this (CI: the oldest and the newest supported)
#   unit       php tests/run.php, and any tests/*.test.js
#   standards  PHPCompatibilityWP from the plugin's "Requires PHP" up, then WordPress's checks (.phpcs.xml.dist)
#   analysis   PHPStan (phpstan.neon.dist)
#   guards     nothing confidential, no staging host, the package is exactly tests/ships.txt, one version (tests/guards.sh)
#   browser    the plugin as it ships, on a real WordPress, in a real browser (tests/e2e)
#
# It needs Git, PHP 7.4 or newer and Composer. The browser tests also need PHP's mysqli extension, Node 22.12 or
# newer with pnpm, and a MySQL or MariaDB server that is running. They look for the server at 127.0.0.1:3306 and
# sign in as "root" with no password; WP_DB_HOST (host:port, or localhost:/path/to/its.sock), WP_DB_USER and
# WP_DB_PASSWORD say otherwise. They build their WordPress in ~/.cache/honeill-e2e and drop and remake their own
# database, honeill_e2e_<plugin>. tests/e2e/boot.sh lists every setting.
#
# The first run installs the pinned tools: PHP_CodeSniffer and PHPStan into tests/tools/vendor, Playwright into
# tests/e2e/node_modules and its browser into Playwright's own cache. Nothing is installed anywhere else.
set -uo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.." || exit 1

steps=''
quick=''
for arg; do
    case $arg in
        --quick) quick=1 ;;
        -h | --help)
            sed -n '2,/^set /s/^# \{0,1\}//p' tests/check.sh
            exit 0
            ;;
        syntax | unit | standards | analysis | guards | browser) steps="$steps $arg" ;;
        *)
            echo "tests/check.sh: no check or option called \"$arg\". tests/check.sh --help lists them." >&2
            exit 2
            ;;
    esac
done
if [ -z "$steps" ]; then
    steps='syntax unit standards analysis guards'
    [ -n "$quick" ] || steps="$steps browser"
fi

label() {
    case $1 in
        syntax) echo "PHP syntax (PHP $(php -r 'echo PHP_VERSION;'))" ;;
        unit) echo 'Unit tests (tests/run.php)' ;;
        standards) echo 'Coding standards (PHPCompatibilityWP, .phpcs.xml.dist)' ;;
        analysis) echo 'Static analysis (PHPStan)' ;;
        guards) echo 'Guards and package (tests/guards.sh)' ;;
        browser) echo 'Browser tests (tests/e2e)' ;;
    esac
}

# Runs a command that only matters when it fails: its output is shown then, and not otherwise.
quietly() {
    local output
    if ! output=$("$@" 2>&1); then
        printf '%s\n' "$output"
        return 1
    fi
}

tools() {
    [ -d tests/tools/vendor ] || echo 'First run: installing PHP_CodeSniffer and PHPStan into tests/tools/vendor.'
    quietly composer install --working-dir=tests/tools --no-interaction --no-progress || return 1
    if ! tests/tools/vendor/bin/phpcs -i | grep -q PHPCompatibilityWP; then
        echo 'PHP_CodeSniffer cannot see the WordPress standards: the Composer plugin that registers them did not run.'
        echo 'Composer skips plugins when it runs as root: set COMPOSER_ALLOW_SUPERUSER=1 and run this again.'
        return 1
    fi
}

syntax() {
    local status=0 files=0 file
    while IFS= read -r -d '' file; do
        files=$((files + 1))
        php -l -n "$file" > /dev/null 2>&1 || {
            php -l -n "$file"
            status=1
        }
    done < <(git ls-files -co --exclude-standard -z -- '*.php')
    [ $status -ne 0 ] || echo "$files files parse."
    return $status
}

unit() {
    local output file
    if ! output=$(php tests/run.php 2>&1); then
        printf '%s\n' "$output"
        return 1
    fi
    printf '%s\n' "$output" | tail -n 1
    for file in tests/*.test.js; do
        [ -e "$file" ] || continue
        node "$file" || return 1
    done
}

standards() {
    local requires
    tools || return 1
    requires=$(sed -n 's/^[[:space:]*]*Requires PHP:[[:space:]]*\([0-9][0-9.]*\).*/\1/p' ./*.php | head -n 1)
    if [ -z "$requires" ]; then
        echo 'No "Requires PHP:" line in the plugin header, so there is no oldest PHP to check against.'
        return 1
    fi
    printf 'PHPCompatibilityWP, PHP %s and newer: ' "$requires"
    tests/tools/vendor/bin/phpcs --standard=PHPCompatibilityWP --runtime-set testVersion "$requires-" --extensions=php --ignore=vendor/,vendor-prefixed/,node_modules/ . || return 1
    printf "no findings.\nWordPress's checks (.phpcs.xml.dist): "
    tests/tools/vendor/bin/phpcs --standard=.phpcs.xml.dist || return 1
    echo 'no findings.'
}

analysis() {
    tools || return 1
    tests/tools/vendor/bin/phpstan analyse --no-progress --memory-limit=1G
}

guards() {
    bash tests/guards.sh
}

browser() {
    [ -d tests/e2e/node_modules ] || echo 'First run: installing Playwright into tests/e2e/node_modules, and its browser.'
    # From its own folder: Corepack reads the pinned pnpm from the package.json of the folder it is run in. The first
    # time, it would ask before downloading it, and "quietly" would hide the question.
    (
        cd tests/e2e || exit 1
        export COREPACK_ENABLE_DOWNLOAD_PROMPT=0
        quietly pnpm install --frozen-lockfile || exit 1
        quietly pnpm exec playwright install chromium || exit 1
        pnpm exec playwright test
    )
}

missing=''
need() {
    command -v "$1" > /dev/null 2>&1 || missing="$missing
  $2"
}
need git 'Git'
case " $steps " in
    *' syntax '* | *' unit '* | *' standards '* | *' analysis '* | *' browser '*) need php 'PHP 7.4 or newer' ;;
esac
case " $steps " in
    *' standards '* | *' analysis '*) need composer 'Composer (https://getcomposer.org)' ;;
esac
case " $steps " in
    *' browser '*)
        need node 'Node 22.12 or newer'
        need pnpm 'pnpm ("corepack enable pnpm" turns on the one that comes with Node)'
        ;;
esac
if [ -n "$missing" ]; then
    echo "tests/check.sh needs these and could not find them:$missing" >&2
    exit 1
fi
case " $steps " in
    *' browser '*) bash tests/e2e/boot.sh --database || exit 1 ;;
esac

total=$(echo "$steps" | wc -w | tr -d ' ')
passed=0
took() {
    echo "$((SECONDS / 60)) min $((SECONDS % 60)) s"
}
for step in $steps; do
    printf '\n== %s of %s: %s\n' "$((passed + 1))" "$total" "$(label "$step")"
    if ! "$step"; then
        printf '\nFAILED: %s. What it found is above. Run it alone with: tests/check.sh %s\n' "$(label "$step")" "$step"
        echo "Check $((passed + 1)) of $total failed after $(took): $passed passed, $((total - passed - 1)) not run."
        exit 1
    fi
    passed=$((passed + 1))
done

echo
if [ -n "$quick" ]; then
    echo "All checks passed ($total) in $(took). The browser tests were left out (--quick)."
else
    echo "All checks passed ($total) in $(took)."
fi
