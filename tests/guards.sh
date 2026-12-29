#!/usr/bin/env bash
# Guards on what this public repository holds and what it ships. tests/check.sh and CI both run this file.
# The same file in every HONeill plugin: what ships is listed in tests/ships.txt.
#
#   1. No file is named like a confidential document, an environment file, a database export or a private key.
#      It reads names, not contents. A reviewed exception goes in GUARD_ALLOW (an extended regular expression
#      matched against the whole path).
#   2. No file names a real staging host. example.sg-host.com is the placeholder; say "the staging site".
#   3. The release package (tests/package.sh: what "git archive" ships) holds exactly the files in
#      tests/ships.txt.
#   4. The version is the same in the plugin's header, its version constant and "Stable tag" in readme.txt.
#   5. Every shipped PHP file starts with the ABSPATH guard, which WordPress.org's Plugin Check insists on. It leaves out
#      uninstall.php, which has its own, and libraries.
#   6. In normal text the name is written HONeill. Code names, slugs and addresses keep their spelling.
#
# The first three and the last read the folder as it is now: the files Git tracks and the ones it would add, never what
# .gitignore leaves out.
set -uo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.." || exit 1
export LC_ALL=C

failed=0

secrets='(^|/)\.env($|\.)|(^|/)(wp-config|key)\.php$|(^|/)\.(htpasswd|netrc|npmrc|pgpass)$|(^|/)auth\.json$'
secrets="$secrets"'|(^|/)id_(rsa|dsa|ecdsa|ed25519)$|\.(pem|key|p12|pfx|jks|keystore|ppk|kdbx)$'
dumps='\.(sql|dump|bak|sqlite3?|mmdb|har|log)(\.(gz|zip|bz2|xz))?$|\.(zip|tar|tgz|gz|7z|rar)$'
words='audits?|pen-?tests?|findings|risk-?(register|assessment)s?|incidents?|post-?mortems?|evidence|legal|dpia|inventor(y|ies)|credentials|secrets|passwords'
folders="(^|/)($words)/"
documents="(^|/)[^/]*($words)[^/]*\.(md|txt|pdf|docx?|xlsx?|csv|html?|ya?ml|json)$"

hits=$(git -c core.quotepath=off ls-files -co --exclude-standard \
    | grep -Ei -- "$secrets|$dumps|$folders|$documents" \
    | grep -Ev -- '(^|/)\.env\.(example|sample|dist|template)$' \
    | grep -Ev -- "${GUARD_ALLOW:-^\$}")
if [ -n "$hits" ]; then
    echo 'FAIL no file looks confidential. Keep these out of a public repository, or add a reviewed exception to GUARD_ALLOW:'
    echo "$hits" | sed 's/^/     /'
    failed=1
else
    echo 'ok   no file looks confidential'
fi

hits=$(git grep --untracked -nIiE '[a-z0-9-]+\.sg-host\.com' -- . | grep -viE '(^|[^a-z0-9-])example\.sg-host\.com' | cut -d: -f1,2)
if [ -n "$hits" ]; then
    echo 'FAIL no staging host is named. Write "the staging site" instead:'
    echo "$hits" | sed 's/^/     /'
    failed=1
else
    echo 'ok   no staging host is named'
fi

expected=$(grep -v '^#' tests/ships.txt | sed '/^[[:space:]]*$/d' | sort)
if shipped=$(bash tests/package.sh | sort) && [ -n "$shipped" ] && [ "$shipped" = "$expected" ]; then
    echo "ok   the package is exactly tests/ships.txt ($(echo "$shipped" | wc -l | tr -d ' ') files)"
else
    echo 'FAIL the package is not exactly tests/ships.txt. Keep a file out with an export-ignore line in .gitattributes, or list it:'
    comm -23 <(echo "$shipped") <(echo "$expected") | sed '/^$/d; s/^/     would ship, not on the list: /'
    comm -13 <(echo "$shipped") <(echo "$expected") | sed '/^$/d; s/^/     on the list, not in the package: /'
    failed=1
fi

main=$(grep -l 'Plugin Name:' ./*.php | head -1)
header=$(sed -n 's/^[[:space:]*]*Version:[[:space:]]*//p' "$main" | head -1 | tr -d '[:space:]')
constant=$(sed -n "s/^const HONEILL_[A-Z]*_VERSION = '\(.*\)';.*/\1/p" "$main" | head -1)
stable=$(sed -n 's/^Stable tag:[[:space:]]*//p' readme.txt | head -1 | tr -d '[:space:]')
if [ -n "$header" ] && [ "$header" = "$constant" ] && [ "$header" = "$stable" ]; then
    echo "ok   the version is $header everywhere"
else
    echo "FAIL the version differs: header \"$header\", constant \"$constant\", Stable tag \"$stable\""
    failed=1
fi

hits=$(bash tests/package.sh | grep '\.php$' | grep -vE '^(uninstall\.php$|vendor)' \
    | while IFS= read -r file; do grep -qE "^(if \(!)?defined\('ABSPATH'\)" "$file" || echo "$file"; done)
if [ -n "$hits" ]; then
    echo "FAIL every shipped PHP file has the guard. Start these with: if (!defined('ABSPATH')) { exit; }"
    echo "$hits" | sed 's/^/     /'
    failed=1
else
    echo 'ok   every shipped PHP file has the ABSPATH guard'
fi

hits=$(git grep --untracked -nIE '(^|[^-])Honei[l]l([^_\\[:alnum:]]|$)' -- . | cut -d: -f1,2)
if [ -n "$hits" ]; then
    echo 'FAIL the name is written HONeill in normal text. Only code names, slugs and addresses are spelled another way:'
    echo "$hits" | sed 's/^/     /'
    failed=1
else
    echo 'ok   the name is written HONeill in normal text'
fi

exit $failed
