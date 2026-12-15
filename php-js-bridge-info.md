# how is the communcation between php and JS ? is there any port used ?

Most important thing: 
**No port opened at all**. **NONE**. **NEVER**.

> The communication is entirely **in-process**, through the native WebView's JS bridge.

So no http server risk. No man-in-the-middle attack. **Never blocked by Antivirus/firewall**.

## Is there a open port?

**No.** Everything happens in a single process via the webview engine's internal message-passing API. The only URL involved is `file://...index.html` — that's just a file path passed to the webview, not a network listener. There's no `php -S`, no `localhost:PORT`, no WebSocket.

That's also why this design differs from typical web apps: PHP here is not a server answering requests — it's a callback invoked by the embedded browser, and the "response" is JS evaluated in the same window. 


## How it works

Your PHP process runs the webview window directly (no server, no HTTP, no socket). The extension (`webview.c`) wraps [zserge/webview](https://github.com/zserge/webview), which uses the OS-native webview: GTK+WebKit2GTK on Linux, WKWebView on macOS, the IE/EdgeHTML `IDispatch` bridge on Windows.

### JS → PHP direction

In `index.html` the page calls:

```js
window.external.invoke(jsonString);
```

That `window.external` object is **injected by the native layer**, not a network thing:

- **Linux/WebKit2GTK** (webview.h): after page load, `window.external = {invoke: function(x){ window.webkit.messageHandlers.external.postMessage(x); }}` is evaluated in the page. The `postMessage` is caught by `external_message_received_cb`, which converts the JS string and calls `w->external_invoke_cb(w, s)`.
- **Windows** (webview.h): a custom `IDispatch` object exposed to the browser control; `JS_Invoke` intercepts the `invoke` call and forwards the BSTR.
- **macOS** (webview.h): an Objective-C message handler (`webkit.messageHandlers.external`) calls `external_invoke_cb`.

All of these funnel into `my_cb()` in `webview.c`, which uses `call_user_function()` to invoke your PHP callback (`cb_from_webview` from `main.php`) with the JSON string.

### PHP → JS direction

Two ways, both direct JavaScript injection into the page — no network:

1. **Return value of the callback**: if `cb_from_webview()` returns a string, (webview.c) executes it as JS via `php_webview_eval()`.
2. **Explicit `webview_eval()`**: your callback calls it directly (e.g. `webview_eval("document.body.innerHTML += ...")` `main.php`); this maps to `webkit_web_view_evaluate_javascript()` (or the platform equivalent).

### Data format

Everything is just **plain strings** — typically JSON (`JSON.stringify` on the JS side, `json_decode` on the PHP side in your example). Some simple `js()`/`html()` helpers in main.php handle escaping so the strings can't break out of their context.
