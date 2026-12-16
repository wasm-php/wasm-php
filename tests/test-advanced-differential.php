<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\Compiler;
$engine=$argv[1]??'';
$tools=$argv[2]??'';
if(!is_executable($engine)||!is_executable($tools)){
	fwrite(STDERR,"Usage: php test-advanced-differential.php /path/wasmtime /path/wasm-tools\n");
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
foreach(range(0,15)as$lane){
	$a='v128.const i8x16 0 1 2 3 4 5 6 7 8 9 10 11 12 13 14 15';
	$b='v128.const i8x16 16 17 18 19 20 21 22 23 24 25 26 27 28 29 30 31';
	$cases["shuffle-$lane"]='(func (export "run") (result i32) '.$a.' '.$b.' i8x16.shuffle 31 0 17 2 19 4 21 6 23 8 25 10 27 12 29 14 i8x16.extract_lane_u '.$lane.')';
	$cases["swizzle-$lane"]='(func (export "run") (result i32) '.$b.' v128.const i8x16 15 0 16 2 255 4 5 6 7 8 9 10 11 12 13 14 i8x16.swizzle i8x16.extract_lane_u '.$lane.')';
	$cases["narrow-$lane"]='(func (export "run") (result i32) v128.const i16x8 -129 -128 -1 0 127 128 255 32767 v128.const i16x8 256 -32768 1 2 3 4 5 6 i8x16.narrow_i16x8_s i8x16.extract_lane_s '.$lane.')';
}
foreach(range(0,7)as$lane){
	foreach(['low','high']as$half){
		foreach(['s','u']as$sign){
			$cases["extend-$half-$sign-$lane"]='(func (export "run") (result i32) v128.const i8x16 -128 -1 0 1 2 3 4 127 127 4 3 2 1 0 -1 -128 i16x8.extend_'.$half.'_i8x16_'.$sign.' i16x8.extract_lane_s '.$lane.')';
		}
	}
}
foreach(['add','sub','mul','div','min','max']as$op){
	foreach(range(0,3)as$lane){
		$cases["float-$op-$lane"]='(func (export "run") (result i32) v128.const f32x4 -0.0 1.5 -8.0 0.125 v128.const f32x4 2.0 -2.0 4.0 0.5 f32x4.'.$op.' f32x4.extract_lane '.$lane.' i32.reinterpret_f32)';
	}
}
$cases['memory64']='(memory i64 1) (func (export "run") (result i32) i64.const 65532 i32.const 123456 i32.store i64.const 65532 i32.load)';
$cases['multi-memory']='(memory $a 1) (memory $b 1) (func (export "run") (result i32) i32.const 4 i32.const 123456 i32.store $b i32.const 8 i32.const 4 i32.const 4 memory.copy $a $b i32.const 8 i32.load $a)';
$cases['recursive-cycle']='(type $node (struct (field (mut (ref null $node))))) (func (export "run") (result i32) (local $n (ref null $node)) ref.null $node struct.new $node local.tee $n local.get $n struct.set $node 0 local.get $n struct.get $node 0 local.get $n ref.eq)';
$cases['subtype']='(type $base (sub (struct (field i32)))) (type $child (sub $base (struct (field i32) (field i32)))) (func (export "run") (result i32) i32.const 42 i32.const 7 struct.new $child ref.cast (ref $base) struct.get $base 0)';
$cases['rethrow']='(tag $e (param i32)) (func (export "run") (result i32) block $outer (result i32) try_table (catch $e $outer) block $inner (result i32 exnref) try_table (catch_ref $e $inner) i32.const 42 throw $e end unreachable end throw_ref end unreachable end)';
$d=sys_get_temp_dir().'/wasm-extended-'.bin2hex(random_bytes(8));
mkdir($d,0700);
try{
	$n=0;
	foreach($cases as$name=>$body){
		try{
			file_put_contents("$d/test.wat","(module $body)");
			runCommand([$tools,'parse',"$d/test.wat",'-o',"$d/test.wasm"]);
			runCommand([$tools,'validate',"$d/test.wasm"]);
			$expected=runCommand([$engine,'run','--invoke','run',"$d/test.wasm"]);
			if(!preg_match('/^-?\d+$/D',$expected)){
				throw new RuntimeException('Invalid reference result');
			}
			$file="$d/m$n.php";
			(new Compiler())->transpile_bytes(file_get_contents("$d/test.wasm"),$file);
			$aot=(require$file)([]);
			foreach(["aot"=>$aot,"interpreter"=>(new \Wasm\Runtime())->load("$d/test.wasm")]as$backend=>$m){
				$actual=$m->invoke('run');
				if(is_array($actual)){
					if(count($actual)!==1){
						throw new RuntimeException("Unexpected result arity ($backend): $name");
					}
					$actual=$actual[0];
				}
				if((string)$actual!==$expected){
					throw new RuntimeException("PHP ($backend) $actual vs reference $expected");
				}
			}unlink($file);
			$n++;
		}catch(Throwable$e){
			throw new RuntimeException("$name: ".$e->getMessage(),0,$e);
		}
	}
	echo"$n cases on both backends: ".($n*2)." advanced scalar comparisons passed\n";
}finally{
	foreach(glob("$d/*")as$f){
		unlink($f);
	}rmdir($d);
}
