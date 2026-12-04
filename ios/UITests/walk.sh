#!/bin/bash
# Run a walk on the connected iPhone against the installed Ittai app.
# Usage: ios/UITests/walk.sh '<json steps>'    e.g. '[{"launch":true},{"dump":true},{"tap":"Receipts"},{"shot":"r"}]'
# Prints the WALK| lines; screenshots are exported to /tmp/iphone-walk/<run>/.
set -u
DIR="$(cd "$(dirname "$0")" && pwd)"
DEVICE="${IPHONE_UDID:-00008110-001E5D3A3A89401E}"
DEFAULT='[{"launch":true},{"dump":true}]'
STEPS="${1:-$DEFAULT}"
RUN="/tmp/iphone-walk/$(date +%H%M%S)"; mkdir -p "$RUN"
export TEST_RUNNER_WALK_STEPS="$STEPS"
xcodebuild test -project "$DIR/IttaiWalk.xcodeproj" -scheme IttaiWalk \
  -destination "id=$DEVICE" -derivedDataPath /tmp/dd-ittaiwalk -allowProvisioningUpdates \
  -resultBundlePath "$RUN/result.xcresult" > "$RUN/log.txt" 2>&1
grep -E "WALK\||error:|TEST (SUCCEEDED|FAILED)|\*\* TEST" "$RUN/log.txt" | sed 's/^.*WALK|/WALK|/' | cut -c1-300
echo "log: $RUN/log.txt"
# Export screenshots: result bundle items are zstd-compressed; keep the ones that are images
python3 - "$RUN" <<'PY'
import sys,os,subprocess
run=sys.argv[1]; d=run+'/result.xcresult/Data'; n=0
for f in sorted(os.listdir(d), key=lambda x: os.path.getmtime(os.path.join(d,x))):
    if not f.startswith('data.'): continue
    raw=open(os.path.join(d,f),'rb').read()
    if raw[:4]==b'(\xb5/\xfd':
        raw=subprocess.run(['zstd','-dc'],input=raw,capture_output=True).stdout
    ext='png' if raw[:4]==b'\x89PNG' else 'jpg' if raw[:2]==b'\xff\xd8' else None
    if ext:
        n+=1; dest=f"{run}/shot-{n}.{ext}"; open(dest,'wb').write(raw); print('SHOT|',dest)
PY
