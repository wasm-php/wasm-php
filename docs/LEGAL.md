# License and third-party notices

## License

SPDX-License-Identifier: GPL-3.0-or-later

This program is free software: you can redistribute it and/or modify it under the terms of the GNU General Public License as published by the Free Software Foundation, either version 3 of the License, or (at your option) any later version.

This program is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for more details.

The complete license is supplied in [LICENSE](../LICENSE). See also https://www.gnu.org/licenses/gpl-3.0.html.

When distributing binaries or generated PHP containing GPL-covered runtime code, preserve notices, include the GPL text, and provide Corresponding Source as required by GPLv3. Generated modules include copies of the runtime; assess the license of your distributed combination. No linking or output exception is granted.

## Third-party notices

| Component | Upstream licensing | Role |
|---|---|---|
| QuickJS | MIT (upstream) | Bundled `examples/QuickJS/quickjs.wasm` |
| SQLite | Public domain dedication (upstream SQLite core) | Bundled `examples/SQLite/sqlite3.wasm` |
| Emscripten | MIT and University of Illinois/NCSA licensing in upstream project; individual components may differ | Possible compiled support code in application binaries |
| WebAssembly specification | Consult upstream revision's license | External conformance corpus |
| WABT | Apache-2.0 (upstream) | External development converter |
| wasm-tools | Apache-2.0 OR MIT (upstream project) | External development converter |
| PHP | PHP License (consult installed version) | External runtime dependency |

Upstream references: [QuickJS](https://bellard.org/quickjs/), [SQLite copyright](https://sqlite.org/copyright.html), [Emscripten](https://github.com/emscripten-core/emscripten), [WebAssembly/spec](https://github.com/WebAssembly/spec), [WABT](https://github.com/WebAssembly/wabt), [wasm-tools](https://github.com/bytecodealliance/wasm-tools), [PHP](https://www.php.net/license/).

These are upstream license identifications. Verify provenance and include verbatim notices when redistributing the bundled binaries.

### Bundled binary fingerprints (SHA-256)

- QuickJS: `105c3bed22d457e43e3d1c3c1c6959fda62a8fe06f0fc8a985303c3a2be72232`
- SQLite: `2ee8f3dab694532afc8840e07703127287662d08b74e6ff50491ce63f00d5752`
