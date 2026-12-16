# Installation and deployment

## Requirements

- 64-bit PHP 8.4 or newer.
- A writable private directory for compiled cache artifacts.
- A filesystem supporting hard links, atomic rename, and file locking.
- WABT or `wasm-tools` only for converting `.wat` text or running upstream conformance tests.

Check your PHP version and integer size:

```sh
php -v
php -r 'echo PHP_INT_SIZE, PHP_EOL;' # must print 8
```

## Installation

With Composer:

```sh
composer require wasm-php/wasm-php
```

Require `vendor/autoload.php` in your application.

From a source checkout:

```sh
git clone https://github.com/wasm-php/wasm-php.git
cd wasm-php
```

Require `autoload.php` directly. No build or `composer install` step is needed.

```php
<?php
require __DIR__.'/autoload.php';

$runtime = new \Wasm\Runtime();
$module = $runtime->load(__DIR__.'/add.wasm');
echo $module->invoke('add', [10, 20]), PHP_EOL;
```

Verify the CLI:

```sh
php bin/wasm2php --help
```

## Caching

When `Runtime` is constructed with `cache_dir`, modules are compiled on demand and cached as PHP files.

```php
$runtime = new \Wasm\Runtime(cache_dir: '/var/lib/myapp/wasm-cache');
$module = $runtime->load('/srv/myapp/modules/logic.wasm');
```

- Use a trusted, writable directory outside the web root. Only trusted users should have write access to the cache or its parent directories; cached PHP is executable code. Symlink cache directories are rejected.
- Cache artifacts are created with mode `0600`.
- The cache key includes the canonical source path, PHP version, integer size, and compiler configuration. Runtime configuration is not part of the key.
- Cache hits compare the source modification time and load the artifact directly. Cache misses compile under a per-artifact lock and publish atomically.
- The cache stores compiled code, not module state. Each `load()` returns a fresh module instance.
- There is no automatic eviction, TTL, statistics API, or online purge API.

## Deployment and upgrades

- Generated PHP and cache artifacts are trusted executable code. Keep them outside the web root.
- Deploy `runtime.php` (and `wasi.php`, if present) beside compiled modules.
- Use a fresh cache/output directory when upgrading, and restart workers.
- Run PHP-FPM workers as the owner of the cache directory and verify the worker PHP configuration.

To upgrade:

1. Drain or stop all workers using the cache.
2. Provision a new empty private cache directory owned by the worker account. For explicit compilation, use a new output directory too.
3. Deploy the matching compiler/runtime sources and restart workers.
4. Warm representative modules and verify application results.
5. Remove the old cache directory once no process uses it.

Never delete a cache path derived from user input. Keep original WASM files separately for rollback. Same-second file changes, backdated timestamps, or preserved timestamps can leave stale artifacts; publish updated WASM atomically or rotate the cache directory.

## Troubleshooting

| Symptom | Action |
|---|---|
| Cache directory must be writable | Fix ownership/permissions; check for symlinks and writable parents. |
| Incompatible or modified shared runtime | Use a fresh output/cache directory and restart workers. |
| Old code still runs | Check source modification time, canonical path, and OPcache; rotate the cache. |
| Input changed during compilation | Retry after the source file is atomically deployed. |
| Disk full or publication failure | Drain workers, free space, and verify filesystem support for atomic rename and hard links. |

## Compatibility and limitations

| Area | Support |
|---|---|
| PHP | 64-bit PHP 8.4+ |
| WebAssembly | Core binary execution including numeric operations, SIMD, references, GC, exceptions, tables, memory, indirect calls, and tail calls. Test your specific module before deploying. |
| WASI | Implemented WASI Preview 1 adapter; not full OS emulation or Preview 2. |
| Adapters | QuickJS and SQLite are separate Composer packages targeting their bundled WASM binaries. |
| Platforms | PHP on filesystems supporting hard links, atomic rename, and file locking. Other platforms and PHP-FPM require verification in your environment. |
| Generated PHP | Must match the shared runtime ABI. Recompile after upgrading. |

Known limitations:

- The compiler accepts binary `.wasm` only; converting `.wat` requires external tools such as WABT or `wasm-tools`.
- Default input limit is 1 MiB. Compilation and runtime limits are configurable, and generated output limits do not bound peak PHP memory.
- Runtime quotas apply per instance. Cooperative fuel and timeouts cannot preempt arbitrary blocking host callbacks.
- Cache freshness uses file timestamps, not content hashing.
- Generated modules and shared runtime files (`runtime.php`, `wasi.php`) must be deployed together. Incompatible runtime ABIs cannot coexist in one process.
- Reentrant invocation on the same module instance is denied. Imported host objects may share mutable state.
- WASI covers supported Preview 1 functionality. Application adapters are limited to their bundled binaries and documented APIs.
- SQLite snapshots are application data, not a concurrent persistence service.
- There are no built-in profiling hooks. Performance depends on module shape, PHP version, OPcache/JIT settings, and host I/O.

## Security

WebAssembly validation and runtime limits reduce risk, but they are not a hardened sandbox.

- Treat generated PHP, shared runtime files, and cache directories as trusted executable code.
- Keep caches outside the web root and writable only by trusted users.
- For untrusted modules, use a separate least-privilege process or container with memory, CPU, filesystem, and network restrictions.
- Restrict host imports to explicitly authorized operations and bound their inputs, outputs, and blocking time.
- Never expose a general PHP evaluation callback or mount sensitive host files into WASI.
- Avoid returning raw diagnostics or host paths to clients. Discard failed instances when state is uncertain.

Report vulnerabilities privately through the project's private maintainer channel; do not open a public issue containing exploit details. Include the affected version, environment, minimal reproducer, impact, and any suggested mitigation.

## Support

Before reporting a problem, check this guide and the [PHP API](API.md). Include the source version, PHP version and integer size, operating system, a minimal WASM/WAT reproducer, host imports, configuration, and expected versus actual behavior. Remove credentials and private data. Support is best-effort.
