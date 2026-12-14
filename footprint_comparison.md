# PHP Webview Extension — Footprint Comparison

Comparison of the disk and memory footprint of `examples/tray_menu.php` across the three
installed PHP versions, each with the `webview` extension loaded.

Measured on 2026-12-15 (Europe/Paris).

| Command | Version |
|---|---|
| `php56 examples/tray_menu.php` | PHP 5.6.40 (CLI, built 2026-11-21) |
| `php74 examples/tray_menu.php` | PHP 7.4.33 (CLI NTS, built 2026-11-21) |
| `php examples/tray_menu.php`   | PHP 8.5.13 (CLI NTS, built 2026-11-22) |

All three runs executed the example successfully (console logs from `index.html`
confirmed the JS↔PHP bridge worked in each).

## Disk footprint

| Component | PHP 5.6.40 (`php56`) | PHP 7.4.33 (`php74`) | PHP 8.5.13 (`php`) |
|---|---|---|---|
| CLI binary (`/usr/bin/php*`) | 3.64 MiB | 8.01 MiB | 28.77 MiB |
| `webview.so` extension | 59.3 KiB | 71.8 KiB | 71.7 KiB |
| **Total (binary + extension)** | **≈ 3.70 MiB** | **≈ 8.08 MiB** | **≈ 28.84 MiB** |

Binary paths and sizes:

- `/usr/bin/php56` — 3,818,872 bytes
- `/usr/bin/php74` — 8,396,776 bytes
- `/usr/bin/php`   — 30,167,752 bytes

Extension modules:

- `/usr/lib/php56/modules/webview.so`  — 60,720 bytes
- `/usr/lib/php74/modules/webview.so`  — 73,520 bytes
- `/usr/lib/php/modules/webview.so`    — 73,448 bytes

> Note: the extension's heavy dependency (`libwebkit2gtk-4.0`, ~100+ MiB) is a
> system library shared by all three versions, so it isn't counted per-version.

## Memory footprint

Measured while `examples/tray_menu.php` was running (steady state ~8 s after
launch). The example spawns the usual WebKit helper processes (renderer +
network), which are identical across versions — the version-attributable part
is the PHP process itself.

| Metric | PHP 5.6 | PHP 7.4 | PHP 8.5 |
|---|---|---|---|
| PHP process RSS (incl. shared libs) | 234 MiB | 236 MiB | 229 MiB |
| PHP process **private** mem (Clean+Dirty) | **63.4 MiB** | **65.6 MiB** | **61.4 MiB** |
| PHP process PSS (shared counted fractionally) | 112 MiB | 115 MiB | 110 MiB |
| WebKitWebProcess (renderer, shared cost) | ~282 MiB | ~280 MiB | ~281 MiB |
| WebKitNetworkProcess (shared cost) | ~51 MiB | ~50 MiB | ~50 MiB |
| Idle CLI baseline (no webview, `usleep` 3 s) | 54.5 MiB | 56.8 MiB | 53.9 MiB |

Private memory details from `smaps_rollup` of the PHP process:

| Version | Private_Clean | Private_Dirty | Shared_Clean | Shared_Dirty |
|---|---|---|---|---|
| PHP 5.6 | 11,892 kB | 53,012 kB | 166,660 kB | 5,628 kB |
| PHP 7.4 | 12,940 kB | 54,336 kB | 166,696 kB | 7,504 kB |
| PHP 8.5 | 9,884 kB  | 52,992 kB | 166,448 kB | 5,628 kB |

## Takeaways

- **Disk:** PHP 5.6 is by far the smallest install (~3.7 MiB), 7.4 is ~2.2×
  that, and 8.5 is ~7.8× (its binary is nearly unstripped/large at ~29 MiB).
  The `webview.so` itself is essentially identical across versions
  (~60–72 KiB).
- **Memory:** At runtime the versions are nearly indistinguishable — the
  ~570–590 MiB total process tree is dominated by WebKit's renderer/network
  processes, which are the same system libraries for all three. The PHP
  process's own private footprint is within ~4 MiB of each other
  (5.6 ≈ 63 MiB, 7.4 ≈ 66 MiB, 8.5 ≈ 61 MiB private). The ~170 MiB of
  "shared clean" in the PHP process RSS is the mapped GTK/WebKit libraries,
  not per-version overhead.
- The idle CLI baseline (~54–57 MiB RSS, mostly shared library mappings) is
  also effectively identical across versions, so webview adds ~60 MiB of
  private memory to the PHP process regardless of version.

## Measurement method

- **Disk:** `ls -la` byte sizes of the CLI binaries and `webview.so` modules.
- **Memory:** each example launched in the background on `DISPLAY=:0.0`;
  `VmRSS` / `VmHWM` sampled from `/proc/<pid>/status`, `Pss` /
  `Private_Clean` / `Private_Dirty` from `/proc/<pid>/smaps_rollup`, and
  helper-process RSS via `ps -C WebKitWebProcess,WebKitNetworkProcess`.
  Idle baselines measured with `php -r 'usleep(3000000);'`.

---

## Appendix — Why is the PHP 8.5 binary so big on disk?

`/usr/bin/php` (8.5.13) is 30.2 MB vs 8.4 MB (7.4) and 3.8 MB (5.6).
ELF section analysis (`objdump -h`) locates the difference:

| Section | PHP 8.5 | PHP 7.4 | PHP 5.6 |
|---|---|---|---|
| `.text` (machine code) | 6.48 MB | 2.61 MB | 2.48 MB |
| `.rodata` (read-only data) | **12.66 MB** | 0.37 MB | 0.35 MB |
| `.data.rel.ro` | 0.91 MB | 0.54 MB | 0.54 MB |
| `.data` | 0.81 MB | ~0.5 MB | ~0.5 MB |
| `.eh_frame` (unwind info) | 0.75 MB | 0.31 MB | 0.24 MB |

The jump is dominated by `.rodata`: 12.7 MB vs 0.37 MB (34×), accounting for
most of the +21.8 MB gap vs 7.4.

### What is inside the bloated `.rodata`

- **82% of it (10.9 MB of 12.7 MB) is pure zero padding.** Strings are stored
  in fixed **432-byte records** and the large majority of slots are empty —
  a mostly-unused preallocated table, not 12 MB of actual content. Real data
  is ~2.4 MB (~1 MB of string literals + ~1.4 MB of binary tables).
- Identifiable content includes an **embedded file-type/MIME identification
  database**: 5,476 `magic/...` entries, ~2,600 MIME-type strings
  (`application/x-bytecode.python`, ...), file-format descriptions
  ("with ID666 tag", "old timezone data", ...). Neither php74 nor php56
  contains any of these strings — in those builds fileinfo is a separate
  shared module (`fileinfo.so` is 5.7 MB in the 7.4 modules dir, 2.9 MB in
  5.6), while the 8.5 build has fileinfo compiled in with its database
  embedded in the binary.

### Secondary factors

1. **2.5× more code** (`.text` 6.5 vs 2.6 MB): PHP 8.x genuinely carries more
   engine (new opcodes/VM, JIT support code, fibers/attributes/enums
   machinery, more internal functions).
2. **Statically built-in extensions**: the 8.5 configure line shows
   `mbstring`, `pcntl`, `openssl`, `readline`, `mhash`, `fileinfo`, `dom`,
   `simplexml`, `xml`, `ctype` compiled into the binary, whereas 7.4/5.6
   ship most of those as shared `.so` files.

### Fair-comparison caveat

The older builds offload most extensions to `/usr/lib/php*/modules`:

| | binary | modules dir | total |
|---|---|---|---|
| 5.6 | 3.8 MB | ~7.3 MB | ~11.1 MB |
| 7.4 | 8.4 MB | ~10.7 MB | ~19.1 MB |
| 8.5 | 30.2 MB | ~2.9 MB | ~33.1 MB |

So even counting the shared modules, 8.5 is ~1.7× the 7.4 total — the
zero-padded embedded tables in `.rodata` and the larger engine are the real
difference, not just "code moved from .so into the binary".

### Appendix measurement method

`objdump -h` / `readelf -S` for section sizes; Python pass over the raw
`.rodata` bytes (file offset `0xc00000`, size `0xca8584`) for the NUL-byte
share (82.2%), zero-run/stride histograms (dominant string stride: 432 bytes),
and `strings`/regex counts for the `magic/...` and MIME-type entries.