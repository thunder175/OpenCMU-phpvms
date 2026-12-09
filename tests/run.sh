#!/usr/bin/env bash
set -euo pipefail

repo_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
baseline="$(mktemp -d)"
trap 'rm -rf -- "$baseline"' EXIT

git clone --quiet --depth 1 --branch 7.0.13 https://github.com/phpvms/phpvms.git "$baseline"
cd "$baseline"
test "$(git rev-parse HEAD)" = 057a06b97e781460c5418a40dd6f8bc02f609b5d

# Only this temporary checkout and database are used by the suite.
export APP_ENV=testing APP_DEBUG=false APP_URL=https://localhost
export APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')"
export DB_CONNECTION=sqlite DB_DATABASE="$baseline/storage/opencmu-testing.sqlite"
export BCRYPT_ROUNDS=4 CACHE_DRIVER=array SESSION_DRIVER=array QUEUE_CONNECTION=sync MAIL_MAILER=array
export OPENCMU_HOPPIE_STATION=DEMO-GND OPENCMU_AIRLINE_ICAO=CPX
touch "$DB_DATABASE"

composer install --no-interaction --prefer-dist --no-progress
cp -R "$repo_dir/OpenCMU" modules/
php artisan migrate --seed --force
php artisan module:enable OpenCMU
php artisan module:migrate OpenCMU --force
php vendor/bin/phpunit --no-configuration --bootstrap bootstrap/autoload.php \
    "$repo_dir/tests/MilestoneTest.php" --testdox
