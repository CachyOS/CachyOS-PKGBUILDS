#!/bin/bash
# PGO training workload for git, run with the instrumented build.
# Usage: pgo-training.sh <git-build-dir> <source-repo> <scratch-dir>
# Runs everyday operations against a real repository with long history
# (git.git itself, as cloned by makepkg): clone over the pack protocol,
# status, log, diff, blame, grep, commit, checkout, merge, rebase, stash,
# repack and maintenance. Every step is best-effort: training must never
# fail the build.

B=$1 SRC=$2 T=$3
rm -rf "$T"; mkdir -p "$T/home"; cd "$T" || exit 0
# makepkg exports GIT_CONFIG_GLOBAL=/dev/null and its own GIT_CONFIG_SYSTEM
unset GIT_CONFIG_GLOBAL GIT_CONFIG_SYSTEM
export PATH="$B/bin-wrappers:$PATH" HOME="$T/home" GIT_CONFIG_NOSYSTEM=1
export GIT_AUTHOR_NAME=pgo GIT_AUTHOR_EMAIL=pgo@localhost GIT_COMMITTER_NAME=pgo GIT_COMMITTER_EMAIL=pgo@localhost
git config --global init.defaultBranch main
git config --global advice.detachedHead false
git config --global gc.auto 0

# clone through upload-pack/pack-objects/index-pack (delta resolution, hashing)
git clone -q --no-local "$SRC" repo || exit 0
cd repo || exit 0
git checkout -q -B train HEAD
old=$(git rev-list -n1 --before=2021-01-01 HEAD); mid=$(git rev-list -n1 --before=2024-01-01 HEAD)

# history and diffs
git log --oneline -n 50000 > /dev/null
git log --graph --decorate --oneline -n 3000 > /dev/null
git log -p -n 400 > /dev/null
git log --stat -n 1500 > /dev/null
git log --format='%H %an %ad %s' --date=iso -n 20000 > /dev/null
git log -n 200 -S strbuf_addf > /dev/null
git log --follow --oneline -- diff.c > /dev/null
git shortlog -sn -n 30000 HEAD > /dev/null
git rev-list --count --all > /dev/null
git rev-list --objects "$mid..HEAD" > /dev/null
git diff --stat -M "$old" "$mid" > /dev/null
git diff "$mid" HEAD -- '*.c' '*.h' > /dev/null
git diff --name-status "$old" HEAD > /dev/null
git describe --tags HEAD > /dev/null; git tag -l 'v2.*' > /dev/null; git for-each-ref > /dev/null
for f in diff.c builtin/log.c refs.c Makefile; do git blame -- "$f" > /dev/null; done
git blame -M -C -L 1,400 -- revision.c > /dev/null

# working tree: status, grep, ls-files, checkout between old and new trees
for i in 1 2 3; do git status > /dev/null; git status --porcelain=v2 --untracked-files=all > /dev/null; done
git grep -n 'static int' > /dev/null; git grep -c -i -e strbuf -e oid > /dev/null
git grep -P '^\w+\s*\(' -- '*.c' > /dev/null; git grep -w -l main "$mid" > /dev/null
git ls-files -s > /dev/null; git ls-tree -r HEAD > /dev/null
git cat-file --batch-all-objects --batch-check > /dev/null
git checkout -q "$old"; git status --short > /dev/null; git checkout -q train

# committing, branching, merging, rebasing, cherry-picking, stashing, patches
for i in $(seq 1 40); do
  sed -i "1s/^/\/* pgo $i *\/\n/" "$(git ls-files '*.c' | sed -n "${i}p")"
  git add -A && git commit -q -m "pgo commit $i"
done
git checkout -q -b side HEAD~20
for i in $(seq 1 10); do echo "side $i" >> README.md; git commit -q -am "side $i"; done
git merge -q --no-edit train > /dev/null 2>&1 || git merge --abort
git checkout -q -b rebased train~10 && git rebase -q side > /dev/null 2>&1 || git rebase --abort
git checkout -q train
git cherry-pick side~3 > /dev/null 2>&1 || git cherry-pick --abort
echo change >> Makefile; git stash -q; git stash pop -q; git checkout -q -- Makefile
git format-patch -q -o "$T/patches" HEAD~15 && git checkout -q -b applied HEAD~15 &&
  git am -q "$T"/patches/*.patch > /dev/null 2>&1 || git am --abort
git checkout -q train
git worktree add -q "$T/wt" "$mid" && git -C "$T/wt" status > /dev/null && git worktree remove --force "$T/wt"
git archive --format=tar HEAD > /dev/null; git archive --format=tar.gz "$mid" > /dev/null

# packing and maintenance (delta search, zlib, commit-graph, midx, fsck)
git pack-objects --revs --stdout --window=10 --depth=20 > /dev/null <<< "$mid..HEAD"
git repack -q -ad
git commit-graph write --reachable --changed-paths
git multi-pack-index write
git log --oneline -n 30000 -- refs.c > /dev/null   # bloom filters
git fsck --connectivity-only > /dev/null 2>&1
git count-objects -v > /dev/null

# large working tree: ~70k files with nested .gitignore rules (status, add,
# index name-hash and untracked/ignored scanning behave differently at scale)
git checkout -q train
mkdir "$T/big" && cd "$T/big" && git init -q
for i in $(seq 1 15); do cp -al "$T/repo" "d$i" && rm -rf "d$i/.git"; done
for i in $(seq 1 15); do for j in $(seq 1 100); do : > "d$i/u$j.tmp"; : > "d$i/o$j.o"; done; done
git add -A && git commit -q -m big
for i in 1 2 3; do git status > /dev/null; done
git status --porcelain=v2 -uall > /dev/null; git status --ignored > /dev/null
git ls-files -o --exclude-standard > /dev/null; git clean -ndx > /dev/null
find d1 d2 -name '*.c' -exec touch {} +; git status > /dev/null; git update-index -q --refresh
for f in $(git ls-files 'd3/*.c' | head -n 300); do sed -i '1s/^/\/* x *\/\n/' "$f"; done   # sed -i: new inode, other hardlinks untouched
git status > /dev/null; git diff --stat > /dev/null; git add -u && git commit -q -m mod
git checkout -q HEAD~1 && git checkout -q main
git reset -q --hard HEAD~1; git status > /dev/null

cd "$T"; rm -rf "$T"
exit 0
