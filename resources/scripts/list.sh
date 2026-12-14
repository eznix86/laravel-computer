[ -d "$1" ] || exit 2

for f in "$1"/* "$1"/.[!.]* "$1"/..?*; do
    [ -e "$f" ] || [ -L "$f" ] || continue
    n=${f##*/}
    if [ -d "$f" ]; then
        printf "d\t0\t%s\0" "$n"
    elif [ -f "$f" ]; then
        printf "f\t%s\t%s\0" "$(wc -c < "$f" 2>/dev/null | tr -d " ")" "$n"
    else
        printf "f\t0\t%s\0" "$n"
    fi
done
