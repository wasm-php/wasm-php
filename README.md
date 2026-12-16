<p align="center">
  <img src="res/logo-dark.svg" alt="wasm-php" width="520">
</p>

# Wasm PHP

Run WebAssembly in PHP without a native extension or external WASM engine. Load `.wasm` modules directly with the built-in interpreter, or compile them ahead of time to plain PHP.

## Requirements

- 64-bit PHP 8.4 or newer.
- Composer (recommended) or a source checkout.
- WABT (`wat2wasm`) or `wasm-tools` only if you need to convert `.wat` text to `.wasm`.

## Getting Started

### Installation

With Composer:

```sh
composer require wasm-php/wasm-php
```

Or clone the repository and use `autoload.php` directly:

```sh
git clone https://github.com/wasm-php/wasm-php.git
cd wasm-php
```

### PHP Example

Create `add.wat`:

```wat
(module
  (func (export "add") (param i32 i32) (result i32)
    local.get 0
    local.get 1
    i32.add))
```

Convert it to `add.wasm` (skip this step if you already have a `.wasm` file):

```sh
wat2wasm add.wat -o add.wasm
```

Create `run.php`:

```php
<?php
require __DIR__.'/vendor/autoload.php'; // use autoload.php in a source checkout

$runtime = new \Wasm\Runtime();
$module = $runtime->load(__DIR__.'/add.wasm');

echo $module->invoke('add', [10, 20]), PHP_EOL; // 30
```

Run it:

```sh
php run.php
```

## Usage

### Interpret or cache modules

`new \Wasm\Runtime()` interprets modules in memory. Pass a trusted, private cache directory to compile on first load and reuse the generated PHP:

```php
<?php
require __DIR__.'/vendor/autoload.php';

$runtime = new \Wasm\Runtime(cache_dir: __DIR__.'/var/wasm-cache');
$module = $runtime->load(__DIR__.'/add.wasm');

echo $module->invoke('add', [10, 20]), PHP_EOL; // 30
```

Keep the cache outside the web root. Each `load()` returns a fresh module instance.

### Compile ahead of time

Compile a module with the CLI:

```sh
mkdir build
php vendor/bin/wasm2php add.wasm -o build/add.php
```

In a source checkout, use `php bin/wasm2php` instead. Then load the compiled factory:

```php
<?php
$factory = require __DIR__.'/build/add.php';
$module = $factory();

echo $module->invoke('add', [10, 20]), PHP_EOL; // 30
```

Keep the generated `runtime.php` (and `wasi.php`, if present) beside the compiled module. Use a fresh output directory when recompiling.

### Host imports

Import host functions, memories, tables, globals, or other modules by passing them at load time:

```php
<?php
require __DIR__.'/vendor/autoload.php';

$runtime = new \Wasm\Runtime();
$module = $runtime->load(__DIR__.'/logic.wasm', [
    'env' => [
        'double' => static fn(int $n): int => $n * 2,
    ],
]);

echo $module->invoke('price', [21]), PHP_EOL; // 42
```

### Resource limits

```php
$runtime = new \Wasm\Runtime(
    cache_dir: __DIR__.'/var/wasm-cache',
    runtime_config: new \Wasm\RuntimeConfig(fuel: 1_000_000),
);
```

Limits are per instance and are not an OS sandbox. See [configuration](docs/API.md#configuration) and [installation and deployment](docs/DEPLOYMENT.md).

### Ecosystem packages

QuickJS and SQLite adapters are maintained as separate Composer packages:

- `wasm-php/quickjs`: JavaScript runtime
- `wasm-php/sqlite`: in-memory SQLite adapter

```sh
composer require wasm-php/quickjs
composer require wasm-php/sqlite
```

Runnable use cases are available in `examples/quickjs.php` and `examples/sqlite.php` after `composer install`. See [Examples](docs/EXAMPLES.md) for complete PHP snippets.

## Documentation

- [PHP API and configuration](docs/API.md)
- [Examples](docs/EXAMPLES.md)
- [Installation, deployment, and security](docs/DEPLOYMENT.md)
- [Development and testing](docs/DEVELOPMENT.md)
- [License and third-party notices](docs/LEGAL.md)

## License

GPL-3.0-or-later. See [License and third-party notices](docs/LEGAL.md) and [LICENSE](LICENSE).
