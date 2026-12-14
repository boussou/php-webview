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

function my_timer_callback() {
  static $count = 0;
  $count++;

  $when = date('H:i:s');
  echo "[TIMER] Timer callback #$count executed at $when\n";

  // Inject JavaScript to update the page. The DOM is built with
  // createElement/textContent and every dynamic value is passed through
  // js() as a json-encoded literal, so nothing can escape the script.
  $text = "Timer calls: $count (last: $when)";
  $js = "console.log(" . js("Timer callback #$count from PHP") . ");";
  $js .= "if (document.getElementById('timer-info')) {";
  $js .= "  document.getElementById('timer-info').textContent = " . js($text) . ";";
  $js .= "} else {";
  $js .= "  var d = document.createElement('div');";
  $js .= "  d.id = 'timer-info';";
  $js .= "  d.style.cssText = 'background:yellow;padding:10px;margin:10px;';";
  $js .= "  d.textContent = " . js($text) . ";";
  $js .= "  document.body.appendChild(d);";
  $js .= "}";

  return $js;
}

echo "[DEBUG] Starting webview with timer...\n";

// Set up timer to call my_timer_callback every 3 seconds
webview_set_timer('my_timer_callback', 3000);

// Start the webview
webview("file://" . __DIR__ . "/index.html", "cb_from_webview", "WebView with Timer");

echo "[DEBUG] Webview finished.\n";

?>
