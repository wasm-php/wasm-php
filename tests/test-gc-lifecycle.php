<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
$tools=$argv[1]??'';
if(!is_executable($tools)){
	fwrite(STDERR,"Usage: php test-gc-lifecycle.php /path/to/wasm-tools\n");
	exit(2);
}
$d=sys_get_temp_dir().'/wasm-gc-life-'.bin2hex(random_bytes(8));
mkdir($d,0700);
function check(bool$ok,string$message):void{
	if(!$ok){
		throw new RuntimeException($message);
	}
}
try{
	file_put_contents("$d/test.wat",<<<'WAT'
(module
 (type $node (struct (field (mut (ref null $node)))))
 (type $arr (array (mut (ref null $node))))
 (tag $e (param (ref null $node)))
 (global $root (mut (ref null $node)) (ref.null $node))
 (func $cycle (result (ref $node)) (local $n (ref null $node))
   ref.null $node struct.new $node local.tee $n local.get $n struct.set $node 0
   local.get $n ref.as_non_null)
 (func (export "cycle") (result (ref $node)) call $cycle)
 (func (export "array") (result (ref $arr)) call $cycle i32.const 16 array.new $arr)
 (func (export "root") (result (ref $node)) (local (ref null $node))
   call $cycle local.tee 0 global.set $root local.get 0 ref.as_non_null)
 (func (export "clear") ref.null $node global.set $root)
 (func (export "exception") (result (ref null $node))
   block $caught (result (ref null $node))
     try_table (catch $e $caught) call $cycle throw $e end unreachable
   end))
WAT);
	$p="$d/test.wat";
	foreach([[$tools,'parse',$p,'-o',"$d/test.wasm"],[$tools,'validate',"$d/test.wasm"]]as$args){
		passthru(implode(' ',array_map('escapeshellarg',$args)),$status);
		check($status===0,'Reference tool failed');
	}
	(new Wasm\Compiler())->transpile_bytes(file_get_contents("$d/test.wasm"),"$d/test.php");
	$factory=require"$d/test.php";
	$m=$factory([]);
	gc_enable();
	foreach(['cycle','array','exception']as$name){
		for($batch=0;$batch<5;$batch++){
			$refs=[];
			for($i=0;$i<500;$i++){
				$v=$m->invoke($name);
				check(is_object($v),"$name result");
				$refs[]=WeakReference::create($v);
				if($name==='array'){
					$refs[]=WeakReference::create($v->elements[0]);
				}
				unset($v);
			}
			gc_collect_cycles();
			foreach($refs as$ref){
				check($ref->get()===null,"$name retained object");
			}
			unset($refs,$ref);
		}
		echo"$name: 2500 allocations released\n";
	}
	$v=$m->invoke('root');
	$ref=WeakReference::create($v);
	unset($v);
	gc_collect_cycles();
	check($ref->get()!==null,'Live global lost');
	$m->invoke('clear');
	gc_collect_cycles();
	check($ref->get()===null,'Cleared global retained');
	$ref=WeakReference::create($m);
	unset($m);
	gc_collect_cycles();
	check($ref->get()===null,'Module retained');
	echo"GlobalValue root and module reclamation passed\n";
}finally{
	foreach(glob("$d/*")as$f){
		unlink($f);
	}rmdir($d);
}
