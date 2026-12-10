command -v curl > /dev/null 2>&1 || {
    echo "curl is needed in the computer to upload through a URL." >&2
    exit 127
}

wc -c < "$COMPUTER_TRANSFER_PATH" | tr -d " " || exit 1

set --
i=0
while [ "$i" -lt "${COMPUTER_TRANSFER_HEADER_COUNT:-0}" ]; do
    eval "header=\$COMPUTER_TRANSFER_HEADER_$i"
    set -- "$@" -H "$header"
    i=$((i + 1))
done

curl -fsS --retry 2 -o /dev/null -X PUT -T "$COMPUTER_TRANSFER_PATH" "$@" "$COMPUTER_TRANSFER_URL"
