# Cross Platform WebView extension for PHP-ians

This WebView extension for PHP is built upon [WebView for C and Go](https://github.com/zserge/webview) written by Serge Zaitsev.

# Why WebView for PHP

PHP has always been a server side HTML preprocessor language.  Since it has a huge deployment base and developer base, it makes sense to make it available on the Front-end to build rich and responsive desktop applications.  This repository is first step towards this.

# How it works

This repository makes WebView available as a PHP extension.  The extension provides:

- `webview($url, $callback[, $title[, $icon[, $width, $height]]])` — opens the window and runs the blocking main loop.
- `webview_eval($js)` — evaluates JavaScript in the page. Fire-and-forget (async): it never blocks the loop, and WebKit executes the calls in order.
- `webview_set_title($title)` — changes the window title while the loop is running.
- `webview_set_timer($callback, $interval_ms)` — calls a PHP function from the main loop at a fixed interval; a string returned by the callback is evaluated as JS.
- `webview_watch($stream, $callback)` / `webview_unwatch($stream)` — wakes the main loop when a PHP stream (typically a `proc_open()` pipe) becomes readable and runs the PHP callback. The callback receives `($cond, $fd)` where `$cond` is a normalized bitmask (readable=1, prior=2, error=4, hangup/EOF=8, nval=16) — stable across glib versions, since glib ≥ 2.90 redefined `GIOCondition` as raw poll bits.

Giving below is the PHP code of `examples/main.php` which makes the API self-explanatory:

```php
<?php

function cb_from_webview($arg) {
  webview_eval("document.write('<div id=d1>First script run from PHP</div>')");
  echo "In PHP:", $arg, "\n";
  return "document.body.innerHTML += 'Second script run from PHP';";
}

webview("file://" . __DIR__ . "/index.html", "cb_from_webview");

?>
```

`cb_from_webview()` is passed as second parameter to `webview()` function, which opens the URL specified in the first parameter. Whenever the script (JS) in the HTML page (index.html) calls `window.external.invoke(arg)`, the PHP callback function (`cb_from_webview()`) is invoked with the argument.

The callback function can choose to call `webview_eval()` as shown above.  Whatever string returned by this function is run as script.  If empty string is returned, it is not evaluated.

The callback function acts as a bridge between Javascript and PHP and may be called using JSON string as argument and may indicate the context of call (such as onload, onclick etc.) and corresponding data for the request or callback.

### Window title, icon and size

`webview()` accepts four optional extra parameters after the callback:

```php
webview($url, "cb_from_webview", "My App", "/path/to/icon.png", 1024, 768);
//      url      callback          title        icon (optional)  width  height
```

- 3rd parameter: window title (default: "PHP Application").
- 4th parameter: path to an image file (PNG, SVG, ...) used as the window icon
  (title bar / taskbar). On Linux the GTK backend loads it with GDK-Pixbuf;
  on the other platforms the parameter is currently ignored. If the file is
  missing or unreadable, the window simply opens without a custom icon.
- 5th / 6th parameters: initial window size in pixels (default: 800x600).
  Omit them or pass `0` to keep the defaults. On Linux/GTK the size is the
  window's default (resizable) size; on Windows and macOS it sets the
  startup window rect.

The title can also be changed while the window is open:

```php
webview_set_title("My App — new title");
```

On Linux the desktop panel groups windows by their `WM_CLASS`, which is
derived from the title passed to `webview()` (lowercased ASCII
alphanumerics and `-`, e.g. "My App!" → `my-app`). Applications with
different titles therefore get separate taskbar buttons instead of being
merged into one group. `WM_CLASS` is set when the window is created: a
later `webview_set_title()` updates the title bar but not the grouping
key. An empty title falls back to the `php-webview` class.

### JavaScript dialogs (Linux/GTK)

`alert()`, `confirm()` and `prompt()` calls made by the page are rendered
by the extension itself, not by WebKit's built-in dialog. This keeps the
page URL out of the dialog: WebKit titles its own dialog
`JavaScript - <url>`, which would leak the file path (or full web address)
of the page into the UI. The extension's dialogs are titled with the
window title passed to `webview()` instead, and `confirm()`/`prompt()`
return the usual values to the page. Other script dialogs (e.g. the
before-unload confirmation) keep WebKit's default handling.

### System tray menu (Linux)

The extension can show a system tray (systray) icon with a popup menu,
built on [libayatana-appindicator3](https://github.com/AyatanaIndicators/libayatana-appindicator)
(StatusNotifierItem — the protocol used by the XFCE, KDE and GNOME
notification areas). The library is auto-detected at build time via
pkg-config; on Debian/Ubuntu install the `libayatana-appindicator3-0.1`
dev package and rebuild to enable it. Without it, `webview_tray()`
simply emits a warning.

The icon appears in whichever tray host the desktop provides:

- **StatusNotifierItem** (KDE, GNOME with the AppIndicator extension, or
  XFCE's "Status Notifier" panel plugin — e.g. the
  `xfce4-statusnotifier-plugin` package on Debian/Ubuntu, or build it from
  https://gitlab.xfce.org/panel-plugins/xfce4-statusnotifier-plugin with
  `./autogen.sh && ./configure --prefix=/usr --enable-maintainer-mode &&
  make && sudo make install`, then add it via Panel Preferences → Items):
  the extension registers a StatusNotifierItem through ayatana.
- **Legacy XEmbed systray** (e.g. the XFCE "systray" panel plugin): when no
  StatusNotifierItem host is found on the session bus, the extension falls
  back to its own GtkStatusIcon, which embeds in XEmbed hosts the same way.

In both modes the click behaviour is the same: **left-click toggles the
window**, **right-click opens the menu**.

```php
webview_tray("/path/to/tray-icon.png", [
  "Reload page" => "location.reload();",
  "Inject HTML" => "document.body.innerHTML += '<b>hi</b>';",
]);

webview("file://" . __DIR__ . "/index.html", "cb_from_webview");
```

`webview_tray(?string $icon, array $items)`:

- `$icon`: path to the tray icon (PNG/SVG). `null` falls back to the
  window icon (4th parameter of `webview()`), then to a default themed icon.
- `$items`: associative array `label => javascript`; clicking a menu
  entry evaluates its JavaScript in the page.
- The menu starts with the built-in **Show / Hide window** and ends
  with **Quit**.
- **Left-clicking the tray icon** toggles the window (show/hide);
  right-clicking (or the menu) still opens the menu.
- While the tray is active, closing the window hides it to the tray
  instead of quitting the application.
- `webview_tray()` may be called before `webview()` or from inside a
  callback while the loop is running; the menu is then updated live.
  Calling it again replaces the custom items.

See [examples/tray_menu.php](examples/tray_menu.php) for a complete example.

### Troubleshooting: startup segfault with a broken accessibility bus

If the app segfaults right after startup and the console shows

    atspi-WARNING: Couldn't register with accessibility bus: Did not receive a reply.

then the session's AT-SPI accessibility registry is unresponsive and the
ATK bridge (used by GTK/WebKit) crashes the process. Work around it by
disabling the bridge:

    NO_AT_BRIDGE=1 php74 -dextension=modules/webview.so -f examples/main.php

The proper fix is to restart the session's accessibility bus
(kill the wedged helpers with `pkill -f at-spi` — D-Bus re-activates
them on next use — or log out and back in).

# Keeping the UI responsive: heavy work in a worker process

The GTK main loop and your PHP code share **one thread**: while PHP runs (inside a callback, a timer tick, or between loop iterations) the loop is not pumped — the window stops repainting, input is not processed, and JS→PHP messages pile up. Keep every callback short, and move anything heavy **out of the loop process**. Three options were considered:

## Why not `pcntl_fork()`

Forking from a process that has X11, DBus, WebKit IPC sockets and GTK/C++ state is a classic trap: the child inherits all of it, and when the child finishes, PHP's shutdown sequence *and* the WebKit/GTK C++ destructors run inside the child — closing or double-freeing resources the parent is still using. Symptoms: dead window, hangs, or crashes seconds later. If you must fork, the child should immediately `pcntl_exec()` into a clean program (or exit via SIGKILL to skip all shutdown handlers), and the parent should reap with `pcntl_waitpid($pid, $st, WNOHANG)`.

## Why not Swoole

Swoole brings its own epoll-based event loop, but this extension already has *the* loop: the GTK main context. There is no supported way to interleave two loops in one process (`Swoole\Event::wait()` blocks), and building Swoole via pecl against a custom PHP build is a compatibility gamble for zero in-process benefit. Swoole fits **inside a worker child process** (coroutine pool for fan-out work), or if you restructure the app around a Swoole server with the webview as a thin client.

## The approach taken: persistent worker + `proc_open()` + `webview_watch()`

The worker is a long-lived separate process started with `proc_open()` — it inherits no GUI state. The parent watches its stdout pipe with `webview_watch()` (a GLib IO watch, `g_io_add_watch`): the main loop wakes up **the instant** the worker writes. No polling interval, no signals, no event-loop conflict.

**Protocol** — one JSON object per line, in both directions:

| direction | messages |
|---|---|
| parent → worker (stdin) | `{"action":"job","total":5}`, `{"action":"ping"}`, `{"action":"quit"}` |
| worker → parent (stdout) | `{"type":"ready","pid":N}`, `{"type":"progress",...}`, `{"type":"result",...}`, `{"type":"pong"}`, `{"type":"bye"}`, `{"type":"exiting"}`, `{"type":"aborted"}` |

The worker idles on a **blocking `fgets(STDIN)`** — that is its "sleep": zero CPU, and it wakes on the exact message instead of a polling interval.

```php
// parent (examples/worker_demo.php) — condensed
$proc = proc_open([PHP_BINARY, __DIR__ . '/worker.php'],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
stream_set_blocking($pipes[1], false);
webview_watch($pipes[1], 'on_worker_stdout');   // wakes the loop on data

function on_worker_stdout($cond, $fd) {
    global $P;
    while (($line = fgets($P[1])) !== false && $line !== null && $line !== '') {
        webview_eval("onWorkerEvent(" . js(trim($line)) . ");");
    }
}

send_to_worker(['action' => 'job', 'total' => 5]);   // via fwrite($P[0], ...)
webview("file://" . __DIR__ . "/worker_demo.html", 'cb_from_webview', 'Demo');
// window closed → send_to_worker(['action' => 'quit']) → proc_close()
```

```php
// worker (worker.php)
while (true) {
    $cmd = json_decode(trim(fgets(STDIN)), true);   // blocks = sleeps, no CPU
    if ($cmd === null) break;                        // EOF: parent is gone
    if ($cmd['action'] === 'quit') break;
    if ($cmd['action'] === 'job') {
        foreach (chunks($cmd['total']) as $chunk) {
            if (posix_getppid() !== $ppid) exit;     // orphaned: parent died
            doHeavyWork($chunk);   // seconds, minutes — the UI never notices
            fwrite(STDOUT, json_encode(['type' => 'progress', ...]) . "\n");
            fflush(STDOUT);
        }
    }
}
```

**Lifecycle guarantees** — the worker lives exactly as long as the main script and the window:

1. *Graceful*: closing the window makes `webview()` return → the parent sends `{"action":"quit"}` → the worker says `bye` and exits → `proc_close()` reaps it.
2. *Parent dies any way at all* (clean exit, crash, even `SIGKILL`): the kernel closes the parent's end of the stdin pipe → the worker's blocking `fgets(STDIN)` gets EOF → the worker exits. It can never outlive its parent.
3. *Orphan safety net*: during jobs the worker re-checks `posix_getppid()` — if it was reparented, the job aborts (`{"type":"aborted"}`) and the worker exits.
4. *Worker dies unexpectedly*: the parent sees the stdout EOF/HUP without a farewell message and **respawns** it (capped at 5 restarts). Respawn is deferred to the `webview_set_timer()` pump so process/stream teardown always happens *outside* the main-loop dispatch.
5. *Liveness (optional)*: the `ping`/`pong` action is implemented for heartbeat monitoring; a hung (not dead) worker is only detectable this way.

### Cross-platform notes (Windows / macOS)

- **Protocol & lifecycle: portable.** `proc_open()`, JSON-line pipes, blocking `fgets(STDIN)` and the stdin-EOF guarantee work on all three backends. On Windows there is no `posix_getppid()`, so the worker's orphan check degrades to "always alive" and the EOF guarantee carries the lifecycle (TerminateProcess/taskkill close the handles exactly like a POSIX kill). Writes to a dead parent are suppressed (`@fwrite`) instead of dying on SIGPIPE/write errors.
- **`webview_watch()`: GTK backend only.** It is built on GLib (`g_io_add_watch`), which only exists in the GTK build. On Cocoa/WinAPI builds the functions are compile-safe stubs that return `false`, and `worker_demo.php` automatically falls back to **timer polling** (`webview_set_timer` + non-blocking `fgets` drain + `feof()` for death detection) at ~250 ms cadence while UI events flow — best-effort, not guaranteed while completely idle. A future native port could use `NSFileHandle`/CFRunLoop sources on macOS and a watcher thread + `PostMessage` (waking `GetMessage`) on Windows; the backend already exposes `webview_dispatch()` for exactly that kind of wake-up.
- **`webview_eval()` semantics differ per backend.** GTK: fire-and-forget async (this repo's fix — no blocking spin, no `js_busy` deadlock). Cocoa: `evaluateJavaScript:completionHandler:` with a NULL handler — already async. WinAPI: **synchronous** IE `IHTMLDocument2` eval — it blocks the UI thread while the script runs, so keep page-side JS short there.
- The Mac/Windows builds of these changes have not been tested on real hardware.

Working example: `examples/worker_demo.php` (parent), `examples/worker.php` (worker), `examples/worker_demo.html` (page with a progress bar, a **Start job** button that dispatches through the JS→PHP bridge, and a Ping button). Every worker event is echoed back through the bridge so the terminal log proves the JS ran. Run it with:

```sh
php74 -n -d extension=json -d extension=$PWD/modules/webview.so -f examples/worker_demo.php
```

Notes:

- **IO-bound work** (HTTP APIs, DB) needs no worker at all: open the socket with `stream_set_blocking($s, false)` and poll it in the loop, or hand the stream to `webview_watch()`.
- **Large/binary payloads**: pipes are fine for text; use `sysvshm`/`shmop` for big data.
- A worker may use pcntl, Swoole or threads *internally* — the child has no GUI to corrupt.
- Never call blocking PHP work inside `cb_from_webview()` or timer callbacks: they run inside the loop.

# Usage

The procedure to build the extension differs from OS to OS.

## Mac OS

Ensure PHP 5.6+ or 7+ is installed. Clone this repository, make it current folder and run following commands:

```sh
phpize
./configure CFLAGS="-DWEBVIEW_COCOA=1 -framework WebKit"
make
```

Once the `.so` file is successfully built, you can invoke the sample by using the following command:

`php -dextension=modules/webview.so examples/main.php`

## Windows

Building on Windows is a bit tricky. First download [PHP CLI](https://windows.php.net/downloads/releases/php-7.3.2-nts-Win32-VC15-x64.zip) corresponding to your system architecture (x86/x64) and Visual Studio version. Unzip to say `c:\php7.3.2`, Open Visual Studio command prompt, change directory to this folder.  Clone this repository under ext folder.

Download [php-sdk](https://github.com/Microsoft/php-sdk-binary-tools) and unzip into different folder (say `c:\php-sdk`).  On the command prompt, add path with `path=%path%;c:\php-sdk\bin;c:\php-sdk\msys2\usr\bin`.

Run `buildconf.bat`, `configure --disable-all --enable-cli --enable-webview`.  Verify if configure will build `webview` as shared library.  Then run `nmake`.  This will build `php_webview.dll` into the corresponding folder such as `x64\Release_TS`.

To run the example, cd to the folder such as `x64\Release_TS`, run `php -dextension=php_webview.dll c:\php7.3.2\ext\php_webview\examples\main.php`

## Linux

The procedure to build on Linux is almost same as of MacOS except following commands (Tested with PHP 5.6 and 7.2 on Linux Mint 19).  Before running, ensure `pkg-config`, `gtk+-3.0` and `webkit2gtk-4.0` are installed using `apt`. Optionally install `libayatana-appindicator3-0.1` (dev package) to enable the system tray menu — see the "System tray menu (Linux)" section above.

```sh
phpize
./configure CFLAGS="-DWEBVIEW_GTK=1 `pkg-config --cflags --libs gtk+-3.0 webkit2gtk-4.0`"
make
```

Once the `.so` file is successfully built, you can invoke the sample by using the following command:

```sh
php -dextension=modules/webview.so -f examples/main.php 
php -dextension=modules/webview.so -f examples/main_with_timer.php 
```

currently on arch it is php74:
```sh
php74 -n -dextension=modules/webview.so -f examples/main.php 
php74 -n -dextension=modules/webview.so -f examples/main_with_timer.php 
```

To try the system tray example instead:

```sh
php74 -n -dextension=modules/webview.so examples/tray_menu.php
```

The tray icon should appear in your desktop's notification area.

To try the async worker demo instead (it needs the json extension for json_encode):

```sh
# in php74 you need to add json extension to have json_encode
php74 -n -d extension=json -d extension=$PWD/modules/webview.so -f examples/worker_demo.php
```

# Screenshot

![](ss_php_1.png?raw=true) ![](ss_php_2.png?raw=true)
