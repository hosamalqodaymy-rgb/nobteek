#!/usr/bin/env bash
set -euo pipefail
project_root="$(cd "$(dirname "$0")/.." && pwd)"
sdk_root="${ANDROID_HOME:-${ANDROID_SDK_ROOT:-}}"
test -n "$sdk_root"
variant="${NOBTEEK_APK_VARIANT:-p06}"
sdk_platform=35
build_tools_version=35.0.0
case "$variant" in
  p06)
    manifest="$project_root/android-preview/AndroidManifest.xml"
    activity="$project_root/android-preview/src/com/nobteek/preview/MainActivity.java"
    name=Nobteek_P06_Interface_Test
    ;;
  dhamar|dhamar-connected|dhamar-rc|dhamar-release)
    manifest="$project_root/android-preview/dhamar/AndroidManifest.xml"
    activity="$project_root/android-preview/dhamar/MainActivity.java"
    name=Nobteek_Dhamar_Clinic_Batch2
    if [[ "$variant" == dhamar-connected ]]; then
      manifest="$project_root/android-preview/dhamar/AndroidManifest.connected.xml"
      name=Nobteek_Dhamar_Connected_QA
    elif [[ "$variant" == dhamar-rc ]]; then
      manifest="$project_root/android-preview/dhamar/AndroidManifest.candidate.xml"
      name=Nobteek_RC1
      sdk_platform=36
      build_tools_version=36.0.0
    elif [[ "$variant" == dhamar-release ]]; then
      manifest="$project_root/android-preview/dhamar/AndroidManifest.release.xml"
      name=Nobteek_Release
      sdk_platform=36
      build_tools_version=36.0.0
      test -x "${NOBTEEK_AAPT2_PROTO:?Set the path to the Google Maven AAPT2 binary.}"
      test -r "${NOBTEEK_BUNDLETOOL_JAR:?Set the path to the official bundletool JAR.}"
      if [[ -n "${NOBTEEK_RELEASE_KEYSTORE:-}${NOBTEEK_RELEASE_KEY_ALIAS:-}${NOBTEEK_RELEASE_STORE_PASSWORD:-}${NOBTEEK_RELEASE_KEY_PASSWORD:-}" ]]; then
        test -r "${NOBTEEK_RELEASE_KEYSTORE:?Set the release upload keystore path.}"
        test -n "${NOBTEEK_RELEASE_KEY_ALIAS:?Set the release upload key alias.}"
        test -n "${NOBTEEK_RELEASE_STORE_PASSWORD:?Set the release keystore password in the environment.}"
      fi
    fi
    ;;
  *) echo "Unknown Android build variant: $variant" >&2; exit 1 ;;
esac
build_tools="$sdk_root/build-tools/$build_tools_version"
android_jar="$sdk_root/platforms/android-$sdk_platform/android.jar"
test -f "$android_jar"
phone_build="$(mktemp -d "${RUNNER_TEMP:-/tmp}/nobteek-phone-$variant.XXXXXXXX")"
trap 'rm -rf "$phone_build"' EXIT
mkdir -p "$phone_build/res/drawable" "$phone_build/classes" "$phone_build/dex" "$phone_build/assets/web" "$project_root/dist-phone"
cp "$project_root/design/assets/icon-512.png" "$phone_build/res/drawable/icon.png"
java_sources=("$activity")
if [[ "$variant" == p06 ]]; then
    cp -R "$project_root/dist-phone/web/." "$phone_build/assets/web/"
else
    python3 - "$phone_build" "$variant" <<'PY'
from pathlib import Path
import json
import os
import re
import sys

origin = ""
entry_path = "/preview/dhamar/index.html"
if sys.argv[2] in ("dhamar-connected", "dhamar-rc", "dhamar-release"):
    release = sys.argv[2] == "dhamar-release"
    variable = "NOBTEEK_PRODUCTION_ORIGIN" if release else "NOBTEEK_TEST_ORIGIN"
    origin = os.environ.get(variable, "")
    label = r"[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?"
    if not re.fullmatch(rf"https://(?:{label}\.)+[a-z][a-z0-9-]{{1,62}}", origin):
        sys.exit(f"Set {variable} to the server's HTTPS origin without a path.")
    if release:
        if origin == "https://nobteek-closed-pilot-20261201.onrender.com":
            sys.exit("Use the production origin for this release build.")
        entry_path = "/clinics"

(Path(sys.argv[1]) / "DhamarBuild.java").write_text(
    "package com.nobteek.dhamarbatch2;\n"
    "final class DhamarBuild {\n"
    f"    static final String CONNECTED_ORIGIN = {json.dumps(origin)};\n"
    f"    static final String CONNECTED_ENTRY_PATH = {json.dumps(entry_path)};\n"
    "}\n",
    encoding="utf-8",
)
PY
    java_sources+=("$phone_build/DhamarBuild.java")
    if [[ "$variant" == dhamar ]]; then
        cp -R "$project_root/android-preview/dhamar/web/." "$phone_build/assets/web/"
        mkdir -p "$phone_build/assets/web/styles" "$phone_build/assets/web/fonts"
        cp "$project_root/design/assets/logo-ar.png" "$phone_build/assets/web/"
        cp "$project_root/design/styles/brand.generated.css" "$phone_build/assets/web/styles/"
        cp "$project_root/design/fonts/"*.woff "$project_root/design/fonts/OFL.txt" "$phone_build/assets/web/fonts/"
    fi
fi
resource_compiler="$build_tools/aapt2"
link_format=()
if [[ "$variant" == dhamar-release ]]; then
    resource_compiler="$NOBTEEK_AAPT2_PROTO"
    link_format=(--proto-format)
fi
"$resource_compiler" compile --dir "$phone_build/res" -o "$phone_build/resources.zip"
"$resource_compiler" link "${link_format[@]}" -o "$phone_build/unsigned.apk" --manifest "$manifest" -I "$android_jar" -A "$phone_build/assets" "$phone_build/resources.zip"
javac -encoding UTF-8 -source 8 -target 8 -Xlint:-options -classpath "$android_jar" -d "$phone_build/classes" "${java_sources[@]}"
jar cf "$phone_build/classes.jar" -C "$phone_build/classes" .
"$build_tools/d8" --lib "$android_jar" --min-api 26 --output "$phone_build/dex" "$phone_build/classes.jar"
if [[ "$variant" == dhamar-release ]]; then
    launch_activity="com.nobteek.dhamarbatch2.MainActivity"
else
    "$build_tools/aapt" dump badging "$phone_build/unsigned.apk" > "$phone_build/badging.txt"
    launch_activity="$(sed -n "s/^launchable-activity: name='\([^']*\)'.*/\1/p" "$phone_build/badging.txt")"
fi
launch_descriptor="L${launch_activity//.//};"
if [[ -z "$launch_activity" ]] || ! "$build_tools/dexdump" "$phone_build/dex/classes.dex" |
    awk -F "'" -v expected="$launch_descriptor" '/Class descriptor/ && $2 == expected { found = 1 } END { exit !found }'; then
    echo "Launcher activity $launch_activity was not compiled into classes.dex" >&2
    exit 1
fi
if [[ "$variant" == dhamar-release ]]; then
    python3 - "$phone_build" <<'PY'
from pathlib import Path
import sys
from zipfile import ZIP_DEFLATED, ZipFile

build = Path(sys.argv[1])
with ZipFile(build / 'unsigned.apk') as source, ZipFile(build / 'base.zip', 'w', ZIP_DEFLATED) as module:
    module.writestr('manifest/AndroidManifest.xml', source.read('AndroidManifest.xml'))
    for item in source.namelist():
        if item == 'resources.pb' or item.startswith(('res/', 'assets/')):
            module.writestr(item, source.read(item))
    for dex in sorted((build / 'dex').glob('classes*.dex')):
        module.write(dex, 'dex/' + dex.name)
PY
    java -jar "$NOBTEEK_BUNDLETOOL_JAR" build-bundle --modules="$phone_build/base.zip" --output="$phone_build/unsigned.aab"
    bundle="$project_root/dist-phone/$name-unsigned.aab"
    if [[ -n "${NOBTEEK_RELEASE_KEYSTORE:-}" ]]; then
        export NOBTEEK_RELEASE_STORE_PASSWORD
        export NOBTEEK_RELEASE_KEY_PASSWORD="${NOBTEEK_RELEASE_KEY_PASSWORD:-$NOBTEEK_RELEASE_STORE_PASSWORD}"
        jarsigner -keystore "$NOBTEEK_RELEASE_KEYSTORE" -storepass:env NOBTEEK_RELEASE_STORE_PASSWORD \
            -keypass:env NOBTEEK_RELEASE_KEY_PASSWORD "$phone_build/unsigned.aab" "$NOBTEEK_RELEASE_KEY_ALIAS"
        jarsigner -verify "$phone_build/unsigned.aab"
        bundle="$project_root/dist-phone/$name.aab"
    fi
    java -jar "$NOBTEEK_BUNDLETOOL_JAR" validate --bundle="$phone_build/unsigned.aab"
    install -m 644 "$phone_build/unsigned.aab" "$bundle"
    sha256sum "$bundle" > "$project_root/dist-phone/AAB_SHA256.txt"
    printf 'Built and validated %s\n' "$bundle"
    exit 0
fi
python3 - "$phone_build" <<'PY'
from pathlib import Path
import sys, zipfile
p=Path(sys.argv[1])
with zipfile.ZipFile(p/'unsigned.apk','a',compression=zipfile.ZIP_DEFLATED) as z:
    for f in (p/'dex').glob('*.dex'): z.write(f,f.name)
PY
"$build_tools/zipalign" -f 4 "$phone_build/unsigned.apk" "$phone_build/aligned.apk"
export NOBTEEK_APK_KEYSTORE_PASSWORD
NOBTEEK_APK_KEYSTORE_PASSWORD="$(python3 -c 'import secrets; print(secrets.token_urlsafe(32))')"
keytool -genkeypair -noprompt -alias preview -keyalg RSA -keysize 2048 -validity 3650 -keystore "$phone_build/preview.p12" -storetype PKCS12 -storepass:env NOBTEEK_APK_KEYSTORE_PASSWORD -keypass:env NOBTEEK_APK_KEYSTORE_PASSWORD -dname "CN=Nobteek Android QA,O=Nobteek Test,C=YE"
apk="$project_root/dist-phone/$name.apk"
"$build_tools/apksigner" sign --ks "$phone_build/preview.p12" --ks-key-alias preview --ks-pass env:NOBTEEK_APK_KEYSTORE_PASSWORD --key-pass env:NOBTEEK_APK_KEYSTORE_PASSWORD --out "$apk" "$phone_build/aligned.apk"
"$build_tools/apksigner" verify --verbose --print-certs "$apk" > "$project_root/dist-phone/APK_SIGNATURE.txt"
"$build_tools/zipalign" -c 4 "$apk"
"$build_tools/aapt" dump badging "$apk" > "$project_root/dist-phone/APK_MANIFEST.txt"
sha256sum "$apk" > "$project_root/dist-phone/APK_SHA256.txt"
rm -f "$phone_build/preview.p12"
echo "Signed Android QA package built and signature verified."
