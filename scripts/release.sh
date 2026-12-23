#!/usr/bin/env bash
# Build a tracked, committed runtime archive. Never copy a developer's .env or database.
set -euo pipefail
cd "$(dirname "$0")/.."
output=${1:-amir-system-production.zip}
[[ "$output" == *.zip && ! -e "$output" ]] || { echo "Choose a new .zip filename" >&2; exit 1; }
git diff --quiet && git diff --cached --quiet || { echo "Commit changes before packaging" >&2; exit 1; }
npm run check:assets
git archive --format=zip --prefix=amir-system/ --output="$output" HEAD -- \
  .env.example .htaccess .user.ini api.php VERSION.txt public php \
  database/health-checks.json database/01_schema.sql database/02_empty_store.sql database/09_sms.sql database/10_shipping.sql \
  scripts/backup.sh docs/OPERATIONS.fa.md docs/LIMOO.fa.md docs/LAUNCH.fa.md docs/STORE-FEATURES.fa.md docs/SMS.fa.md \
  docs/Vazirmatn-OFL.txt docs/fflate-LICENSE.txt INSTALL-CPANEL.fa.md
echo "Release built from $(git rev-parse --short HEAD)"
