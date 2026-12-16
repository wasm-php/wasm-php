<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\Compiler;
$engine=$argv[1]??'';
$tools=$argv[2]??'';
if(!is_executable($engine)||!is_executable($tools)){
	fwrite(STDERR,"Usage: php test-exception-expanded-differential.php /path/wasmtime /path/wasm-tools\n");
	exit(2);
}
function runCommand(array$args):string{
	$p=proc_open($args,[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','php://stderr','w']],$pipes);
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
mt_srand(48048);
for($i=0;$i<32;$i++){
	$v=mt_rand(-100000,100000);
	$w=mt_rand(-100000,100000);
	$cases["direct-$i"]='(tag $e (param i32)) (func $f i32.const '.$v.' throw $e) (func (export "run") (result i32) block (result i32) try_table (catch $e 0) call $f end unreachable end)';
	$cases["tuple-$i"]='(tag $e (param i32 i32)) (func (export "run") (result i32) block (result i32 i32) try_table (catch $e 0) i32.const '.$v.' i32.const '.$w.' throw $e end unreachable end i32.sub)';
	$cases["all-$i"]='(tag $e (param i32)) (func (export "run") (result i32) block try_table (catch_all 0) i32.const '.$v.' throw $e end unreachable end i32.const '.$w.')';
	$cases["rethrow-$i"]='(tag $e (param i32)) (func (export "run") (result i32) block (result i32) try_table (catch $e 0) block (result exnref) try_table (catch_all_ref 0) i32.const '.$v.' throw $e end unreachable end throw_ref end unreachable end)';
	$cases["indirect-$i"]='(type $t (func)) (tag $e (param i32)) (func $f (type $t) i32.const '.$v.' throw $e) (table 1 funcref) (elem (i32.const 0) $f) (func (export "run") (result i32) block (result i32) try_table (catch $e 0) i32.const 0 call_indirect (type $t) end unreachable end)';
}
$d=sys_get_temp_dir().'/wasm-gc-'.bin2hex(random_bytes(8));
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
	echo"$n cases on both backends: ".($n*2)." expanded exception comparisons passed\n";
}finally{
	foreach(glob("$d/*")as$f){
		unlink($f);
	}rmdir($d);
}
