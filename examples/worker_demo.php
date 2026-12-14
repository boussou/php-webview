<?php
/*
 * worker_demo.php — parent side of the persistent worker protocol.
 *
 * The worker (worker.php) stays alive for the whole lifetime of
 * this script and the window:
 *
 *   - it idles on a blocking fgets(STDIN) (zero CPU, wakes on message);
 *   - it exits on {"action":"quit"} (sent when the window closes);
 *   - it exits by itself when THIS process dies for any reason: the stdin
 *     pipe's write end closes -> EOF -> the worker's loop breaks;
 *   - it re-checks posix_getppid() during jobs (orphan detection);
 *   - if it dies unexpectedly, this side notices the stdout EOF/HUP and
 *     respawns it (capped at 5 restarts).
 *
 * Safety rule used below: watch callbacks run inside the GTK main-loop
 * dispatch, so they only log and set flags. Anything that touches the
 * process/streams (unwatch, fclose, proc_close, proc_open) is deferred to
 * the demo_pump() timer callback, which runs between loop iterations —
 * outside dispatch — where it is trivially safe.
 *
 * Portability: webview_watch() (GLib IO watches) exists only on the GTK
 * backend. Where it is unavailable (Cocoa/WinAPI builds) it returns
 * false and demo_pump() falls back to draining the pipes on its timer
 * tick instead (~250ms cadence while UI events flow — mouse movement
 * etc.; not guaranteed while completely idle).
 */

if (!function_exists('json_encode')) {
    fwrite(STDERR, "error: the json extension is not loaded.\n"
        . "The -n flag skips php.ini (where json is enabled). Either run with\n"
        . "your normal ini (php -f examples/worker_demo.php), or load it\n"
        . "explicitly: php -d extension=json -d extension=modules/webview.so "
        . "-f examples/worker_demo.php\n");
    exit(1);
}

function js($s) {
    return json_encode((string)$s,
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
}

/* Condition bits passed to watch callbacks (normalized by the extension): */
define('WORKER_READABLE', 1);
define('WORKER_PRIOR',    2);
define('WORKER_ERROR',    4);
define('WORKER_HUP',      8);
define('WORKER_NVAL',     16);

function ts() {
    return date('H:i:s.v');
}

$proc = null;            /* proc_open resource          */
$P = null;               /* [0]=worker stdin (write), [1]=stdout, [2]=stderr */
$worker_alive = false;
$graceful_exit = false;  /* worker said bye/exiting/aborted */
$pending_respawn = false;
$respawns = 0;
$quitting = false;
$watch_ok = false;       /* did webview_watch() register the stdout pipe? Cross-platform (Windows /macOS specific) */

function start_worker() {
    global $proc, $P, $worker_alive, $graceful_exit, $watch_ok;
    $proc = proc_open([PHP_BINARY, __DIR__ . '/worker.php'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        fwrite(STDERR, "failed to start worker\n");
        return false;
    }
    $P = $pipes;
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $worker_alive = true;
    $graceful_exit = false;
    $watch_ok = webview_watch($pipes[1], 'on_worker_stdout');
    if (!$watch_ok) {  
	    /* Cross-platform (Windows / macOS specific) */   
        echo ts() . " [DEMO] IO watches unavailable on this backend — "
            . "falling back to timer polling\n";
    }
    webview_watch($pipes[2], 'on_worker_stderr'); /* best effort */
    return true;
}

function stop_worker($graceful = true) {
    global $proc, $P, $worker_alive;
    if ($proc === null) {
        return;
    }
    if ($graceful && $worker_alive) {
        send_to_worker(['action' => 'quit']);
    }
    /* Runs outside the main-loop dispatch (timer callback / after
     * webview() returned), so tearing down watches and fds is safe. */
    if ($P !== null) {
        webview_unwatch($P[1]);
        webview_unwatch($P[2]);
        fclose($P[0]);
        fclose($P[1]);
        fclose($P[2]);
    }
    proc_close($proc); /* reaps the worker (it exits on quit/EOF) */
    $proc = null;
    $P = null;
    $worker_alive = false;
}

function send_to_worker(array $msg) {
    global $P, $worker_alive;
    if ($P === null || !$worker_alive) {
        return false;
    }
    $ok = fwrite($P[0], json_encode($msg) . "\n") !== false;
    fflush($P[0]);
    return $ok;
}

/* ---- pipe draining (shared by watch callbacks and the polling fallback) */

function drain_worker_pipes() {
    global $P, $worker_alive, $graceful_exit;

    /* stdout */
    while (true) {
        $line = fgets($P[1]);
        if ($line === false || $line === null || $line === '') {
            break;
        }
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        echo ts() . " [WORKER] $line\n";

        $msg = json_decode($line, true);
        $type = is_array($msg) && isset($msg['type']) ? $msg['type'] : '';
        if ($type === 'bye' || $type === 'exiting' || $type === 'aborted') {
            $worker_alive = false;
            $graceful_exit = true;
        }
        /* Forward to the page. webview_eval is fire-and-forget: it never
         * blocks the loop (see php_webview_eval in webview.c). */
        webview_eval("onWorkerEvent(" . js($line) . ");");
    }
	
    if (feof($P[1])) {
        $worker_alive = false; /* EOF: worker gone (detected without a watch) */
    }

    /* stderr (diagnostics only) */
	/* Cross-platform (Windows / macOS specific) */
    while (true) { 
        $line = fgets($P[2]);
        if ($line === false || $line === null || $line === '') {
            break;
        }
        echo ts() . " [worker:stderr] " . trim($line) . "\n";
    }
}

/* ---- watch callbacks: log + flag only, never touch fds/processes ---- */
function on_worker_stdout($cond, $fd) {
    global $worker_alive, $graceful_exit, $pending_respawn;

    if ($cond & WORKER_ERROR) {
        echo ts() . " [worker] PIPE ERROR\n";
    }
    if ($cond & WORKER_HUP) {
        echo ts() . " [worker] stdout EOF\n";
        $worker_alive = false; /* if a bye/exiting line follows, it will
                                  set $graceful_exit during the drain below */
    }

	// Cross-platform (Windows / macOS specific) 
    drain_worker_pipes();

    /* Unexpected death (HUP without a farewell message): ask the pump to
     * respawn — deferred, because we are inside a dispatch callback. */
    if (($cond & WORKER_HUP) && !$worker_alive && !$graceful_exit) {
        $pending_respawn = true;
    }
}

function on_worker_stderr($cond, $fd) {
    global $P;
    if ($cond & WORKER_ERROR) {
        echo ts() . " [worker:stderr] PIPE ERROR\n";
    }
    while (true) {
        $line = fgets($P[2]);
        if ($line === false || $line === null || $line === '') {
            break;
        }
        echo ts() . " [worker:stderr] " . trim($line) . "\n";
    }
}

/* ---- JS -> PHP bridge: the page's "Start job" button lands here ---- */

function cb_from_webview($arg) {
    echo ts() . " [BRIDGE] $arg\n";
    $cmd = json_decode($arg, true);
    if (is_array($cmd) && isset($cmd['action']) && $cmd['action'] === 'job') {
        if (send_to_worker($cmd)) {
            return null; /* progress will stream back on its own */
        }
        return "onWorkerEvent(" . js(json_encode(
            ['type' => 'error', 'msg' => 'worker is not running'])) . ")";
    }
    return null;
}

/* ---- deferred housekeeping: runs between loop iterations ---- */

function demo_pump() {
    global $pending_respawn, $quitting, $respawns, $watch_ok, $P, $worker_alive, $graceful_exit;

	/* Cross-platform (Windows / macOS specific) */
    if (!$watch_ok && $P !== null && !$quitting) {
        /* Polling fallback (backend without IO watches): drain on the
         * timer tick. The tick only happens while UI events flow (mouse
         * movement, paints...), so this is best-effort, not guaranteed
         * while completely idle. */
        drain_worker_pipes();
        if (!$worker_alive && !$graceful_exit) {
            $pending_respawn = true;
        }
    }

    if ($pending_respawn && !$quitting) {
        $pending_respawn = false;
        if ($respawns < 5) {
            $respawns++;
            echo ts() . " [DEMO] worker died unexpectedly — respawning (#$respawns)\n";
            stop_worker(false);
            start_worker();
        } else {
            echo ts() . " [DEMO] worker keeps dying; giving up\n";
        }
    }
    return null;
}

/* ---- main ---- */

if (!start_worker()) {
    exit(1);
}
/* Occupies the single webview timer slot; used as the deferred pump. */
webview_set_timer('demo_pump', 250);

/* Kick off one job right away (the command waits in the pipe until the
 * worker starts reading it). The page's button can re-trigger jobs. */
send_to_worker(['action' => 'job', 'total' => 5]);

echo ts() . " [DEMO] worker started; opening webview — click \"Start job\" "
    . "in the window, close the window to quit\n";
webview("file://" . __DIR__ . "/worker_demo.html", 'cb_from_webview',
        'Persistent Worker Demo');

/* Window closed: graceful shutdown. */
$quitting = true;
stop_worker(true);
echo ts() . " [DEMO] done\n";
