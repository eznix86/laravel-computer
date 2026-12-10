cd {!! $directory !!} 2> {!! $control !!}/err || {
    echo 1 > {!! $control !!}/code
    echo . > {!! $control !!}/cwd
    exit 0
}
@if ($exports !== '')
{!! $exports !!}
@endif
__computer_exit() {
    __c=$?
    echo "$__c" > {!! $control !!}/code
    __p=$(pwd)
    case "$__p" in
        {!! $guest !!}) echo . ;;
        {!! $guest !!}/*) echo "${__p#{!! $guest !!}/}" ;;
        *) echo . ;;
    esac > {!! $control !!}/cwd
}
trap __computer_exit EXIT
exec > {!! $control !!}/out 2> {!! $control !!}/err < /dev/null
{!! $command !!}
