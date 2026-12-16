(module
 (type $t (func (result i32)))
 (func $f (type $t) i32.const 42)
 (elem declare func $f)
 (func $id (param (ref null $t)) (result (ref null $t)) local.get 0)
 (func (export "call") (result i32) ref.func $f call $id call_ref $t)
 (func (export "null") (result i32) ref.null $t call $id ref.is_null))
(assert_return (invoke "call") (i32.const 42))
(assert_return (invoke "null") (i32.const 1))
