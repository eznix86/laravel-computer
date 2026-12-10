mkdir -p "$(dirname "$COMPUTER_TRANSFER_FILE")" || exit 1

if command -v curl > /dev/null 2>&1; then
    curl -fsSL --retry 2 -o "$COMPUTER_TRANSFER_PART" "$COMPUTER_TRANSFER_URL"
elif command -v wget > /dev/null 2>&1; then
    wget -q -O "$COMPUTER_TRANSFER_PART" "$COMPUTER_TRANSFER_URL"
else
    echo "curl or wget is needed in the computer to download through a URL." >&2
    false
fi

status=$?

if [ "$status" -eq 0 ]; then
    received=$(wc -c < "$COMPUTER_TRANSFER_PART" | tr -d " ")
    if [ "$received" != "$COMPUTER_TRANSFER_SIZE" ]; then
        echo "Received $received bytes, but the disk has $COMPUTER_TRANSFER_SIZE." >&2
        status=1
    fi
fi

if [ "$status" -eq 0 ]; then
    mv -f "$COMPUTER_TRANSFER_PART" "$COMPUTER_TRANSFER_FILE"
else
    rm -f "$COMPUTER_TRANSFER_PART"
    exit "$status"
fi
