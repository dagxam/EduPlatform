#!/usr/bin/env bash
set -euo pipefail

echo "Checking production API and public pages..."

HEALTH_FILE="$(mktemp)"
trap 'rm -f "$HEALTH_FILE"' EXIT

curl --fail --location --silent --show-error   --retry 5 --retry-delay 4 --retry-all-errors   --connect-timeout 10 --max-time 30   "https://urovia.ru/api/health.php" > "$HEALTH_FILE"

php -r '
  $data = json_decode(file_get_contents($argv[1]), true);
  if (!is_array($data) || empty($data["ok"]) || ($data["service"] ?? "") !== "UROVIA API") {
      fwrite(STDERR, "Production health check failed.\n");
      exit(1);
  }
  echo "Production API + database OK\n";
' "$HEALTH_FILE"

VERSION_FILE="$(mktemp)"
trap 'rm -f "$HEALTH_FILE" "$VERSION_FILE"' EXIT

curl --fail --location --silent --show-error \
  --retry 5 --retry-delay 4 --retry-all-errors \
  --connect-timeout 10 --max-time 30 \
  "https://urovia.ru/version.json?check=$(date +%s)" > "$VERSION_FILE"

php -r '
  $data = json_decode(file_get_contents($argv[1]), true);
  if (!is_array($data) || empty($data["version"]) || strlen((string)$data["version"]) < 12) {
      fwrite(STDERR, "Production release marker check failed.\n");
      exit(1);
  }
  if (getenv("GITHUB_SHA") && $data["version"] !== getenv("GITHUB_SHA")) { fwrite(STDERR, "Production still serves an older release.\n"); exit(1); }
  echo "Production release marker OK\n";
' "$VERSION_FILE"

for url in   "https://urovia.ru/login.html"   "https://urovia.ru/pricing.php"   "https://urovia.ru/payment-info.php"   "https://urovia.ru/offer.php"
do
  echo "Checking $url"
  curl --fail --location --silent --show-error     --retry 5 --retry-delay 4 --retry-all-errors     --connect-timeout 10 --max-time 30     "$url" -o /dev/null
done

if [[ -n "${GITHUB_SHA:-}" ]]; then
  for page in index.html login.html paper.html paper-workspace.html; do
    curl --fail --silent --show-error --retry 5 --connect-timeout 10 --max-time 30 "https://urovia.ru/$page?release=$GITHUB_SHA" | grep -F "name=\"urovia-release\" content=\"$GITHUB_SHA\"" >/dev/null
  done
fi

# Independently verify the public Apple fallback (not HTML/404/auth/old branding).
/usr/bin/env python3 - <<'APPLE_PY'
from urllib.request import urlopen
from pathlib import Path
from hashlib import sha256
base='https://urovia.ru'
with urlopen(base+'/apple-touch-icon.png', timeout=20) as res:
    assert res.status==200 and res.geturl()==base+'/apple-touch-icon.png'
    assert res.headers.get_content_type()=='image/png'
    assert sha256(res.read()).digest()==sha256(Path('icons/icon-180.png').read_bytes()).digest()
print('Live Apple touch icon: official bytes, correct MIME, no redirect')
APPLE_PY

echo "Live UROVIA deployment verified."
