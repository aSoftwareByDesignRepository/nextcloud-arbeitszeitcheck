#!/usr/bin/env bash
# Mutation gauntlet: structured JSON business messages must keep their
# user-facing trust boundary while raw transport bodies stay capped/rejected.
set -euo pipefail

APP_ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
TARGET="$APP_ROOT/js/common/api.js"
BACKUP="$TARGET.mutation-bak"
TEST_CMD=(npx vitest run js/common/api.error-hygiene.test.js js/arbeitszeitcheck-main.test.js --reporter=dot)

restore() {
	if [[ -f "$BACKUP" ]]; then
		mv -f "$BACKUP" "$TARGET"
	fi
}
trap restore EXIT

run_tests() {
	(cd "$APP_ROOT" && "${TEST_CMD[@]}")
}

kill_or_die() {
	local name="$1"
	local mode="$2"
	local from="$3"
	local to="$4"
	cp "$TARGET" "$BACKUP"
	if ! grep -Fq "$from" "$TARGET"; then
		echo "Mutation anchor not found for $name" >&2
		exit 1
	fi
	MUTATION_MODE="$mode" MUTATION_FROM="$from" MUTATION_TO="$to" python3 - "$TARGET" <<'PY'
import os
import pathlib
import sys

path = pathlib.Path(sys.argv[1])
text = path.read_text()
fr = os.environ['MUTATION_FROM']
to = os.environ['MUTATION_TO']
if os.environ['MUTATION_MODE'] == 'all':
    if fr not in text:
        raise SystemExit('anchor missing at apply time')
    text = text.replace(fr, to)
else:
    if fr not in text:
        raise SystemExit('anchor missing at apply time')
    text = text.replace(fr, to, 1)
path.write_text(text)
PY
	echo "== mutation: $name =="
	set +e
	run_tests
	code=$?
	set -e
	restore
	if [[ $code -eq 0 ]]; then
		echo "MUTATION SURVIVED: $name" >&2
		exit 1
	fi
	echo "killed $name"
}

echo "== baseline =="
run_tests

kill_or_die transport_cap_reapplied_to_structured_messages all \
	'!this.isUnsafeUserFacingErrorText' \
	'!this.isUnsafeTransportErrorText'

kill_or_die raw_transport_length_cap_removed one \
	"return t === '' || hasApiErrorNoiseMarkers(t) || t.length > 500;" \
	"return t === '' || hasApiErrorNoiseMarkers(t);"

echo "All api-error-hygiene mutations killed."
