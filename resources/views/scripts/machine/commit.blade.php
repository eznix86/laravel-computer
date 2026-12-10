if [ "$(wc -c < "$1" | tr -d " ")" = "$2" ]; then
    mv -f "$1" "$3"
else
    rm -f "$1"
    exit 1
fi
