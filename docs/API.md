# PHP API

Requires 64-bit PHP 8.4+. Load `autoload.php` (source checkout) or `vendor/autoload.php` (Composer).

## Loading modules

### Runtime (interpreter or cache)

```php
$runtime = new \Wasm\Runtime();
$module = $runtime->load('module.wasm');
```

The constructor is:

```php
Runtime::__construct(
    ?string $cache_dir = null,
    ?RuntimeConfig $runtime_config = null,
    CompilerConfig $compiler_config = new CompilerConfig(),
)
```

- `cache_dir: null`: interpret in memory.
- `cache_dir: '/path/to/cache'`: compile on demand and cache generated PHP.

```php
$module = $runtime->load(
    string $path,
    array $imports = [],
    ?ExecutionBudget $start_budget = null,
): Module
```

Each `load()` returns a fresh module instance. The cache stores compiled PHP, not module state.

### Compile ahead of time

```php
$compiler = new \Wasm\Compiler(new \Wasm\CompilerConfig());
$compiler->transpile('input.wasm', 'build/module.php');

$factory = require 'build/module.php';
$module = $factory();
```

`Compiler::transpile(string $path, string $output): void` and `Compiler::transpile_bytes(string $bytes, string $output): void` create `runtime.php` and, when needed, `wasi.php` beside the output. They do not overwrite existing files. The generated factory signature is:

```php
function (array $imports = [], ?ExecutionBudget $start_budget = null, ?RuntimeConfig $runtime_config = null): \Wasm\Module
```

## Module

| Method | Description |
|---|---|
| `invoke(string $name, array $args = [], ?int $fuel = null, ?ExecutionBudget $budget = null): mixed` | Call an exported function with positional arguments. |
| `memory(int $index = 0): Memory` | Access linear memory. |
| `global(string $name): GlobalValue` | Access an exported global object. |
| `get_global(string $name): mixed` | Read an exported global value. |
| `set_global(string $name, mixed $value): void` | Write a mutable exported global. |
| `link_exports(): array` | Return exports for linking into another module. |
| `inspect(): array` | Return function signatures, counts, memory pages, and global names. |
| `run_wasi(Wasi $wasi, ?ExecutionBudget $budget = null): int` | Run a WASI entry point and return its exit status. |

Void results return `null`, single results return a scalar or reference value, and multiple results return an array. i64 values use 64-bit PHP integers, i32 values use integer bit patterns, and floats use PHP floats. Reentrant calls on the same module are rejected.

## Host objects and imports

Imports are grouped by module and field name:

```php
$module = $runtime->load('logic.wasm', [
    'env' => ['double' => static fn(int $n): int => $n * 2],
]);
// Link another module:
$module = $runtime->load('consumer.wasm', [
    'provider' => $provider->link_exports(),
]);
```

- `Memory(int $min, int $max, ...)`: page counts; `size()`, `maximum()`, `grow(int $pages)` (old size or `-1`), `read(int $offset, int $length)`, `write(int $offset, string $data)`. One page is 65,536 bytes.
- `GlobalValue(mixed $value, bool $mutable = true, int $type = 0x7f, ...)`: `get()` and `set($value)`. Common types: i32 `0x7f`, i64 `0x7e`, f32 `0x7d`, f64 `0x7c`.
- `Table(int $min, int $maximum = 10000, int $type = 0x70, ...)`: countable, iterable, indexed; `grow(int $n, mixed $value = null)`; cannot shrink.
- `Tag(array $params, ...)`: host exception tag.

Imported memory, tables, and globals are shared host objects, not copies.

## Configuration

Configuration classes are immutable; pass named arguments.

### Runtime limits

```php
$config = new \Wasm\RuntimeConfig(max_memory_pages: 128, fuel: 1_000_000);
$runtime = new \Wasm\Runtime(cache_dir: __DIR__.'/var/compiled', runtime_config: $config);
$module = $runtime->load('module.wasm');
```

| Option | Default | Range | Description |
|---|---:|---:|---|
| `max_memory_pages` | 512 | 0-1024 | Memory quota per instance; 1 page = 64 KiB. |
| `max_table_elements` | 10000 | 0+ | Aggregate table element quota per instance. |
| `max_call_depth` | 256 | 1+ | Maximum nested call depth. |
| `fuel` | 100000000 | 0+ | Maximum fuel per invocation, including WASI. |
| `start_fuel` | 10000000 | 0+ | Fuel available during module start/initialization. |

Imported memory and table maxima count toward instance quotas. Runtime settings are per instance and are not PHP heap or process-wide limits. Runtime settings do not affect the cache key. Pass `runtime_config:` to `Runtime` or a generated factory.

### Compiler limits

```php
$compiler_config = new \Wasm\CompilerConfig(max_input_bytes: 2 * 1024 * 1024);

$compiler = new \Wasm\Compiler(compiler_config: $compiler_config);
$compiler->transpile('module.wasm', 'build/module.php');

$runtime = new \Wasm\Runtime(
    cache_dir: __DIR__.'/var/compiled',
    compiler_config: $compiler_config,
);
```

| Option | Default | Range |
|---|---:|---:|
| `max_input_bytes` | 1048576 | 1-16777215 |
| `max_decoded_instructions` | 1000000 | 1+ |
| `max_structural_work` | 10000000 | 1+ |
| `max_block_depth` | 1024 | 0-1024 |
| `max_function_locals` | 10000 | 0+ |
| `max_module_locals` | 100000 | 0+ |
| `max_output_bytes` | 134217728 | 1+ |
| `max_vector_length` | 10000 | 1-1000000 |

`max_output_bytes` is checked after generation and does not cap peak compiler memory. Compiler settings affect cache identity.

CLI limits:

```sh
php bin/wasm2php module.wasm -o build/module.php --max-input-bytes=2097152
```

Run `php bin/wasm2php --help` for all options.

### Execution budgets

```php
$budget = new \Wasm\ExecutionBudget(
    fuel: 100_000,
    timeout_ms: 500,
    max_host_calls: 100,
    max_call_depth: 64,
);

$module->invoke('work', [], budget: $budget);
```

`ExecutionBudget` is single-use and supports `cancel()` and `host_calls()`. Limits are cooperative and cannot interrupt a blocking host callback.

## Errors

Catch `Wasm\Exception` for WASM traps, validation failures, and resource limits. Subclasses include `TrapException`, `ValidationException`, `DecodeException`, `LinkingException`, `ResourceLimitException`, and others. Errors expose `wasm_binary_offset()`, `wasm_instruction()`, and `wasm_stack_trace()` when available. PHP I/O and argument errors may throw standard exceptions.

## WASI

```php
$wasi = new \Wasm\Wasi(
    args: ['app', 'arg'],
    env: ['MODE' => 'report'],
    stdin: 'input',
    output_limit: 1048576,
);
$wasi->mount_files([], true);

$module = $factory($wasi->imports());
$status = $module->run_wasi($wasi);

echo $wasi->get_stdout();
```

`Wasi` provides `imports()`, `mount_files(array $files, bool $writable = false)`, `mount_host_files(array $paths, bool $writable = false)`, `files()`, `export_host_file(string $name, string $destination)`, `get_stdout()`, and `get_stderr()`. Mount only explicitly authorized files; WASI is not a general OS sandbox.

## Security

Limits reduce resource-exhaustion risk but are not an OS sandbox. Use a separate least-privilege process or container, PHP memory limits, and bounded host imports for untrusted modules. See [Installation and deployment](DEPLOYMENT.md).
