<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\Compiler;
$engine=$argv[1]??'';
$tools=$argv[2]??'';
if(!is_executable($engine)||!is_executable($tools)){
	fwrite(STDERR,"Usage: php test-extended-differential.php /path/wasmtime /path/wasm-tools\n");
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
foreach([0,1,7,15,16,31]as$offset){
	foreach(range(0,31)as$byte){
		$cases["memory-$offset-$byte"]='(memory 1) (func (export "run") (result i32) i32.const 0 i32.const 165 i32.const 64 memory.fill i32.const '.$offset.' v128.const i8x16 0 1 2 3 4 5 6 7 8 9 10 11 12 13 14 255 v128.store i32.const 8 i32.const 0 i32.const 32 memory.copy i32.const '.$byte.' i32.load8_u)';
	}
}
foreach(['add','sub','mul','min_s','max_u','add_sat_s','sub_sat_u']as$op){
	$shape=$op==='mul'?'i16x8':'i8x16';
	$lanes=$shape==='i16x8'?8:16;
	foreach(range(0,$lanes-1)as$lane){
		$cases["simd-$op-$lane"]='(func (export "run") (result i32) i32.const 127 '.$shape.'.splat i32.const 3 '.$shape.'.splat '.$shape.'.'.$op.' '.$shape.'.extract_lane_s '.$lane.')';
	}
}
foreach(range(0,7)as$i){
	$cases["gc-fill-$i"]='(type $a (array (mut i16))) (func (export "run") (result i32) (local (ref null $a)) i32.const -1 i32.const 8 array.new $a local.tee 0 i32.const 2 i32.const 65534 i32.const 4 array.fill $a local.get 0 i32.const '.$i.' array.get_u $a)';
}
$cases['identity']='(type $s (struct (field i32))) (func (export "run") (result i32) (local (ref null $s)) i32.const 1 struct.new $s local.tee 0 local.get 0 ref.eq)';
$cases['distinct']='(type $s (struct (field i32))) (func (export "run") (result i32) i32.const 1 struct.new $s i32.const 1 struct.new $s ref.eq)';
$cases['catch-all']='(tag $e) (func $f throw $e) (func (export "run") (result i32) block try_table (catch_all 0) call $f end i32.const 0 return end i32.const 42)';
$cases['catch-ref']='(tag $e (param i32)) (func (export "run") (result i32) block (result i32) block (result i32 exnref) try_table (catch_ref $e 0) i32.const 42 throw $e end unreachable end drop br 0 end)';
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
	echo"$n cases on both backends: ".($n*2)." extended comparisons passed\n";
}finally{
	foreach(glob("$d/*")as$f){
		unlink($f);
	}rmdir($d);
}
