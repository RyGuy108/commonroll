#!/usr/bin/env sh
set -eu

seed_access_file() {
    target=$1
    source_file=$2
    if [ ! -f "$target/.htaccess" ]; then
        cp "$source_file" "$target/.htaccess"
    fi
    chmod 0444 "$target/.htaccess"
}

for directory in \
    /var/www/html/Images/Person \
    /var/www/html/Images/Family \
    /var/www/html/logs \
    /var/www/html/tmp_attach \
    /var/www/html/plugins/community
do
    mkdir -p "$directory"
    chown www-data:www-data "$directory"
    chmod 0750 "$directory"
done

seed_access_file /var/www/html/Images/Person /usr/local/share/iskcon/person-images.htaccess
seed_access_file /var/www/html/Images/Family /usr/local/share/iskcon/family-images.htaccess
seed_access_file /var/www/html/logs /usr/local/share/iskcon/logs.htaccess
seed_access_file /var/www/html/tmp_attach /usr/local/share/iskcon/attachments.htaccess
seed_access_file /var/www/html/plugins/community /usr/local/share/iskcon/community-plugins.htaccess

exec docker-php-entrypoint "$@"
