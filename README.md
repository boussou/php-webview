# Cross Platform WebView extension for PHP-ians

This WebView extension for PHP is built upon [WebView for C and Go](https://github.com/zserge/webview) written by Serge Zaitsev.

# Why WebView for PHP

PHP has always been a server side HTML preprocessor language.  Since it has a huge deployment base and developer base, it makes sense to make it available on the Front-end to build rich and responsive desktop applications.  This repository is first step towards this.

# How it works

This repository makes WebView available as a PHP extension.  The extension provides:

- `webview($url, $callback[, $title])` — opens the window and runs the blocking main loop.
- `webview_eval($js)` — evaluates JavaScript in the page. Fire-and-forget (async): it never blocks the loop, and WebKit executes the calls in order.
- `webview_set_timer($callback, $interval_ms)` — calls a PHP function from the main loop at a fixed interval; a string returned by the callback is evaluated as JS.
- `webview_watch($stream, $callback)` / `webview_unwatch($stream)` — wakes the main loop when a PHP stream (typically a `proc_open()` pipe) becomes readable and runs the PHP callback. The callback receives `($cond, $fd)` where `$cond` is a normalized bitmask (readable=1, prior=2, error=4, hangup/EOF=8, nval=16) — stable across glib versions, since glib ≥ 2.90 redefined `GIOCondition` as raw poll bits.

Giving below is the PHP code of `main.php` which makes the API self-explanatory:

```php
<?php

function cb_from_webview($arg) {
  webview_eval("document.write('<div id=d1>First script run from PHP</div>')");
  echo "In PHP:", $arg, "\n";
  return "document.body.innerHTML += 'Second script run from PHP';";
}

webview("file://" . getcwd() . "/index.html", "cb_from_webview");

?>
```

`cb_from_webview()` is passed as second parameter to `webview()` function, which opens the URL specified in the first parameter. Whenever the script (JS) in the HTML page (index.html) calls `window.external.invoke(arg)`, the PHP callback function (`cb_from_webview()`) is invoked with the argument.

The callback function can choose to call `webview_eval()` as shown above.  Whatever string returned by this function is run as script.  If empty string is returned, it is not evaluated.

The callback function acts as a bridge between Javascript and PHP and may be called using JSON string as argument and may indicate the context of call (such as onload, onclick etc.) and corresponding data for the request or callback.

# Keeping the UI responsive: heavy work in a worker process

The GTK main loop and your PHP code share **one thread**: while PHP runs (inside a callback, a timer tick, or between loop iterations) the loop is not pumped — the window stops repainting, input is not processed, and JS→PHP messages pile up. Keep every callback short, and move anything heavy **out of the loop process**. Three options were considered:

## Why not `pcntl_fork()`

Forking from a process that has X11, DBus, WebKit IPC sockets and GTK/C++ state is a classic trap: the child inherits all of it, and when the child finishes, PHP's shutdown sequence *and* the WebKit/GTK C++ destructors run inside the child — closing or double-freeing resources the parent is still using. Symptoms: dead window, hangs, or crashes seconds later. If you must fork, the child should immediately `pcntl_exec()` into a clean program (or exit via SIGKILL to skip all shutdown handlers), and the parent should reap with `pcntl_waitpid($pid, $st, WNOHANG)`.

## Why not Swoole

Swoole brings its own epoll-based event loop, but this extension already has *the* loop: the GTK main context. There is no supported way to interleave two loops in one process (`Swoole\Event::wait()` blocks), and building Swoole via pecl against a custom PHP build is a compatibility gamble for zero in-process benefit. Swoole fits **inside a worker child process** (coroutine pool for fan-out work), or if you restructure the app around a Swoole server with the webview as a thin client.

## The approach taken: `proc_open()` + `webview_watch()`

The worker is a completely separate process started with `proc_open()` — it inherits no GUI state. The parent watches the worker's stdout pipe with `webview_watch()`, which registers a GLib IO watch (`g_io_add_watch`): the main loop wakes up **the instant** the worker writes. No polling interval, no signals, no event-loop conflict.

Protocol: the worker writes one JSON object per line to stdout; the parent's callback drains the non-blocking pipe and forwards each line to the page:

```php
// parent (worker_demo.php)
$proc = proc_open([PHP_BINARY, __DIR__ . '/worker.php'],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
stream_set_blocking($pipes[1], false);
$P = $pipes; // shared with the callback below

function on_worker_stdout($cond, $fd) {
    global $P;
    while (($line = fgets($P[1])) !== false && $line !== null && $line !== '') {
        webview_eval("onWorkerEvent(" . js(trim($line)) . ");");
    }
}

webview_watch($pipes[1], 'on_worker_stdout');
webview("file://" . getcwd() . "/worker_demo.html", 'cb_from_webview', 'Worker Demo');
```

```php
// worker (worker.php): heavy work, streamed as JSON lines
foreach (chunks() as $chunk) {
    doHeavyWork($chunk);                      // seconds, minutes — the UI never notices
    fwrite(STDOUT, json_encode(['type' => 'progress', 'pct' => $pct]) . "\n");
    fflush(STDOUT);
}
```

Working example: `worker_demo.php` (parent), `worker.php` (worker), `worker_demo.html` (page with a progress bar). Run it with:

```sh
php74 -n -d extension=json -d extension=$PWD/modules/webview.so -f worker_demo.php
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

`php -dextension=modules/webview.so main.php`

## Windows

Building on Windows is a bit tricky. First download [PHP CLI](https://windows.php.net/downloads/releases/php-7.3.2-nts-Win32-VC15-x64.zip) corresponding to your system architecture (x86/x64) and Visual Studio version. Unzip to say `c:\php7.3.2`, Open Visual Studio command prompt, change directory to this folder.  Clone this repository under ext folder.

Download [php-sdk](https://github.com/Microsoft/php-sdk-binary-tools) and unzip into different folder (say `c:\php-sdk`).  On the command prompt, add path with `path=%path%;c:\php-sdk\bin;c:\php-sdk\msys2\usr\bin`.

Run `buildconf.bat`, `configure --disable-all --enable-cli --enable-webview`.  Verify if configure will build `webview` as shared library.  Then run `nmake`.  This will build `php_webview.dll` into the corresponding folder such as `x64\Release_TS`.

To run the example, cd to the folder such as `x64\Release_TS`, run `php -dextension=php_webview.dll c:\php7.3.2\ext\php_webview\main.php`

## Linux

The procedure to build on Linux is almost same as of MacOS except following commands (Tested with PHP 5.6 and 7.2 on Linux Mint 19).  Before running, ensure `pkg-config`, `gtk+-3.0` and `webkit2gtk-4.0` are installed using `apt`.

```sh
phpize
./configure CFLAGS="-DWEBVIEW_GTK=1 `pkg-config --cflags --libs gtk+-3.0 webkit2gtk-4.0`"
make
```

Once the `.so` file is successfully built, you can invoke the sample by using the following command:

```sh
# you need to add json extension to have json_encode
php74 -n -d extension=json -d extension=$PWD/modules/webview.so -f worker_demo.php

php -dextension=modules/webview.so -f main.php
```


# Screenshot

![](ss_php_1.png?raw=true) ![](ss_php_2.png?raw=true)
