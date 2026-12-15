# PHP Webview Extension — Footprint Comparison

Disk and memory footprint of `examples/tray_menu.php` across the three
installed PHP versions, each with the `webview` extension loaded.
Measured 2026-12-15 on Artix Linux (XFCE, `DISPLAY=:0.0`); all three runs
executed the example successfully.

| Command | Version |
|---|---|
| `php56 examples/tray_menu.php` | PHP 5.6.40 |
| `php74 examples/tray_menu.php` | PHP 7.4.33 |
| `php examples/tray_menu.php`   | PHP 8.5.13 |

**Method — fair comparison (equivalent extension coverage).** The numbers
below come from variant B: each version ran with `-c empty.ini` plus a
controlled `PHP_INI_SCAN_DIR` containing only the extensions present in all
three `php -m` lists (43–46 loaded each), and with **no Xdebug** (it was
only ever in 7.4's default config). Residual differences are non-removable
built-ins only: 5.6 keeps `ereg`+`mhash`, 8.5 keeps `lexbor`+`random`+`uri`,
7.4 keeps nothing extra. Default-config runs (differing extension counts,
Xdebug on 7.4) are *not* used — they confound the comparison.

## Results at a glance

- **Runtime memory: PHP 7.4 wins, by a little** — lowest private memory
  (~56.8 MiB, and the most stable across runs).
- **Disk: PHP 5.6 wins** — smallest binary by far (~3.7 MiB vs 8.1 vs 28.8).
- **PHP 8.5 is the heaviest on both axes** — largest binary, highest memory.

## Disk footprint

| | PHP 5.6 | PHP 7.4 | PHP 8.5 |
|---|---|---|---|
| CLI binary (`/usr/bin/php*`) | 3.64 MiB | 8.01 MiB | 28.77 MiB |
| `webview.so` extension | 59.3 KiB | 71.8 KiB | 71.7 KiB |
| **Total (binary + extension)** | **≈ 3.70 MiB** | **≈ 8.08 MiB** | **≈ 28.84 MiB** |

Fairness note: the older builds offload most extensions to shared modules
(`/usr/lib/php*/modules`: ~7.3 MB for 5.6, ~10.7 MB for 7.4, ~2.9 MB for
8.5). Even counting those, the totals are ~11.1 / ~19.1 / ~33.1 MB — 8.5 is
still ~1.7× the 7.4 total. The extension's heavy dependency
(`libwebkit2gtk`, ~100+ MB) is a shared system library, not counted.

## Memory footprint (fair comparison, 2 runs per version)

"Private" = `Private_Clean`+`Private_Dirty` of the PHP process
(`smaps_rollup`) — the memory genuinely attributable to PHP + its extension
set, excluding shared GTK/WebKit library pages. Run-to-run variance is
~±2 MiB.

| | PHP 5.6 | PHP 7.4 | PHP 8.5 |
|---|---|---|---|
| Extensions loaded | 45 (+`ereg`, `mhash` built-in) | 43 | 46 (+`lexbor`, `random`, `uri` built-in) |
| Idle CLI baseline RSS | **48.7 MiB** | 50.5 MiB | 51.9 MiB |
| Webview-run private mem | 58.1 MiB | **56.8 MiB** | 60.6 MiB |
| Webview-run private mem, per run | 56.9 / 59.2 | 56.7 / 56.8 | 61.4 / 59.8 |

Context: the full process tree while running is ~570–590 MiB on every
version — dominated by WebKit's renderer/network helper processes, which are
the same system libraries for all three. The version-attributable part is
the PHP process itself, shown above.

## Conclusion

- **Runtime memory: 7.4 wins by a little.** Lowest private footprint
  (56.8 MiB mean, very stable: 56.7/56.8), ~1.3 MiB (~2%) under 5.6 and
  ~3.8 MiB (~7%) under 8.5. 5.6 is a close second on runtime (58.1 MiB mean,
  noisier: 56.9/59.2) but has the *lowest idle baseline* (48.7 MiB).
- **PHP 8.5 is consistently the heaviest in memory** (+3.8 MiB private vs
  7.4, highest idle baseline). Causes: its three non-removable built-ins
  (`lexbor` HTML parser, `random`, `uri`) plus the larger 8.x engine
  baseline — not Xdebug, not extra extensions.
- **Disk: 5.6 is smallest** (3.7 MiB), 7.4 is ~2.2× that, 8.5 is ~7.8×.
  The `webview.so` itself is nearly identical across versions (59–72 KiB).
- **Net:** no version dominates. 7.4 offers the best runtime-memory balance,
  5.6 the smallest disk/idle footprint, 8.5 the largest everywhere.

### Why the PHP 8.5 binary is so big on disk (condensed)

ELF section analysis (`objdump -h`):

- `.rodata`: **12.7 MB vs 0.37 MB** (7.4) — the dominant difference. 82% of
  it is zero padding inside fixed 432-byte records (a mostly-empty
  preallocated table). Real content ~2.4 MB, including an embedded
  file-type/MIME database (5,476 `magic/...` entries) that the older builds
  keep in separate `fileinfo.so` modules instead.
- `.text`: 6.5 MB vs 2.6 MB — larger 8.x engine (new opcodes/VM, JIT
  support, fibers/attributes/enums) plus statically built-in extensions
  (`mbstring`, `pcntl`, `openssl`, `readline`, `fileinfo`, `dom`,
  `simplexml`, `xml`, `ctype`, the lexbor parser, ...).
- All three binaries are stripped; the difference is real code/data, not
  debug symbols.

## Measurement method (summary)

- **Disk:** byte sizes of binaries and `webview.so`; section sizes via
  `objdump -h` / `readelf -S`; raw `.rodata` analysis (offset `0xc00000`,
  size `0xca8584`) for the padding/stride/entity findings.
- **Memory:** each example launched in the background; at ~8 s steady state
  sampled `VmRSS` from `/proc/<pid>/status` and `Rss`/`Pss`/
  `Private_Clean`/`Private_Dirty` from `/proc/<pid>/smaps_rollup`; two runs
  per version. Idle baselines: `php -r 'usleep(3000000);'`. Helper-process
  RSS via `ps -C WebKitWebProcess,WebKitNetworkProcess`.

