[ -f "$1" ] || exit 1
wc -c < "$1" | tr -d " "
