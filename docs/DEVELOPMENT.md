# Development

Use 64-bit PHP 8.4+. Run commands from the repository root.

## Contributing

- Keep changes focused and add regression tests.
- Preserve strict assertions and document public API or runtime ABI changes.
- Keep application examples outside the core `Wasm` namespace.
- Do not edit generated PHP or commit caches, temporary files, or test logs.
- Preserve third-party notices and keep contributions compatible with the project license.
- Report security issues privately as described in [Installation and deployment](DEPLOYMENT.md#security).

## Testing

Install development dependencies before testing:

```sh
composer install
```

The QuickJS and SQLite adapters are installed from Packagist as dev dependencies for integration tests and benchmarks.

Run the local suite before and after changes:

```sh
php bin/test
```

This runs PHP syntax checks, compiler and runtime regression tests, interpreter tests, and QuickJS and SQLite package integration tests. It requires no external WebAssembly tools.

Composer package checks:

```sh
composer validate --strict
composer test:package
```

### Upstream conformance (optional)

Install the [WebAssembly spec](https://github.com/WebAssembly/spec) corpus, WABT, and `wasm-tools`. Then run:

```sh
export WASM_SPEC_WASM_TOOLS=/path/to/wasm-tools
export WASM_SPEC_WAT2WASM=/path/to/wat2wasm
export WASM_SPEC_WAST2JSON=/path/to/wast2json

php bin/spec-env /path/to/spec/test/core
php bin/spec /path/to/spec/test/core --backend=both
```

For bounded runs:

```sh
php bin/spec-batch /path/to/spec/test/core logs/spec-results 50 --backend=both
```

Success requires exit code 0 and no failed, skipped, or conversion/runner failures. Record the corpus revision and tool versions.

### Differential tests (optional)

Install Wasmtime and `wasm-tools` separately. These are development tools, not runtime dependencies.

```sh
php tests/test-differential-fuzz.php /path/to/wasm-tools 10000
php tests/test-semantic-differential.php /path/to/wasmtime /path/to/wasm-tools
php tests/test-trap-differential.php /path/to/wasmtime /path/to/wasm-tools
php tests/test-advanced-differential.php /path/to/wasmtime /path/to/wasm-tools
php tests/test-memory-snapshot-differential.php /path/to/wasmtime /path/to/wasm-tools
php tests/test-control-differential.php /path/to/wasmtime /path/to/wasm-tools
php tests/test-tail-call-differential.php /path/to/wasmtime /path/to/wasm-tools
php tests/test-random-program-differential.php /path/to/wasmtime /path/to/wasm-tools 100 50050 0
```

Additional suites live in `tests/test-*-differential.php`. With Node.js installed, `php tests/test-reference-v8-conversions.php` compares scalar conversions against V8.

### Benchmarks (optional)

```sh
php bin/benchmark cache
php bin/benchmark lookup
php bin/benchmark backends 10000
```

Interpret results relative to a fixed PHP configuration (version, `memory_limit`, OPcache/JIT). Store generated logs under `logs/` using a new filename or directory for each run; do not commit caches or temporary fixtures.

## Releasing

1. Run the local suite and package checks:

   ```sh
   php bin/test
   composer validate --strict
   composer test:package
   ```

2. Update this changelog and relevant documentation.
3. Build an archive containing source, tests, current documentation, examples, and required license notices. Exclude `.git`, caches, temporary files, and old logs.
4. Extract the archive into a fresh directory and run the installation smoke test and `php bin/test`.
5. Verify the archive checksum and publish only after all checks pass.

## Changelog

### 0.2.0-rc1

- On-demand AOT compilation to PHP with a private artifact cache.
- Built-in in-memory interpreter as the default `Runtime` mode.
- PHP API for modules, host imports, memories, tables, globals, and execution budgets.
- WASI Preview 1 support.
- QuickJS and SQLite adapters distributed as separate Composer packages.
- Concise installation, API, usage, and configuration documentation.
