# PHP Engine Benchmark — Pure PHP Load (5.6 vs 7.4 vs 8.5)

CPU/allocation-heavy benchmark measuring the PHP **engines themselves**,
without the GTK/WebKit host of the webview examples. Companion to
`footprint_comparison.md` (which measured the webview host footprint under
equivalent extension coverage).

Measured 2026-12-15 on Artix Linux. Script: `engine_bench.php`
(PHP 5.6/7.4/8.5-compatible syntax; single-workload mode:
`php74 engine_bench.php <workload>`).

## Method

- **Config:** fair comparison (variant B of `footprint_comparison.md`):
  `-c empty.ini` + controlled `PHP_INI_SCAN_DIR` with only the extensions
  present in all three `php -m` lists (43–46 loaded each), **no Xdebug**.
- **Isolation:** each workload ran in its own process, so every workload
  gets a clean `memory_get_peak_usage(true)` high-water mark; a full-run
  pass (all workloads in one process) gives the cumulative peak and total
  wall time.
- **Metrics:** `memory_get_peak_usage(true)` (real, incl. allocator
  overhead) and wall time via `microtime(true)`. Single runs.
- **Engine startup baseline peak:** 5.6 = 0.25 MiB, 7.4 = 2.00 MiB,
  8.5 = 2.00 MiB (included in the per-workload peaks below).

## Results

| Workload | 5.6 peak / time | 7.4 peak / time | 8.5 peak / time |
|---|---|---|---|
| array_build (200k appends) | 28.5 MiB / 24 ms | 14.0 / 8 ms | **6.0 / 3 ms** |
| array_sort (100k floats) | 15.5 / 36 ms | **6.0** / 17 ms | 9.0 / 14 ms |
| assoc_keys (150k str keys) | 24.3 / 38 ms | 21.0 / 19 ms | 21.0 / **16 ms** |
| string_ops (20k × 7 KB) | **0.5** / 56 ms | 2.0 / 52 ms | 2.0 / **22 ms** |
| string_concat (150k) | **1.0** / 3 ms | 2.0 / 1 ms | 2.0 / 1 ms |
| objects (80k instances) | 40.3 / 40 ms | 18.0 / 13 ms | **16.0 / 11 ms** |
| json_roundtrip (8k records) | 30.8 / 28 ms | 14.0 / 13 ms | **12.0 / 11 ms** |
| fib_recursive (depth 26) | **0.5** / 14 ms | 2.0 / 4 ms | 2.0 / **3 ms** |
| alloc_churn (40k create/destroy) | 2.3 / 11 ms | 4.0 / 2 ms | 4.0 / **1 ms** |
| **Full-run cumulative peak** | 40.75 MiB | 28.00 MiB | **26.00 MiB** |
| **Full-run wall time** | 0.233 s | 0.115 s | **0.085 s** |

Workload-attributable peaks (peak minus startup baseline) for the heavy
three: `array_build` 28.25 (5.6) / 12.0 (7.4) / 4.0 (8.5) MiB;
`objects` 40.0 / 16.0 / 14.0 MiB; `json_roundtrip` 30.5 / 12.0 / 10.0 MiB.

## Findings

1. **Engine memory efficiency: 8.5 > 7.4 ≫ 5.6.** 5.6 is 2.5–7× heavier
   than 8.5 on array/object/JSON workloads — the pre-7.x hash-table/zval/
   allocator implementations. Between the modern two, 8.5 wins `array_build`
   (4 vs 12 MiB attributable), `objects` (14 vs 16) and `json_roundtrip`
   (10 vs 12); 7.4 wins `array_sort` (4 vs 7); string and assoc workloads
   are tied.
2. **CPU speed: 8.5 fastest, 7.4 middle, 5.6 slowest** — 3–8× per workload
   (e.g. `array_build` 3 ms vs 24 ms; `fib_recursive` 3 ms vs 14 ms).
3. **Reconciliation with the webview host results:** variant B of
   `footprint_comparison.md` showed 8.5 heaviest at *runtime* (~60.6 vs
   ~56.8 MiB private for 7.4) — but that measured the idle GUI-host
   baseline (GTK/WebKit mappings + 8.5's three extra non-removable
   built-ins: `lexbor`, `random`, `uri`). Under pure engine load, **8.5 is
   the most memory-efficient and the fastest engine**. The two metrics
   answer different questions: host footprint vs engine efficiency.

## Caveats

- Single runs; synthetic workloads; ~ms timer granularity.
- Peaks are allocator-quantized (hence the stepped values like 6.00,
  14.01, 21.00 MiB).
- `mt_rand()` in 8.2+ is served by the new `random` extension (same
  Mersenne Twister behavior kept for BC), a minor fairness note for
  `array_sort`/`json_roundtrip`.