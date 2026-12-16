#!/usr/bin/env bash
# Build a WordPress.org-style plugin zip. Dev and test files stay out.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
stage="$(mktemp -d)"
dest="${stage}/hardal-analytics"

cleanup() {
	rm -rf "${stage}"
}
trap cleanup EXIT

mkdir -p "${dest}"

copy_file() {
	local rel="$1"
	mkdir -p "${dest}/$(dirname "${rel}")"
	cp "${root}/${rel}" "${dest}/${rel}"
}

copy_file "hardal-analytics.php"
copy_file "uninstall.php"
copy_file "readme.txt"
copy_file "LICENSE"

while IFS= read -r -d '' file; do
	rel="${file#"${root}/"}"
	copy_file "${rel}"
done < <(find "${root}/includes" "${root}/assets" -type f \( -name '*.php' -o -name '*.js' -o -name '*.css' \) -print0)

mkdir -p "${root}/dist"
rm -f "${root}/dist/hardal-analytics.zip"

(
	cd "${stage}"
	zip -r -X -9 "${root}/dist/hardal-analytics.zip" "hardal-analytics"
)

if unzip -Z1 "${root}/dist/hardal-analytics.zip" | grep -E 'tests/|composer|phpcs|README\.md|node_modules|/scripts/|\.git/'; then
	echo "dist/hardal-analytics.zip contains development files" >&2
	exit 1
fi

echo "Wrote ${root}/dist/hardal-analytics.zip"
