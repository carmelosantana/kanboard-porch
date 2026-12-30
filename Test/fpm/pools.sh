# Inside the container: adds the locked pools, starts PHP-FPM and nginx.
cp /plug/Porch/Test/fpm/fpm.conf /tmp/fpm.conf; cp /plug/Porch/Test/fpm/nginx.conf /tmp/nginx.conf; cp /plug/Porch/Test/fpm/front.php /var/www/app/front.php
n=0; servers=''
for lock in 'display_errors=off' 'display_errors=stderr' 'html_errors=on' 'ignore_repeated_errors=on' 'error_reporting=0' 'error_prepend_string=x' 'error_append_string=x'; do
    n=$((n + 1))
    printf '[locked%s]\nlisten=127.0.0.1:910%s\nuser=nginx\ngroup=nginx\npm=static\npm.max_children=1\nphp_admin_value[%s] = %s\n' $n $n "${lock%=*}" "${lock#*=}" >> /tmp/fpm.conf
done
mkdir -p /tmp/w; chmod 777 /tmp/w
fpm=$(ls /usr/sbin/php-fpm* | head -1); $fpm -v | head -1 | cut -c1-20
$fpm -y /tmp/fpm.conf -D; nginx -c /tmp/nginx.conf
