(module
 (type $t (func (param i32) (result i32)))
 (func $id (type $t) local.get 0)
 (elem declare func $id)
 (func (export "call") (result i32) i32.const 42 ref.func $id call_ref $t)
 (func (export "tail") (result i32) i32.const 43 ref.func $id return_call_ref $t))
(assert_return (invoke "call") (i32.const 42))
(assert_return (invoke "tail") (i32.const 43))
