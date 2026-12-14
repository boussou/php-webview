<?php
/*
 * worker.php — long-lived worker for worker_demo.php.
 *
 * Protocol (one JSON object per line, in both directions):
 *
 *   parent -> worker (stdin):
 *     {"action":"job","total":5}   run a job (progress streamed back)
 *     {"action":"ping"}            liveness check -> {"type":"pong"}
 *     {"action":"quit"}            graceful shutdown  -> {"type":"bye"}
 *
 *   worker -> parent (stdout):
 *     {"type":"ready","pid":N}     emitted once at startup
 *     {"type":"progress","step":i,"total":n,"pct":p,"msg":"..."}
 *     {"type":"result","msg":"..."}        job finished
 *     {"type":"pong"} / {"type":"bye"} / {"type":"error","msg":"..."}
 *     {"type":"aborted","msg":"..."}       parent died mid-job
 *     {"type":"exiting","pid":N}           emitted right before exit
 *
 * Lifecycle — the worker never outlives its parent by more than a moment:
 *  - the idle "sleep" is a blocking fgets(STDIN): zero CPU, wakes exactly
 *    on message (strictly better than a sleep-poll loop);
 *  - when the parent dies for ANY reason (clean exit, crash, SIGKILL), the
 *    parent's end of the stdin pipe closes -> fgets() returns EOF -> exit;
 *  - {"action":"quit"} gives a graceful shutdown when the window closes;
 *  - during jobs, posix_getppid() is re-checked: if we were reparented
 *    (parent died in a way that left stdin open), the job aborts.
 */

function emit(array $msg) {
    /* @: a dead parent turns the pipe into a write error (POSIX: SIGPIPE
     * may be ignored by PHP; Windows: plain write failure) — the EOF /
     * ppid checks below are what actually end the worker. */
    @fwrite(STDOUT, json_encode($msg) . "\n");
    fflush(STDOUT);
}

function parent_alive($orig_ppid) {
  	/* Cross-platform (Windows / macOS specific) */
    if (!function_exists('posix_getppid')) {
        /* Windows has no posix_getppid(): rely on the stdin-pipe EOF
         * guarantee instead (parent death closes the write end). */
        return true;
    }
    return posix_getppid() === $orig_ppid;
}

$ppid = function_exists('posix_getppid') ? posix_getppid() : 0;
emit(['type' => 'ready', 'pid' => getmypid(), 'ppid' => $ppid]);

$quit = false;
while (!$quit) {
    /* Blocking read = the "sleep": no CPU, wakes exactly on a message. */
    $line = fgets(STDIN);
    if ($line === false || $line === '') {
        break; /* EOF: parent gone or closed stdin */
    }
    $line = trim($line);
    if ($line === '') {
        continue;
    }
    $cmd = json_decode($line, true);
    if (!is_array($cmd) || !isset($cmd['action'])) {
        emit(['type' => 'error', 'msg' => "malformed command: $line"]);
        continue;
    }

    switch ($cmd['action']) {
        case 'job':
            $total = isset($cmd['total']) ? max(1, (int)$cmd['total']) : 5;
            $aborted = false;
            for ($i = 1; $i <= $total; $i++) {
                if (!parent_alive($ppid)) {
                    emit(['type' => 'aborted', 'msg' => 'parent died mid-job']);
                    $aborted = true;
                    break;
                }
                usleep(700000); /* pretend: expensive computation / IO */
                emit(['type'    => 'progress',
                      'step'    => $i,
                      'total'   => $total,
                      'pct'     => (int)round($i * 100 / $total),
                      'msg'     => "chunk $i/$total processed"]);
            }
            if (!$aborted) {
                emit(['type' => 'result', 'msg' => 'all chunks processed']);
            }
            break;

        case 'ping':
            emit(['type' => 'pong']);
            break;

        case 'quit':
            emit(['type' => 'bye']);
            $quit = true;
            break;

        default:
            emit(['type' => 'error', 'msg' => 'unknown action: ' . $cmd['action']]);
    }
}

emit(['type' => 'exiting', 'pid' => getmypid()]);