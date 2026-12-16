<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\Compiler;
$engine=$argv[1]??'';
$tools=$argv[2]??'';
if(!is_executable($engine)||!is_executable($tools)){
	fwrite(STDERR,"Usage: php test-control-differential.php /path/wasmtime /path/wasm-tools\n");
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
mt_srand(42042);
for($i=0;$i<80;$i++){
	$x=mt_rand(-1000,1000);
	$k=mt_rand(0,5);
	$n=mt_rand(0,20);
	$cases["table-$i"]='(func (export "run") (result i32) block (result i32) block block block i32.const '.$k.' br_table 0 1 2 end i32.const '.$x.' br 2 end i32.const 17 br 1 end i32.const -31 end)';
	$cases["typed-loop-$i"]='(func (export "run") (result i32) (local $n i32) i32.const '.$n.' local.set $n i32.const '.$x.' block (param i32) (result i32) loop (param i32) (result i32) local.get $n i32.eqz br_if 1 i32.const 3 i32.add local.get $n i32.const 1 i32.sub local.set $n br 0 end end)';
	$cases["unwind-$i"]='(func (export "run") (result i32) block (result i32) i32.const 999 block i32.const '.$x.' i32.const '.($k%2).' br_if 1 drop end drop i32.const 42 end)';
	$cases["return-$i"]='(func (export "run") (result i32) i32.const 123 i32.const '.($k%2).' if i32.const '.$x.' return else i32.const 7 drop end drop i32.const 42)';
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
	echo"$n cases on both backends: ".($n*2)." structured control comparisons passed\n";
}finally{
	foreach(glob("$d/*")as$f){
		unlink($f);
	}rmdir($d);
}
