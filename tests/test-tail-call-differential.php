<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\Compiler;
$engine=$argv[1]??'';
$tools=$argv[2]??'';
if(!is_executable($engine)||!is_executable($tools)){
	fwrite(STDERR,"Usage: php test-tail-call-differential.php /path/wasmtime /path/wasm-tools\n");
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
mt_srand(49049);
for($i=0;$i<32;$i++){
	$v=mt_rand(-100000,100000);
	$n=mt_rand(1,2000);
	$type='(type $t (func (param i32 i32) (result i32))) ';
	$base=' local.get 0 i32.eqz if local.get 1 return end local.get 0 i32.const 1 i32.sub local.get 1 i32.const 1 i32.add ';
	$run=' (func (export "run") (result i32) i32.const '.$n.' i32.const '.$v.' call $f)';
	$cases["direct-$i"]=$type.'(func $f (type $t) '.$base.' return_call $f)'.$run;
	$cases["mutual-$i"]=$type.'(func $f (type $t) '.$base.' return_call $g) (func $g (type $t) '.$base.' return_call $f)'.$run;
	$cases["indirect-$i"]=$type.'(table 1 funcref) (elem (i32.const 0) $f) (func $f (type $t) '.$base.' i32.const 0 return_call_indirect (type $t))'.$run;
	$cases["ref-$i"]=$type.'(elem declare func $f) (func $f (type $t) '.$base.' ref.func $f return_call_ref $t)'.$run;
}
$d=sys_get_temp_dir().'/wasm-tail-'.bin2hex(random_bytes(8));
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
	echo"$n cases on both backends: ".($n*2)." tail-call comparisons passed\n";
}finally{
	foreach(glob("$d/*")as$f){
		unlink($f);
	}rmdir($d);
}
