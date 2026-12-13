<?php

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
    
    // Execute some JavaScript to show the callback worked
    webview_eval("console.log('PHP callback executed successfully!');");
    webview_eval("document.body.innerHTML += '<div style=\"background:lightgreen;padding:10px;margin:10px;\">PHP has processed a JSON:<br><div style=\"font-weight:-1pt;padding:10px;margin:10px;\"><b>Action:</b> $action<br><b>Received message from JS:</b> $message<br><b>At:</b> $timestamp<br></div>(this html is coming from php code)</div>';");
    
    // Return JavaScript based on action
    if ($action === 'alert') {
      return "console.log('PHP callback returned successfully'); alert('Alert action processed! Message: $message');"; 
    } else {
      return "console.log('PHP callback returned successfully'); alert('Unknown action: $action');"; 
    }
  } else {
    echo "[DEBUG] Failed to parse JSON, treating as plain text\n";
    echo "In PHP: Received from JavaScript: $arg\n";
    
    // Execute some JavaScript to show the callback worked
    webview_eval("console.log('PHP callback executed successfully!');");
    webview_eval("document.body.innerHTML += '<div style=\"background:lightgreen;padding:10px;margin:10px;\">PHP Callback executed with arg: <b>$arg</b> <br>(this html is added from php code)</div>';");
    
    // Return JavaScript to execute
    return "console.log('PHP callback returned successfully'); alert('Callback successful! Arg was: $arg');"; 
  }
}

echo "[DEBUG] Starting webview...\n";

// Example 1: Using default title
// webview("file://" . getcwd() . "/index.html", "cb_from_webview");

// Example 2: Using custom title
webview("file://" . getcwd() . "/index.html", "cb_from_webview", "My Custom PHP WebView");

//push php to js
webview_eval("console.log('hi')");

echo "[DEBUG] Webview finished.\n";

?>
