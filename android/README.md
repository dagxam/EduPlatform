# UROVIA Android
Native entry point with Android System WebView. Opens the official HTTPS origin
`https://urovia.ru/`, not a browser shortcut. Package `ru.urovia.app`.
Build with JDK 17, Gradle 8.9, Android SDK 35: `bash ./gradlew :app:lintRelease :app:assembleRelease` from `android/` (Windows: `gradlew.bat`).
The release output is unsigned until the official project key is applied.
Do not publish debug builds or ephemeral signatures; store the long-term key and
its password outside the repository. No third-party SDK, native bridges,
storage permissions, microphone, contacts, SMS, data backup or cleartext access.
Android 12+ backup and device-transfer exclusions cover every supported domain,
including WebView session cookies; Android 6–11 backups are disabled via the manifest.
Camera is optional and requested only for the site's own video permission.
The system file picker handles uploads; HTTPS downloads are saved using the
system document picker with a 100 MiB cap; redirects are refused. Browser
blob: CSV export and HTML printing currently require the browser version.
Security lifecycle events use existing strict assessment logic (ordinary
attempt behaviour is not changed on a temporary pause); split screen sends
a strict terminal signal, and existing server heartbeat/timeout rules remain.
Android WebView version, OS-specific permission/file picker behaviour and
physical device performance still need real-device testing.
