# Examples

Run these from the repository root using 64-bit PHP 8.4+. Use trusted WASM and private build directories. Compiled commands refuse to overwrite existing output; use a fresh directory when recompiling.

For repository development, install the Composer dependencies first:

```sh
composer install
```

The repository also includes runnable use cases in `examples/quickjs.php` and `examples/sqlite.php`.

## 1. Host import

Create `logic.wat`:

```wat
(module
  (import "env" "double" (func $double (param i32) (result i32)))
  (func (export "price") (param i32) (result i32)
    local.get 0
    call $double))
```

Convert it:

```sh
wat2wasm logic.wat -o logic.wasm
```

Run with PHP:

```php
<?php
require __DIR__.'/autoload.php';

$runtime = new \Wasm\Runtime(
    cache_dir: __DIR__.'/private-cache',
    runtime_config: new \Wasm\RuntimeConfig(fuel: 1_000_000),
);

$module = $runtime->load(__DIR__.'/logic.wasm', [
    'env' => ['double' => static fn(int $n): int => $n * 2],
]);

echo $module->invoke('price', [21]), PHP_EOL; // 42
```

## 2. QuickJS

Install the separate [`wasm-php/quickjs`](https://github.com/wasm-php/quickjs) package:

```sh
composer require wasm-php/quickjs
```

```php
<?php
require __DIR__.'/vendor/autoload.php';

$js = \QuickJS\QuickJS::create();

try {
    $js->set_memory_limit(8 * 1024 * 1024);
    $js->set('order', ['quantity' => 3, 'unitPrice' => 20]);
    $js->register_function('multiply', static fn($a, $b) => $a * $b);

    echo $js->eval('multiply(order.quantity, order.unitPrice)'), PHP_EOL; // 60
    echo $js->eval_await('Promise.resolve(42)'), PHP_EOL; // 42
} finally {
    $js->close();
}
```

For AOT compilation, pass a runtime with a private cache directory:

```php
$js = \QuickJS\QuickJS::create(
    engine: new \Wasm\Runtime(cache_dir: __DIR__.'/private-cache'),
);
```

QuickJS values are JSON-compatible. Expose only trusted, bounded PHP callbacks. See the package README for module loading, promises, limits, and precompiled factories.

## 3. SQLite

Install the separate [`wasm-php/sqlite`](https://github.com/wasm-php/sqlite) package:

```sh
composer require wasm-php/sqlite
```

```php
<?php
require __DIR__.'/vendor/autoload.php';

$engine = \SQLite\Sqlite::create();
$db = $engine->open();

try {
    $db->exec('CREATE TABLE orders(id INTEGER PRIMARY KEY, total INTEGER)');
    $db->transaction(function ($db) {
        $db->exec('INSERT INTO orders VALUES (?, ?)', [1, 60]);
        $db->exec('INSERT INTO orders VALUES (?, ?)', [2, 40]);
    });

    $rows = $db->query('SELECT total FROM orders WHERE id = ?', [1]);
    echo $rows[0]['total'], PHP_EOL; // 60
} finally {
    $db->close();
}
```

Use bound parameters for data and explicit row limits. `open($path)` loads a snapshot file when it exists, and `save()` writes the in-memory database snapshot back to disk. Snapshots contain application data; restrict file permissions. See the package README for runtime selection, transactions, blobs, and multiple connections.

## 4. WASI

For a WASI Preview 1 binary exporting `_start`, compile to a fresh directory:

```sh
mkdir -m 700 build-wasi
php bin/wasm2php app.wasm -o build-wasi/module.php
```

Run it:

```php
<?php
$factory = require __DIR__.'/build-wasi/module.php';

$wasi = new \Wasm\Wasi(['app', 'arg'], ['MODE' => 'report'], 'input');
$wasi->mount_files([], true);

$module = $factory($wasi->imports());
$status = $module->run_wasi($wasi);

echo $wasi->get_stdout();
fwrite(STDERR, $wasi->get_stderr());
exit($status);
```

Grant filesystem access only when necessary.

## Notes

- Catch exceptions at your application boundary and log diagnostics privately.
- Apply resource limits and OS isolation for untrusted workloads.
- See [PHP API](API.md) and [Installation and deployment](DEPLOYMENT.md) for details.
