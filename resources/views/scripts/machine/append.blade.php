mkdir -p "$(dirname "$1")" || exit 1
head -c "$2" | base64 -d >> "$1"
