#!/usr/bin/env bash
set -Eeuo pipefail

fail() { printf '[Arasya Staff] RELEASE INVALID: %s\n' "$1" >&2; exit 1; }
root="${1:-}"; [[ -n "$root" && -d "$root" ]] || fail "Release directory is missing."
for command in find sha256sum php grep sort; do command -v "$command" >/dev/null 2>&1 || fail "$command is required."; done
root="$(cd -- "$root" && pwd -P)"
[[ -z "$(find "$root" -type l -print -quit)" ]] || fail "Symlinks are forbidden in Staff releases."
for file in index.html .htaccess manifest.webmanifest sw.js release.json SHA256SUMS; do [[ -f "$root/$file" ]] || fail "Required file is missing: $file"; done
[[ -d "$root/assets" ]] || fail "assets directory is missing."
(cd -- "$root" && sha256sum -c SHA256SUMS >/dev/null) || fail "SHA256SUMS verification failed."
commit="$(php -r '$r=json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR); $s=$r["commit"] ?? ""; if (!is_string($s) || preg_match("/^[0-9a-f]{40}$/", $s) !== 1 || !in_array($r["version"] ?? null, ["2.3.0", "2.3.1", "2.3.2", "2.3.3", "2.4.0", "2.5.0", "2.6.0", "2.7.0", "2.8.0", "2.9.0", "2.10.0", "2.11.0", "2.11.1", "2.11.2", "2.11.3", "2.12.0", "2.13.0", "2.14.0", "2.15.0", "2.16.0", "2.17.0", "2.18.0", "2.19.0", "2.20.0", "2.20.1", "2.21.0", "2.21.1", "2.22.0", "2.23.0", "2.24.0", "2.24.1", "2.25.0", "2.25.1", "2.25.2", "2.26.0", "2.26.1", "2.26.2", "2.27.0", "2.28.0", "2.29.0", "2.30.0", "2.31.0", "2.32.0", "2.33.0", "2.34.0", "2.35.0", "2.36.0", "2.36.1", "2.37.0", "2.38.0", "2.39.0", "2.40.0", "2.40.1", "2.41.0", "2.41.1", "2.42.0", "2.42.1", "2.43.0", "2.44.0", "2.44.1", "2.45.0", "2.47.0", "2.48.0", "2.49.0", "2.49.1", "2.51.0", "2.52.0", "2.52.1", "2.52.2", "2.52.3", "2.52.4", "2.52.5", "2.53.0", "2.53.1", "2.55.0", "2.55.1", "2.56.0", "2.57.0", "2.58.0", "2.59.0", "2.60.0", "2.61.0", "2.61.1", "2.62.0", "2.62.1"], true) || !is_bool($r["preview"] ?? null)) exit(2); echo $s;' "$root/release.json")" \
  || fail "release.json commit is invalid."
[[ "$commit" =~ ^[0-9a-f]{40}$ ]] || fail "release.json commit is invalid."
grep -q '/assets/' "$root/index.html" || fail "index.html does not reference Vite assets."
# Here-strings instead of process substitution: cPanel deploy shells have no /dev/fd.
referenced_assets="$(grep -oE '/assets/[A-Za-z0-9._-]+' "$root/index.html" | LC_ALL=C sort -u)"
[[ -n "$referenced_assets" ]] || fail "index.html does not reference Vite assets."
while IFS= read -r asset; do [[ -f "$root/${asset#/}" ]] || fail "Referenced asset is missing: $asset"; done <<< "$referenced_assets"
grep -Fq 'Content-Security-Policy' "$root/.htaccess" || fail "Staff CSP is missing."
grep -Fq "frame-ancestors 'none'" "$root/.htaccess" || fail "Staff frame protection is missing."
! grep -Fq '__ARASYA_CONNECT_SRC__' "$root/.htaccess" || fail "Staff CSP placeholder remains unresolved."
printf '[Arasya Staff] Release validation passed: %s\n' "$commit"
