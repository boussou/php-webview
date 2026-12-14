<?php

// System tray menu example.
//
// Requires the extension to be built with libayatana-appindicator3
// (auto-detected via pkg-config; see the "System tray menu" section
// in README.md). On XFCE/GNOME/KDE the icon appears in the notification
// area (StatusNotifierItem).

function cb_from_webview($arg) {
  // Same JS -> PHP -> JS bridge as main.php; the tray example does not
  // need special handling here.
  return "";
}

// Tray icon (path to a PNG/SVG; null would fall back to the window icon,
// then to a default themed icon) and custom menu entries. Each entry maps
// a menu label to JavaScript evaluated in the page when the entry is
// clicked. The menu starts with the built-in "Show / Hide window"
// and ends with the built-in "Quit" entries, and closing the window
// hides it to the tray while the tray is active.
webview_tray(__DIR__ . "/app-icon.png", [
  "Reload page" => "location.reload();",
  "Say hello"   => "alert('Hello from the tray menu!');",
  "Inject HTML" =>
      "document.body.innerHTML += "
      . "'<div style=\"background:lightblue;padding:10px;margin:10px;\">'"
      . " + 'Injected from the tray menu</div>';",
]);

// webview_tray() may also be called while the loop is running (e.g. from
// a JS callback) to update the menu live.

webview("file://" . __DIR__ . "/index.html", "cb_from_webview", "Tray Menu Example", __DIR__ . "/app-icon.png");

echo "Webview finished.\n";
