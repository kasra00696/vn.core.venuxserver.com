#!/usr/bin/env bash
set -euo pipefail

destination=/home/venuxserver/public_html/core.venuxserver.com
cd -- "$(git rev-parse --show-toplevel)"
test -d "$destination"
test "$(realpath -- "$destination")" = "$destination"
php scripts/migrate.php deploy-sso "$destination/config/database_credentials.php"

manifest=$(mktemp)
trap 'rm -f -- "$manifest"' EXIT
php -r '
require "includes/schema_migrations.php";
foreach(coreSchemaFiles() as $path) $hashes[basename($path)] = coreSchemaChecksum(file_get_contents($path));
echo "<?php return ",var_export(["commit"=>$argv[1],"checksums"=>$hashes],true),";\n";
' "$(git rev-parse HEAD)" > "$manifest"

git ls-files -z -- \
    .well-known/openid-configuration api/ assets/ control/ core/ includes/ modules/ \
    config/.htaccess config/database.php \
    docs/SSO_API_FA.md docs/SSO_SITE_SETUP_FA.md docs/VenuxIdentity.php docs/VENUX_CORE_API_SPECIFICATION.md docs/VENUX_CORE_CODE_ARCHITECTURE.md docs/core-v1.openapi.yaml \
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

# The file-list sync does not remove retired handlers.
rm -f -- "$destination/includes/wallet_orders.php" "$destination/includes/wallet_renewals.php" "$destination/includes/invoice_refund.php"

rsync --chmod=F644 "$manifest" "$destination/config/release.php"
