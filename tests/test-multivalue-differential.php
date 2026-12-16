<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\Compiler;
$engine=$argv[1]??'';
$tools=$argv[2]??'';
if(!is_executable($engine)||!is_executable($tools)){
	fwrite(STDERR,"Usage: php test-multivalue-differential.php /path/wasmtime /path/wasm-tools\n");
	exit(2);
}
function runCommand(array$args):string{
	$p=proc_open($args,[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','w']],$pipes);
	if(!is_resource($p)){
		throw new RuntimeException('Cannot start process');
	}
	$out=stream_get_contents($pipes[1]);
	fclose($pipes[1]);
	if(proc_close($p)!==0){
		throw new RuntimeException('Command failed: '.implode(' ',$args));
	}
	return trim($out);
}
$cases=[];
mt_srand(43043);
for($i=0;$i<40;$i++){
	$x=mt_rand(-1000,1000);
	$k=mt_rand(0,5);
	$n=mt_rand(1,20);
	$y=9007199254740993+$x;
	$pair="i32.const $x i64.const $y";
	$cases["mixed-$i"]="(func (export \"run\") (result i32 i64 f32 f64) $pair f32.const 1.25 f64.const -2.5)";
	$cases["block-$i"]="(func (export \"run\") (result i32 i64) $pair block (param i32 i64) (result i32 i64) br 0 end)";
	$cases["loop-$i"]="(func (export \"run\") (result i32 i64) (local $"."n i32) i32.const $n local.set $"."n $pair loop (param i32 i64) (result i32 i64) i64.const 3 i64.add local.get $"."n i32.const 1 i32.sub local.tee $"."n br_if 0 end)";
	$cases["if-$i"]="(func (export \"run\") (result i32 i64) i32.const ".($k%2)." if (result i32 i64) $pair else i32.const -7 i64.const 9 end)";
	$cases["table-$i"]="(func (export \"run\") (result i32 i64) block (result i32 i64) block (result i32 i64) $pair i32.const $k br_table 0 1 end i64.const 1 i64.add end)";
	$cases["calls-$i"]="(type $"."t (func (result i32 i64))) (func $"."f (type $"."t) $pair) (table 1 funcref) (elem (i32.const 0) $"."f) (func $"."g (type $"."t) i32.const 0 call_indirect (type $"."t)) (func (export \"run\") (result i32 i64 i32 i64) call $"."f call $"."g)";
}
$d=sys_get_temp_dir().'/wasm-program-'.bin2hex(random_bytes(8));
mkdir($d,0700);
try{
	$n=0;
	foreach($cases as$name=>$body){
		try{
			file_put_contents("$d/test.wat","(module $body)");
			runCommand([$tools,'parse',"$d/test.wat",'-o',"$d/test.wasm"]);
			runCommand([$tools,'validate',"$d/test.wasm"]);
			$expected=preg_split('/\s+/',runCommand([$engine,'run','--invoke','run',"$d/test.wasm"]));
			$file="$d/m$n.php";
			(new Compiler())->transpile_bytes(file_get_contents("$d/test.wasm"),$file);
			$aot=(require$file)([]);
			foreach(["aot"=>$aot,"interpreter"=>(new \Wasm\Runtime())->load("$d/test.wasm")]as$backend=>$m){
				$actual=$m->invoke('run');
				if(!is_array($actual)||array_map('strval',$actual)!==$expected){
					throw new RuntimeException("$backend tuple mismatch: ".json_encode($actual)." vs ".json_encode($expected));
				}
			}unlink($file);
			$n++;
		}catch(Throwable$e){
			throw new RuntimeException("$name: ".$e->getMessage(),0,$e);
		}
	}
	echo"$n cases on both backends: ".($n*2)." multi-value comparisons passed\n";
}finally{
	foreach(glob("$d/*")as$f){
		unlink($f);
	}rmdir($d);
}
