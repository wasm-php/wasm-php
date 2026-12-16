<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\Compiler;
$engine=$argv[1]??'';
$tools=$argv[2]??'';
if(!is_executable($engine)||!is_executable($tools)){
	fwrite(STDERR,"Usage: php test-program-differential.php /path/wasmtime /path/wasm-tools\n");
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
mt_srand(12012);
for($i=0;$i<128;$i++){
	$seed=mt_rand(-100000,100000);
	$count=mt_rand(1,12);
	$ops='';
	for($j=0;$j<16;$j++){
		$v=mt_rand(-100000,100000);
		$op=['add','sub','mul','xor','and','or','rotl','shr_s'][mt_rand(0,7)];
		$ops.=" i32.const $v i32.$op";
	}
	$cases["program-$i"]='(memory 1) (global $g (mut i32) (i32.const 0)) (func $mix (param i32) (result i32) local.get 0 '.$ops.') (func (export "run") (result i32) (local $x i32) (local $n i32) i32.const '.$seed.' local.set $x i32.const '.$count.' local.set $n block loop local.get $n i32.eqz br_if 1 local.get $x call $mix local.tee $x global.set $g i32.const 0 global.get $g i32.store local.get $n i32.const 1 i32.sub local.set $n br 0 end end local.get $x i32.const 1 i32.and if (result i32) i32.const 0 i32.load else global.get $g i32.const -1 i32.xor end)';
}
$cases['array-copy']='(type $a (array (mut i32))) (func (export "run") (result i32) (local $a (ref null $a)) i32.const 7 i32.const 9 i32.const 11 array.new_fixed $a 3 local.set $a local.get $a i32.const 1 local.get $a i32.const 0 i32.const 2 array.copy $a $a local.get $a i32.const 2 array.get $a)';
$cases['exception-propagation']='(tag $e (param i32)) (func $throw i32.const 42 throw $e) (func (export "run") (result i32) block (result i32) try_table (catch $e 0) call $throw end unreachable end)';
$d=sys_get_temp_dir().'/wasm-program-'.bin2hex(random_bytes(8));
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
	echo"$n cases on both backends: ".($n*2)." multi-instruction comparisons passed\n";
}finally{
	foreach(glob("$d/*")as$f){
		unlink($f);
	}rmdir($d);
}
