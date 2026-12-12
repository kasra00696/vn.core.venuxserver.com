#!/usr/bin/env bash
set -euo pipefail

destination=/home/venuxserver/public_html/core.venuxserver.com
cd -- "$(git rev-parse --show-toplevel)"
test -d "$destination"
test "$(realpath -- "$destination")" = "$destination"
php scripts/migrate.php check "$destination/config/database_credentials.php"

git ls-files -z -- \
    api/ assets/ control/ core/ includes/ modules/ \
    config/.htaccess config/database.php \
    docs/VENUX_CORE_API_SPECIFICATION.md docs/VENUX_CORE_CODE_ARCHITECTURE.md \
    index.php login.php logout.php register.php user_login.php user_wallet.php account.php \
    forgot_password.php pay.php callback_zarinpal.php sso_session.php |
    rsync -t --delay-updates --from0 --files-from=- \
        --exclude='tailwind.input.css' --exclude='uploads/' --exclude='storage/' --exclude='cache/' \
        --exclude='tmp/' --exclude='logs/' --exclude='.env*' \
        --exclude='*.local.php' --exclude='*.example.php' \
        --exclude='*credentials*' --exclude='*.lock' --exclude='*.log' \
        --exclude='*.sql' --exclude='*.zip' --exclude='*.key' --exclude='*.pem' \
        --exclude='modules_status.json' --exclude='error_log' \
        ./ "$destination/"
