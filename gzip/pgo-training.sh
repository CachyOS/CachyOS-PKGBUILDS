#!/bin/bash
# PGO training workload for gzip, run against the instrumented build.
# Usage: pgo-training.sh <gzip-binary> <corpus-dir> <scratch-dir>
# Corpus: the gnulib + gzip source trees (C, docs, scripts) and compiled
# binaries, compressed and decompressed at the levels people actually use.
# Every step is best-effort: training must never fail the build.

GZ=$1 CORPUS=$2 T=$3
rm -rf "$T"; mkdir -p "$T"; cd "$T" || exit 0

# Uncompressed tarballs, like `tar -z` feeds to gzip: source text and binaries.
tar -cf src.tar -C "$CORPUS" --exclude=.git gnulib/lib gnulib/m4 gnulib/doc gnulib/build-aux gzip 2>/dev/null
tar -cf bin.tar --exclude='*.gcda' -C "$CORPUS" $(cd "$CORPUS" && find gzip -name '*.o' -o -name gzip -type f) \
  -C / usr/lib/libc.so.6 usr/lib/libstdc++.so.6 usr/bin/bash 2>/dev/null

# Compression levels: default (6, also tar -z), fast and best, plus -3 and --rsyncable.
for f in src.tar bin.tar; do
  for l in 6 1 9 3; do "$GZ" -"$l" -c "$f" > "$f.$l.gz"; done
  "$GZ" --rsyncable -c "$f" > "$f.r.gz"
done
"$GZ" -9 -c src.tar > packed.bin; "$GZ" -c packed.bin > packed.bin.gz   # incompressible input: stored blocks

# Decompression and integrity tests (gunzip/zcat are the most common use).
for z in *.gz; do
  "$GZ" -dc "$z" > /dev/null
  "$GZ" -t "$z"
done
for i in 1 2 3; do "$GZ" -dc src.tar.6.gz > /dev/null; done

# Streaming through pipes, as tar -z and shell pipelines do.
tar -cf - -C "$CORPUS" gzip 2>/dev/null | "$GZ" -c | "$GZ" -dc > /dev/null

# Many small files: in-place compress/decompress, recursive mode, multi-member streams.
# Flatten the paths in one tar stream instead of running tr and cp for every file.
mkdir small && (cd "$CORPUS" && find gnulib/modules gnulib/tests -type f -print0 | head -z -n 3000) |
  tar -C "$CORPUS" --hard-dereference -cf - --null -T - |
  tar -C small --transform='s,/,_,g' -xmf -
"$GZ" -r small && "$GZ" -dr small
cat small/* | "$GZ" -c > multi.gz; "$GZ" -c src.tar >> multi.gz; "$GZ" -dc multi.gz > /dev/null
for f in $(ls small | head -n 500); do "$GZ" -9 -c "small/$f" | "$GZ" -dc > /dev/null; done
"$GZ" -l src.tar.6.gz > /dev/null

rm -rf "$T"
exit 0
