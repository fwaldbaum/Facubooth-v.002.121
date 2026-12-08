#!/usr/bin/env bash
# Builds one unsigned .ipa that wraps a Facubooth web app in a Capacitor shell.
# usage: ios/build-ipa.sh <slug> <bundle-id> <display-name> <start-path> <kiosk yes|no>
# Needs macOS with Xcode and Node 20+. Output: ios/build/out/Facubooth-<slug>.ipa
set -euo pipefail

SLUG=$1 BUNDLE_ID=$2 NAME=$3 START_PATH=$4 KIOSK=$5
HOST=${FACUBOOTH_HOST:-facubooth.zerosolutions.cl}
VERSION=${APP_VERSION:-1.0.0}
BUILD_NUMBER=${BUILD_NUMBER:-1}
START_URL="https://${HOST}${START_PATH}"

ROOT=$(cd "$(dirname "$0")" && pwd)
WORK="$ROOT/build/$SLUG"
OUT="$ROOT/build/out"
rm -rf "$WORK"; mkdir -p "$WORK/www" "$OUT"
cd "$WORK"

cat > package.json <<JSON
{ "name": "facubooth-$SLUG", "private": true, "version": "$VERSION" }
JSON
npm install --no-audit --no-fund @capacitor/core@7 @capacitor/cli@7 @capacitor/ios@7

sed "s#__START_URL__#${START_URL}#" "$ROOT/error.html" > www/error.html
cp www/error.html www/index.html

cat > capacitor.config.json <<JSON
{
  "appId": "$BUNDLE_ID",
  "appName": "$NAME",
  "webDir": "www",
  "server": { "url": "$START_URL", "allowNavigation": ["$HOST"], "errorPath": "error.html" },
  "ios": { "contentInset": "never", "backgroundColor": "#05040A", "scrollEnabled": $([ "$KIOSK" = yes ] && echo false || echo true) }
}
JSON

npx cap add ios

APP="$WORK/ios/App/App"
PLIST="$APP/Info.plist"
pb() { /usr/libexec/PlistBuddy -c "$1" "$PLIST" 2>/dev/null || true; }
pb "Add :NSCameraUsageDescription string La cabina usa la cámara para tomar las fotos del evento."
pb "Add :NSMicrophoneUsageDescription string Facubooth puede usar el micrófono para grabar videos en la cabina."
pb "Add :NSPhotoLibraryAddUsageDescription string Para guardar las fotos del evento en tu galería."
pb "Set :CFBundleDisplayName $NAME"
if [ "$KIOSK" = yes ]; then
  pb "Add :UIStatusBarHidden bool true"
  pb "Set :UIViewControllerBasedStatusBarAppearance false"
  pb "Add :UIViewControllerBasedStatusBarAppearance bool false"
  pb "Add :UIRequiresFullScreen bool true"
fi

cp "$ROOT/assets/icon.png" "$APP/Assets.xcassets/AppIcon.appiconset/AppIcon-512@2x.png"
for f in "$APP"/Assets.xcassets/Splash.imageset/*.png; do cp "$ROOT/assets/splash.png" "$f"; done

xcodebuild \
  -workspace "$WORK/ios/App/App.xcworkspace" -scheme App -configuration Release \
  -sdk iphoneos -destination 'generic/platform=iOS' -derivedDataPath "$WORK/dd" \
  MARKETING_VERSION="$VERSION" CURRENT_PROJECT_VERSION="$BUILD_NUMBER" IPHONEOS_DEPLOYMENT_TARGET=15.0 \
  CODE_SIGNING_ALLOWED=NO CODE_SIGNING_REQUIRED=NO CODE_SIGN_IDENTITY="" \
  build | tail -n 25

rm -rf Payload; mkdir Payload
cp -R "$WORK/dd/Build/Products/Release-iphoneos/App.app" Payload/
IPA="$OUT/Facubooth-$SLUG.ipa"
rm -f "$IPA"; zip -qry "$IPA" Payload
echo "Built $IPA ($(du -h "$IPA" | cut -f1))"
