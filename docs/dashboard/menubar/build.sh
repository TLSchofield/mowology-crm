#!/usr/bin/env bash
# Builds ~/Applications/Ittai Dashboard.app (menu bar, no Dock icon). Needs the Xcode command line tools.
# The repo it serves is remembered in ~/.ittai-dashboard-root; re-run this script from another checkout to change it.
set -eu
HERE="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$HERE/../../.." && pwd)"
APP="$HOME/Applications/Ittai Dashboard.app"
mkdir -p "$APP/Contents/MacOS"
swiftc -O -o "$APP/Contents/MacOS/IttaiDashboard" "$HERE/main.swift"
cat > "$APP/Contents/Info.plist" <<PL
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict>
<key>CFBundleName</key><string>Ittai Dashboard</string>
<key>CFBundleIdentifier</key><string>ca.mowology.ittai-dashboard</string>
<key>CFBundleExecutable</key><string>IttaiDashboard</string>
<key>CFBundlePackageType</key><string>APPL</string>
<key>CFBundleVersion</key><string>1</string>
<key>LSUIElement</key><true/>
<key>IttaiRoot</key><string>$ROOT</string>
<key>NSAppTransportSecurity</key><dict><key>NSAllowsLocalNetworking</key><true/></dict>
</dict></plist>
PL
printf '%s\n' "$ROOT" > "$HOME/.ittai-dashboard-root"
codesign --force --sign - "$APP" >/dev/null 2>&1 || true
echo "built: $APP  (serving $ROOT)"
echo "open it:  open \"$APP\""
