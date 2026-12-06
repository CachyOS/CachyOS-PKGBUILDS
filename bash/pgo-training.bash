# PGO training workload for bash, run by the instrumented ./bash after `make check`.
# Usage: ./bash pgo-training.bash <bash-binary> <pristine-source-dir> <scratch-dir>
# Covers what users actually run: autoconf configure, interactive startup with
# bash-completion, completion functions, and everyday scripting idioms.
# Every step is best-effort: training must never fail the build.

SH=$1 SRC=$2 T=$3
rm -rf "$T"; mkdir -p "$T"; cd "$T" || exit 0

# 1) Parser: syntax-check large real-world scripts without running them.
for f in "$SRC"/configure "$SRC"/support/* "$SRC"/examples/scripts/* /usr/share/bash-completion/bash_completion; do
  [[ -f $f ]] && "$SH" -n "$f" >/dev/null 2>&1
done

# 2) A real autoconf configure script (fork/exec, case, test, sed pipelines, here-docs).
cp -a "$SRC" "$T/cfg" &&
  (cd "$T/cfg" && CONFIG_SHELL=$SH "$SH" ./configure --prefix=/usr --with-installed-readline >/dev/null 2>&1)

# 3) Interactive startup with bash-completion, then run real completion functions.
if [[ -r /usr/share/bash-completion/bash_completion ]]; then
  cat > "$T/rc" <<'EOF'
. /usr/share/bash-completion/bash_completion
_pgo_complete() {  # simulate pressing <TAB> on "$*"
  local line=$* spec func
  COMP_LINE=$line COMP_POINT=${#line} COMP_TYPE=9 COMP_KEY=9
  read -ra COMP_WORDS <<<"$line"; [[ $line == *' ' ]] && COMP_WORDS+=('')
  COMP_CWORD=$(( ${#COMP_WORDS[@]} - 1 )); COMPREPLY=()
  _comp_load -- "${COMP_WORDS[0]}" 2>/dev/null || __load_completion "${COMP_WORDS[0]}" 2>/dev/null
  spec=$(complete -p -- "${COMP_WORDS[0]}" 2>/dev/null) || return 0
  [[ $spec =~ -F\ ([^ ]+) ]] || return 0; func=${BASH_REMATCH[1]}
  "$func" "${COMP_WORDS[0]}" "${COMP_WORDS[COMP_CWORD]}" "${COMP_WORDS[COMP_CWORD-1]}" >/dev/null 2>&1
}
EOF
  for i in 1 2 3; do
    "$SH" --rcfile "$T/rc" -i -c '
      for c in cat cp ls mv rm ln mkdir chmod chown find grep sed awk tar gzip xz make cmake \
               git ssh scp rsync curl systemctl journalctl pacman makepkg man kill ps env sudo; do
        _pgo_complete "$c -"; _pgo_complete "$c --"; _pgo_complete "$c "; _pgo_complete "$c /us"
      done
      compgen -c gi >/dev/null; compgen -f /usr/ >/dev/null; compgen -v B >/dev/null' \
      </dev/null >/dev/null 2>&1
  done
  # source a broad sample of completion scripts (lots of function definitions, case, arrays)
  "$SH" -c '. /usr/share/bash-completion/bash_completion
    for f in /usr/share/bash-completion/completions/*; do . "$f"; done' >/dev/null 2>&1
fi

# 4) Everyday scripting idioms.
"$SH" -O extglob -c '
set -o pipefail
declare -A seen counts; declare -a list fields; declare -i total=0
log() { printf "%s: %s\n" "${FUNCNAME[1]:-main}" "$*"; }
upper() { local -n _ref=$1; _ref=${_ref^^}; }
parse_kv() { local IFS="="; read -r k v <<<"$1"; printf "%q=%q\n" "$k" "$v"; }

# string manipulation and pattern matching
for ((i = 0; i < 40000; i++)); do
  s="lib/module-$i/file_$((i % 37)).so.${i: -1}"
  base=${s##*/}; dir=${s%/*}; ext=${s#*.}; s2=${s//_/-}; sub=${s:4:6}
  [[ $base == file_+([0-9]).so.* ]] && list+=("$base")
  [[ $s =~ module-([0-9]+)/ ]] && total+=${#BASH_REMATCH[1]}
  case $ext in so.[0-4]) counts[low]+=1 ;; so.*) counts[high]+=1 ;; *) : ;; esac
  printf -v padded "%08d|%-12s|%x" "$i" "$sub" "$i"
done

# arrays, assoc arrays, namerefs, quoting/transform operators
for w in $(seq 1 3000); do seen[k$((w % 211))]=$w; done
for k in "${!seen[@]}"; do v=${seen[$k]}; upper k; done
arr=("a b" "c*d" "e\$f" "$(printf "x\ty")"); q=("${arr[@]@Q}"); declare -p arr q >/dev/null
mapfile -t lines < <(printf "%s\n" "${list[@]:0:2000}")
IFS=, read -ra fields <<<"one,two,,three,four"
for kv in a=1 "b=two words" "c=x=y"; do parse_kv "$kv" >/dev/null; done

# functions, recursion, command substitution, subshells, pipelines, here-docs
ack() { local m=$1 n=$2; ((m == 0)) && { r=$((n + 1)); return; }; ((n == 0)) && { ack $((m - 1)) 1; return; }; ack "$m" $((n - 1)); ack $((m - 1)) "$r"; }
ack 2 120
for i in {1..800}; do x=$(echo "$i"); y=$( (echo "$x") ); done
cat <<EOT | while IFS=: read -r name _ uid gid rest; do ((uid > 100)) && total+=1; done
$(cat /etc/passwd 2>/dev/null)
EOT
getopt_test() { local OPTIND opt; while getopts ":ab:c" opt; do case $opt in b) : "$OPTARG" ;; *) : ;; esac; done; shift $((OPTIND - 1)); }
for i in {1..3000}; do getopt_test -a -b val -c rest args; done
trap "total+=1" USR1; for i in {1..200}; do kill -USR1 $$; done; trap - USR1
eval "$(declare -p counts)"; set -- "${list[@]:0:500}"; while (($#)); do shift; done
log done "$total" "${#counts[@]}" >/dev/null
' >/dev/null 2>&1

exit 0
