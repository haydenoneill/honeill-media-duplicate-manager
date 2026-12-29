#!/usr/bin/env bash
# What ships: this folder as it is now, uncommitted and untracked files included, through the export-ignore
# rules in .gitattributes. "git archive" does the filtering, so the result is what a release would hold.
# The same file in every HONeill plugin.
#
#   tests/package.sh                         lists the files
#   tests/package.sh <folder>                copies them into <folder>
#   tests/package.sh <folder> <repository>   the same for another checkout (a companion plugin next to this one)
set -euo pipefail

repo=$(cd "${2:-$(dirname "${BASH_SOURCE[0]}")/..}" && pwd)
objects=$(git -C "$repo" rev-parse --path-format=absolute --git-path objects)
scratch=$(mktemp -d)
trap 'rm -rf "$scratch"' EXIT

# The tree is built in a scratch index and object store: nothing in the repository is written or staged.
export GIT_INDEX_FILE="$scratch/index" GIT_OBJECT_DIRECTORY="$scratch/objects" GIT_ALTERNATE_OBJECT_DIRECTORIES="$objects"
mkdir "$scratch/objects"
git -C "$repo" add --all
tree=$(git -C "$repo" write-tree)

if [ $# -eq 0 ]; then
    git -C "$repo" archive "$tree" | tar -t | grep -v '/$'
else
    mkdir -p "$1"
    git -C "$repo" archive "$tree" | tar -x -C "$1"
fi
