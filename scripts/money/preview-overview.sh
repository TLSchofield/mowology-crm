#!/usr/bin/env bash
# Preview the phone Money overview (MoneyOverviewService) against production data, READ-ONLY, before the service is deployed.
# Inlines the service source into a prod-run.sh snippet (rolled back; SELECTs only) and runs it for Mowology and samtest.
#   scripts/money/preview-overview.sh [mode]      mode = all (default) | sales | owed | invoices | expenses | gst | export
set -euo pipefail
cd "$(git rev-parse --show-toplevel)"
MODE="${1:-all}"
SNIP="${TMPDIR:-/tmp}/money-preview-$$.php"; trap 'rm -f "$SNIP"' EXIT
{
  python3 - <<'PY'
import re
s = open('app/Modules/Money/Services/MoneyOverviewService.php').read()
s = s.replace('<?php', '', 1).replace('declare(strict_types=1);', '', 1)
s = re.sub(r"require_once __DIR__ \. '/\.\./\.\./", "require_once APP_ROOT . '/Modules/", s)
print(s)
PY
  cat <<PHP
\$perms = ['*'];
foreach (['mowology' => \$db, 'samtest' => Database::forBusiness('samtest')] as \$k => \$conn) {
    \$out[\$k] = (new MoneyOverviewService(\$conn))->overview(\$perms, '$MODE');
}
PHP
} > "$SNIP"
scripts/prod-run.sh "$SNIP"
