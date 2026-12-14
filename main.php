<?php

// Encode a PHP string as a safe JavaScript string literal (json_encode
// escapes quotes, backslashes, newlines; the HEX flags also neutralize
// < > & " ' so the literal cannot break out of any context).
function js($s) {
  return json_encode((string)$s,
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
}

// Escape a PHP string for safe embedding in HTML content.
function html($s) {
  return htmlspecialchars((string)$s, ENT_QUOTES);
}

function cb_from_webview($arg) {
  echo "[DEBUG] PHP Callback called with arg: $arg\n";
  echo "[DEBUG] Executing JavaScript from PHP...\n";

  // Try to parse JSON data
  $data = json_decode($arg, true);
  if ($data !== null) {
    echo "[DEBUG] Parsed JSON data:\n";
    echo "  Action: " . $data['action'] . "\n";
    echo "  Message: " . $data['payload']['message'] . "\n";
    echo "  Timestamp: " . $data['payload']['at'] . "\n";

    $action = $data['action'];
    $message = $data['payload']['message'];
    $timestamp = $data['payload']['at'];

    // Build the HTML fragment with html() escaping, then pass it to JS
    // as a json-encoded literal so no payload can break out of the
    // JavaScript string or inject markup.
    $fragment = '<div style="background:lightgreen;padding:10px;margin:10px;">'
      . 'PHP processed JSON:<br>'
      . '<b>Action:</b> ' . html($action) . '<br>'
      . '<b>Message:</b> ' . html($message) . '<br>'
      . '<b>At:</b> ' . html($timestamp) . '<br>'
      . '(this html is added from php code)</div>';

    // Execute some JavaScript to show the callback worked
    webview_eval("console.log('PHP callback executed successfully!');");
    webview_eval("document.body.innerHTML += " . js($fragment) . ";");

    // Return JavaScript based on action
    if ($action === 'alert') {
      return "console.log('PHP callback returned successfully'); alert("
        . js("Alert action processed! Message: " . $message) . ");";
    } else {
      return "console.log('PHP callback returned successfully'); alert("
        . js("Unknown action: " . $action) . ");";
    }
  } else {
    echo "[DEBUG] Failed to parse JSON, treating as plain text\n";
    echo "In PHP: Received from JavaScript: $arg\n";

    $fragment = '<div style="background:lightgreen;padding:10px;margin:10px;">'
      . 'PHP Callback executed with arg: <b>' . html($arg) . '</b> '
      . '<br>(this html is added from php code)</div>';

    // Execute some JavaScript to show the callback worked
    webview_eval("console.log('PHP callback executed successfully!');");
    webview_eval("document.body.innerHTML += " . js($fragment) . ";");

    // Return JavaScript to execute
    return "console.log('PHP callback returned successfully'); alert("
      . js("Callback successful! Arg was: " . $arg) . ");";
  }
}

echo "[DEBUG] Starting webview...\n";

// Example 1: Using default title
// webview("file://" . getcwd() . "/index.html", "cb_from_webview");

// Example 2: Using custom title
// webview("file://" . getcwd() . "/index.html", "cb_from_webview", "My Custom PHP WebView");

// Example 3: Custom title + window icon (4th parameter: path to a PNG/SVG image)
// The icon is a random icon (helium) copied next to this script: could be an absolute path.
webview("file://" . getcwd() . "/index.html", "cb_from_webview",
        "My Custom PHP WebView", __DIR__ . "/helium.png");

echo "[DEBUG] Webview finished.\n";

