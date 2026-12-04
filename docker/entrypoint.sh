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
chown -R www-data:www-data storage bootstrap/cache database /var/www/html/personal-drive-storage-folder

# Run the main command
exec "$@"