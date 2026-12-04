#!/usr/bin/env bash
# Builds ~/Applications/Ittai Dashboard.app (a normal Mac app: Dock icon, window, badge). Needs the Xcode command line tools.
# The repo it serves is remembered in ~/.ittai-dashboard-root; re-run this script from another checkout to change it.
set -eu
HERE="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$HERE/../../.." && pwd)"
APP="$HOME/Applications/Ittai Dashboard.app"
TMP="$(mktemp -d)"
mkdir -p "$APP/Contents/MacOS" "$APP/Contents/Resources"
swiftc -O -o "$APP/Contents/MacOS/IttaiDashboard" "$HERE/main.swift"
swiftc -O -o "$TMP/icon" "$HERE/icon.swift"
"$TMP/icon" "$TMP/AppIcon.iconset"
iconutil -c icns "$TMP/AppIcon.iconset" -o "$APP/Contents/Resources/AppIcon.icns"
cat > "$APP/Contents/Info.plist" <<PL
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict>
<key>CFBundleName</key><string>Ittai Dashboard</string>
<key>CFBundleIdentifier</key><string>ca.mowology.ittai-dashboard</string>
<key>CFBundleExecutable</key><string>IttaiDashboard</string>
<key>CFBundleIconFile</key><string>AppIcon</string>
<key>CFBundlePackageType</key><string>APPL</string>
<key>CFBundleVersion</key><string>2</string>
<key>IttaiRoot</key><string>$ROOT</string>
<key>NSAppTransportSecurity</key><dict><key>NSAllowsLocalNetworking</key><true/></dict>
</dict></plist>
PL
printf '%s\n' "$ROOT" > "$HOME/.ittai-dashboard-root"
codesign --force --sign - "$APP" >/dev/null 2>&1 || true
rm -rf "$TMP"
echo "built: $APP  (serving $ROOT)"
