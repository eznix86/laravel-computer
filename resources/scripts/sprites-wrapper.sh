base=$1
timeout=$2
shift 2

input=/dev/null
if [ -f "$base.in" ]; then
    input="$base.in"
fi

timeout -s KILL "$timeout" "$@" < "$input" > "$base.out" 2> "$base.err"
echo $? > "$base.code"
