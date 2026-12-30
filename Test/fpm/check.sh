# Every way a request can end, behind nginx and PHP-FPM, which PHP's own web server in FrontTest can't show.
# Test/fpm/check.sh [tag of the image kanboard/kanboard]
here=$(cd "$(dirname "$0")/../.." && pwd); name=porch-fpm-$$
docker run -d --rm --name $name --entrypoint sleep -v "$here":/plug/Porch:ro kanboard/kanboard:${1:-latest} 600 >/dev/null || exit 1
trap 'docker rm -f $name >/dev/null' EXIT
docker exec $name sh /plug/Porch/Test/fpm/pools.sh && timeout 240 python3 "$here/Test/fpm/run.py" $name
