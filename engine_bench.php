<?php
// engine_bench.php — CPU/alloc-heavy engine benchmark.
// Compatible with PHP 5.6 / 7.4 / 8.5 (no version-specific syntax).
// Usage: php engine_bench.php
// Reports per-workload wall time + net allocation delta (memory_get_usage),
// and the final engine high-water mark memory_get_peak_usage(true).

$T0 = microtime(true);

function bench($name, $fn) {
    $u0 = memory_get_usage(true);
    $t0 = microtime(true);
    $r = $fn();
    $t1 = microtime(true);
    $u1 = memory_get_usage(true);
    printf("%-24s %8.3fs  net %+8.2f MiB\n", $name, $t1 - $t0, ($u1 - $u0) / 1048576);
    flush();
    return $r;
}

// Objects: instantiate + traverse
class BenchNode {
    public $a;
    public $b;
    public $c;
    public function __construct($a, $b, $c) {
        $this->a = $a; $this->b = $b; $this->c = $c;
    }
}

// Recursive CPU load: Fibonacci
function bench_fib($n) {
    if ($n < 2) { return $n; }
    return bench_fib($n - 1) + bench_fib($n - 2);
}

$WORKLOADS = array(

// 1) Array build: integer append + aggregate
'array_build' => function () {
    $a = array();
    for ($i = 0; $i < 200000; $i++) { $a[] = $i; }
    $sum = 0;
    foreach ($a as $v) { $sum += $v; }
    return count($a) + $sum;
},

// 2) Array sort: random floats through quicksort
'array_sort' => function () {
    $a = array();
    for ($i = 0; $i < 100000; $i++) { $a[] = mt_rand() / mt_getrandmax(); }
    sort($a);
    return $a[50000];
},

// 3) Associative keys: string keys, lookups, partial unset
'assoc_keys' => function () {
    $a = array();
    for ($i = 0; $i < 150000; $i++) { $a['key_' . $i] = $i; }
    $s = 0;
    for ($i = 0; $i < 150000; $i += 2) { $s += $a['key_' . $i]; }
    for ($i = 1; $i < 150000; $i += 2) { unset($a['key_' . $i]); }
    return $s + count($a);
},

// 4) String ops: repeated transforms of a ~7 KB string
'string_ops' => function () {
    $base = str_repeat('The quick brown fox jumps over the lazy dog. ', 160);
    $h = 0;
    for ($i = 0; $i < 20000; $i++) {
        $s = strtoupper($base);
        $s = strrev($s);
        $s = substr($s, 100, 4000);
        $h += strlen($s) + $i;
    }
    return $h;
},

// 5) String concatenation growth
'string_concat' => function () {
    $s = '';
    for ($i = 0; $i < 150000; $i++) { $s .= 'xy'; }
    return strlen($s);
},

// 6) Objects: instantiate + traverse
'objects' => function () {
    $nodes = array();
    for ($i = 0; $i < 80000; $i++) {
        $nodes[] = new BenchNode($i, $i * 2, 'str' . $i);
    }
    $s = 0;
    foreach ($nodes as $n) { $s += $n->a + $n->b + strlen($n->c); }
    return $s;
},

// 7) JSON encode/decode of a nested structure
'json_roundtrip' => function () {
    $data = array();
    for ($i = 0; $i < 8000; $i++) {
        $data[] = array(
            'id'     => $i,
            'name'   => 'item_' . $i,
            'value'  => mt_rand(),
            'tags'   => array('a', 'b', 'c'),
            'active' => ($i % 2 == 0),
            'score'  => $i / 7.0,
        );
    }
    $json = json_encode($data);
    $back = json_decode($json, true);
    return count($back) + strlen($json);
},

'fib_recursive' => function () {
    return bench_fib(26);
},

// 9) Allocator churn: create/destroy variable-length strings
'alloc_churn' => function () {
    $pool = str_repeat('0123456789abcdef', 64);
    $keep = array();
    $h = 0;
    for ($i = 0; $i < 40000; $i++) {
        $len = 16 + ($i % 480);
        $s = substr($pool, $i % 900, $len);
        $h += strlen($s);
        if ($i % 3 == 0) { $keep[] = $s; }
        if (count($keep) > 5000) { $keep = array(); }
    }
    return $h + count($keep);
},
);

if (isset($argv[1]) && isset($WORKLOADS[$argv[1]])) {
    // single-workload mode: clean per-workload peak in an isolated process
    bench($argv[1], $WORKLOADS[$argv[1]]);
    printf("PEAK %.2f MiB\n", memory_get_peak_usage(true) / 1048576);
    exit(0);
}

foreach ($WORKLOADS as $name => $fn) {
    bench($name, $fn);
}

$T1 = microtime(true);
printf("\nPHP %s | total wall %.3fs | engine peak usage: %.2f MiB\n",
    PHP_VERSION, $T1 - $T0, memory_get_peak_usage(true) / 1048576);
