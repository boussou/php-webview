<?php
/*
 * worker_demo.php — heavy work in a child process via proc_open().
 *
 * The GTK main loop (inside webview()) stays sacred: no computation ever
 * runs in it. Instead:
 *
 *   1. proc_open() starts worker.php; its stdout is a pipe.
 *   2. webview_watch($pipe, 'on_worker_data') registers a GLib IO watch:
 *      the main loop wakes up the instant the worker writes something.
 *   3. The PHP callback reads the available lines and forwards each one
 *      to the page with webview_eval("onWorkerEvent(...)").
 *
 * No polling interval, no signals, no Swoole event-loop conflict, and the
 * worker inherits no GUI/X11/WebKit state (unlike pcntl_fork in this
 * process). For large payloads, sysvshm/shmop beats pipes.
 */

if (!function_exists('json_encode')) {
    fwrite(STDERR, "error: the json extension is not loaded.\n"
        . "php74 -n skips php.ini (where json is enabled). Either run with your\n"
        . "normal ini (php74 -f worker_demo.php), or load it explicitly:\n"
        . "  php74 -n -d extension=json -d extension=modules/webview.so -f worker_demo.php\n");
    exit(1);
}

function js($s) {
  return json_encode((string)$s,
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
}

/* Condition bits passed to the watch callback (normalized by the
 * extension, stable across glib versions): */
define('WORKER_READABLE', 1);  /* data available      */
define('WORKER_PRIOR',    2);
define('WORKER_ERROR',    4);  /* error               */
define('WORKER_HUP',      8);  /* peer closed / EOF   */
define('WORKER_NVAL',     16); /* invalid fd          */

$P = null; /* worker pipes, shared with the callback below */

function ts() {
    return date('H:i:s.v');
}

/* One callback per pipe so we always know which stream fired. */
function on_worker_stdout($cond, $fd) {
    worker_pipe($cond, $fd, 'stdout', 1);
}
function on_worker_stderr($cond, $fd) {
    worker_pipe($cond, $fd, 'stderr', 2);
}

function worker_pipe($cond, $fd, $which, $pipe_idx) {
  global $P;

  if ($cond & WORKER_ERROR) {
    echo ts() . " [$which fd=$fd] PIPE ERROR\n";
  }
  if ($cond & WORKER_HUP) {
    echo ts() . " [$which fd=$fd] HUP/EOF\n";
  }

  /* Drain the pipe: fgets() on a non-blocking stream returns false/null
   * when nothing is available and "" at EOF. */
  while (true) {
    $line = fgets($P[$pipe_idx]);
    if ($line === false || $line === null || $line === '') {
      break;
    }
    $line = trim($line);
    if ($line === '') {
      continue;
    }
    echo ts() . " [WORKER:$which] $line\n";
    if ($which === 'stdout') {
      /* Forward to the page as a JS call with the raw JSON line.
       * (webview_eval is fire-and-forget: it never blocks the loop.) */
      webview_eval("onWorkerEvent(" . js($line) . ");");
    }
  }
}

function cb_from_webview($arg) {
  echo "[CALLBACK] from JS: $arg\n";
  return null; /* nothing to eval back */
}

$cmd = [PHP_BINARY, __DIR__ . '/worker.php'];
$proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
if (!is_resource($proc)) {
  fwrite(STDERR, "failed to start worker\n");
  exit(1);
}
$P = $pipes;
stream_set_blocking($pipes[1], false);
stream_set_blocking($pipes[2], false);

if (!webview_watch($pipes[1], 'on_worker_stdout')) {
  exit(1);
}
if (!webview_watch($pipes[2], 'on_worker_stderr')) {
  exit(1);
}

echo "[DEMO] worker started, opening webview (close the window to quit)\n";
webview("file://" . getcwd() . "/worker_demo.html", 'cb_from_webview', 'proc_open Worker Demo');

/* Window closed: tear everything down. */
webview_unwatch($pipes[1]);
webview_unwatch($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
proc_close($proc);
echo "[DEMO] done\n";