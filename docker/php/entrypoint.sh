#!/bin/sh
set -eu
# No migrations, secret generation, downloads or destructive startup operations.
# Cache contains secret-derived values and stays on container-local tmpfs only.
php artisan config:cache --quiet
exec "$@"
