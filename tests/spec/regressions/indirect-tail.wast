(module
 (type $t (func (param i32) (result i32)))
 (table 2 funcref)
 (elem (i32.const 0) $f)
 (func $f (export "f") (type $t) (param i32) (result i32)
  local.get 0 i32.eqz if (result i32) i32.const 42 else local.get 0 i32.const 1 i32.sub i32.const 0 return_call_indirect (type $t) end)
 (func (export "null") (result i32) i32.const 0 i32.const 1 return_call_indirect (type $t)))
(assert_return (invoke "f" (i32.const 1000)) (i32.const 42))
(assert_trap (invoke "null") "uninitialized element")
