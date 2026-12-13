<?php
/*
 * worker.php — child process for worker_demo.php (started via proc_open).
 *
 * Simulates heavy work in chunks and streams one JSON object per line to
 * stdout. The parent watches the pipe with webview_watch() and forwards
 * each line to the page, so the GTK loop is never blocked.
 *
 * Protocol: one JSON object per line, e.g.
 *   {"type":"progress","step":1,"total":5,"pct":20,"msg":"..."}
 *   {"type":"done","result":"..."}
 */

$total = 5;

for ($i = 1; $i <= $total; $i++) {
    usleep(700000); // pretend this is expensive computation / IO
    $pct = (int)round($i * 100 / $total);
    fwrite(STDOUT, json_encode([
        'type'  => 'progress',
        'step'  => $i,
        'total' => $total,
        'pct'   => $pct,
        'msg'   => "chunk $i/$total processed",
    ]) . "\n");
    fflush(STDOUT);
}

fwrite(STDOUT, json_encode([
    'type'   => 'done',
    'result' => 'all chunks processed',
]) . "\n");
fflush(STDOUT);