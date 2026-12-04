#!/bin/bash
set -e

# Check if APP_KEY needs to be generated
if [ -z "$(grep '^APP_KEY=..*$' .env)" ]; then
    echo "Generating new APP_KEY..."
    php artisan key:generate
fi

# Cache configuration
php artisan config:cache

# Apply pending migrations, so an upgraded image works with the existing database
php artisan migrate --force

# Ensure permissions are set correctly (after migrate, which may create the database file)
chown -R www-data:www-data storage bootstrap/cache database

# The data folder is the user's mount. Some shares (NFS, CIFS, read-only) refuse chown; that must not stop the start.
DATA_FOLDER=/var/www/html/personal-drive-storage-folder
if ! chown_errors=$(chown -R www-data:www-data "$DATA_FOLDER" 2>&1); then
    echo "Warning: could not change the owner of $DATA_FOLDER to www-data. Make sure it is writable for www-data." >&2
    echo "$chown_errors" | head -n 5 >&2
fi

# Run the main command
exec "$@"