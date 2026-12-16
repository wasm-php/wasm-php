# Examples

Run these from the repository root using 64-bit PHP 8.4+. Use trusted WASM and private build directories. Compiled commands refuse to overwrite existing output; use a fresh directory when recompiling.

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

Adapter for the bundled `examples/QuickJS/quickjs.wasm` Emscripten build. Its classes live in the `QuickJS` namespace and are not part of the core `Wasm` API.

```sh
mkdir -m 700 build-quickjs
php bin/wasm2php examples/QuickJS/quickjs.wasm -o build-quickjs/module.php
```

```php
<?php
$factory = require __DIR__.'/build-quickjs/module.php';
require __DIR__.'/examples/QuickJS/autoload.php';

$module = \QuickJS\QuickJSEmscripten::instantiate($factory);
$js = new \QuickJS\QuickJS($module);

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

Load trusted generated PHP before requiring `examples/QuickJS/autoload.php`. Values are JSON-compatible. Expose only trusted, bounded PHP callbacks.

`set_module_loader($loader, $normalizer)` sets a custom module loader and optional name normalizer. The normalizer receives `(string $importer, string $specifier)` and returns a canonical module name (maximum 255 bytes). Registered modules and loaders must not reentrantly evaluate JavaScript.

## 3. SQLite

In-memory adapter for the bundled `examples/SQLite/sqlite3.wasm` build. Its classes live in the `SQLite` namespace and are not part of the core `Wasm` API.

```sh
mkdir -m 700 build-sqlite
php bin/wasm2php examples/SQLite/sqlite3.wasm -o build-sqlite/module.php
```

```php
<?php
$factory = require __DIR__.'/build-sqlite/module.php';
require __DIR__.'/examples/SQLite/autoload.php';

$module = \SQLite\SqliteEmscripten::instantiate($factory);
$db = new \SQLite\Sqlite($module);

try {
    $db->query('CREATE TABLE orders(id INTEGER PRIMARY KEY, total INTEGER)');
    $db->transaction(function () use ($db) {
        $db->query_params('INSERT INTO orders VALUES (?, ?)', [1, 60]);
        $db->query_params('INSERT INTO orders VALUES (?, ?)', [2, 40]);
    });

    $rows = $db->query_params('SELECT total FROM orders WHERE id = ?', [1]);
    echo $rows[0][0], PHP_EOL; // 60

    $db->save_snapshot(__DIR__.'/orders.snapshot');
} finally {
    $db->close();
}
```

Load trusted generated PHP before requiring `examples/SQLite/autoload.php`. Use bound parameters for data and explicit row limits. Snapshots contain application data; restrict file permissions.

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
