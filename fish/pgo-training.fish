# PGO training workload for fish, run by the instrumented fish.
# Usage: fish --no-config pgo-training.fish <fish-binary> <fish-source-dir> <scratch-dir>
# Covers interactive use: startup with a config, completions (what <TAB> runs),
# prompts including the git prompt, history, abbreviations, and everyday
# scripting with the builtins. Uses only the source tree, no network.

set -l fish $argv[1]
set -l src $argv[2]
set -l T $argv[3]
rm -rf $T; mkdir -p $T/config/fish/conf.d $T/data $T/home
set -gx XDG_CONFIG_HOME $T/config
set -gx XDG_DATA_HOME $T/data
set -gx HOME $T/home
set -gx GIT_OPTIONAL_LOCKS 0

# 1) interactive startup with a typical user config
printf '%s\n' \
    'set -g fish_greeting' \
    'abbr -a gs git status; abbr -a gco git checkout; abbr -a ll ls -lah' \
    'alias la "ls -A"' \
    'set -gx EDITOR nano; fish_add_path -g /usr/local/bin' \
    'function mkcd; mkdir -p $argv[1]; and cd $argv[1]; end' \
    'if status is-interactive; set -g fish_color_command blue; end' >$T/config/fish/config.fish
for i in (seq 15)
    $fish -i -c 'fish_prompt >/dev/null; fish_right_prompt >/dev/null; abbr --list >/dev/null' </dev/null >/dev/null 2>&1
end

# 2) completions: load and run completion scripts (A-L), like pressing <TAB>
$fish -c '
    set -l n 0
    # fish globs have no [a-l] character classes: filter with string match
    for f in (string match -r "/[a-l][^/]*\\.fish\$" -- '$src'/share/completions/*.fish)
        set -l cmd (string replace -r ".fish\$" "" -- (path basename $f))
        complete -C "$cmd -" >/dev/null 2>&1
        complete -C "$cmd --" >/dev/null 2>&1
        complete -C "$cmd " >/dev/null 2>&1
        set n (math $n + 1)
    end
    complete -C "ls /usr/" >/dev/null; complete -C "cd ../" >/dev/null
    complete -C "set fish_" >/dev/null; complete -C "functions __fish_" >/dev/null
' >/dev/null 2>&1

# 3) prompts in a git repository (fish_git_prompt runs a lot of fish code)
cd $src
$fish -c '
    set -g __fish_git_prompt_showdirtystate 1
    set -g __fish_git_prompt_showuntrackedfiles 1
    set -g __fish_git_prompt_showupstream auto
    set -g __fish_git_prompt_showstashstate 1
    for i in (seq 20)
        fish_git_prompt >/dev/null; fish_prompt >/dev/null; fish_vcs_prompt >/dev/null
    end
    for p in (fish_config prompt list 2>/dev/null)[1..8]
        fish_config prompt choose $p 2>/dev/null; and fish_prompt >/dev/null
    end
' >/dev/null 2>&1
cd $T

# 4) parsing and indenting fish's own function library
for f in $src/share/functions/*.fish
    $fish -n $f 2>/dev/null
end
$fish -c 'for f in '$src'/share/functions/*.fish; fish_indent <$f >/dev/null; end' 2>/dev/null

# 5) everyday scripting with builtins
$fish -c '
    set -l words
    for line in (string split \n -- (cat '$src'/README.rst '$src'/CHANGELOG.rst))
        for w in (string split " " -- $line)
            set -l w (string lower -- (string trim -c ".,:;()`*" -- $w))
            test -n "$w"; and set -a words $w
        end
    end
    set -l uniq (printf "%s\n" $words | sort -u)
    for w in $uniq[1..2000]
        string match -q -r "^[a-z]+\$" -- $w; and string length -- $w >/dev/null
        string replace -a e E -- $w >/dev/null; string sub -s 2 -l 3 -- $w >/dev/null
        string pad -w 20 -- $w >/dev/null; string escape -- "$w ! \$" >/dev/null
        contains -- $w $uniq[1..50]; and set -l found 1
    end
    string join , -- $uniq[1..500] | string split , | count >/dev/null
    for p in (path filter -f '$src'/src/*.rs)
        path basename -- $p >/dev/null; path change-extension txt -- $p >/dev/null
    end
    function fib; if test $argv[1] -lt 2; echo $argv[1]; return; end
        math (fib (math $argv[1] - 1)) + (fib (math $argv[1] - 2)); end
    fib 15 >/dev/null
    function opts; argparse h/help "n/name=" "c/count=!_validate_int" -- $argv; or return; echo $_flag_name; end
    for i in (seq 500); opts -n x -c $i a b >/dev/null; end
    set -l t (mktemp); printf "%s=%s\n" (seq 2000) (seq 2000) >$t
    while read -l -d = k v; set -a keys $k; end <$t; rm $t
    for i in (seq 300); test $i -gt 100 -a $i -lt 200; and set -l x (math "$i * 2 / 3"); end
    for i in (seq 200); echo $i | read -l x; end
    for i in (seq 100); set -l s (printf "%05d:%s" $i (string upper abc)); end
    switch (uname); case Linux; set -l os linux; case "*"; set -l os other; end
    begin; set -l IFS :; echo $PATH | read -la parts; end
    history append "git status" "make -j8" "cd /tmp" 2>/dev/null
' >/dev/null 2>&1

rm -rf $T
exit 0
