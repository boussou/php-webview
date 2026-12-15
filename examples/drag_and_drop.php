<?php

// Drag & drop demo host: opens drag_and_drop.html in a webview and reacts
// to drop events forwarded from the page via window.external.invoke().
//
// Run:  php74 -dextension=modules/webview.so examples/drag_and_drop.php
//
// The page (drag_and_drop.html) sends JSON like:
//   {"action":"drop","path":"file:///home/user/photo.png"}
//   {"action":"drop","name":"photo.png","size":12345,"path":null}
// (path is null for the dt.files branch — a file:// page cannot read local
// paths itself, so the URI branch is the one that reaches the disk.)

// Encode a PHP string as a safe JavaScript string literal (json_encode
// escapes quotes, backslashes, newlines; the HEX flags also neutralize
// < > & " ' so the literal cannot break out of any context).
function js($s) {
  return json_encode((string)$s,
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
}

// Turn a file:// (or plain) URI into a local path and describe the file.
function describe_uri($uri) {
  $path = $uri;
  if (stripos($path, 'file://') === 0) {
    $path = rawurldecode(substr($path, 7));
  }
  if (!is_string($path) || $path === '' || !file_exists($path)) {
    return "not a local readable file";
  }
  if (is_dir($path)) {
    return sprintf('directory (%d entries)', count(scandir($path)));
  }
  return sprintf('%s bytes', number_format(filesize($path)));
}

function cb_from_webview($arg) {
  echo "[DEBUG] Callback called with arg: $arg\n";

  $data = json_decode($arg, true);
  if (!is_array($data) || !isset($data['action']) || $data['action'] !== 'drop') {
    echo "[DEBUG] Not a drop message; ignoring\n";
    return null;
  }

  $path = isset($data['path']) ? $data['path'] : null;

  if ($path === null) {
    // dt.files branch: the browser hid the real path; only name/size known.
    $name = isset($data['name']) ? $data['name'] : '(unknown)';
    $size = isset($data['size']) ? number_format($data['size']) : '?';
    echo "[DEBUG] Dropped file (no path): $name, $size bytes\n";
    return 'phpReply(' . js("dropped \"$name\" ($size bytes) — path hidden by browser") . ');';
  }

  echo "[DEBUG] Dropped path: $path\n";
  $info = describe_uri($path);
  echo "[DEBUG] $info\n";
  return 'phpReply(' . js("received $path — $info") . ');';
}

echo "[DEBUG] Starting webview...\n";

webview(
  "file://" . __DIR__ . "/drag_and_drop.html",
  "cb_from_webview",
  "Drag & Drop Demo",
  __DIR__ . "/app-icon.png"
);

echo "[DEBUG] Webview finished.\n";
