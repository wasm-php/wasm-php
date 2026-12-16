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
$count=(int)($argv[3]??1000);
$seed=(int)($argv[4]??50050);
$offset=(int)($argv[5]??0);
if($count<1||$offset<0){
	exit(2);
}
$cases=[];
function sequence(int$depth):string{
	$s='';
	for($j=0,$n=mt_rand(2,12);$j<$n;$j++){
		$v=mt_rand(-100000,100000);
		$addr=4*mt_rand(0,63);
		$kind=mt_rand(0,$depth?8:5);
		$s.=match($kind){
			0=>" i32.const $v i32.".['add','sub','mul','xor','and','or','rotl','shr_s'][mt_rand(0,7)],
			1=>" local.set $".'x'." i32.const $addr local.get $".'x'." i32.store i32.const $addr i32.load",
			2=>" call $".'mix',
			3=>" i32.const ".mt_rand(0,1)." call_indirect (type $".'t'.")",
			4=>" i64.extend_i32_s i64.const $v i64.xor i32.wrap_i64",
			5=>" f64.convert_i32_s f64.const ".mt_rand(-100,100)." f64.add i32.trunc_sat_f64_s",
			6=>" local.tee $".'x'." i32.const 1 i32.and if (result i32) local.get $".'x'.sequence($depth-1)." else local.get $".'x'.sequence($depth-1)." end",
			7=>" block (param i32) (result i32) ".sequence($depth-1)." end",
			8=>" local.set $".'x'." i32.const ".mt_rand(1,5)." local.set $".'n'." block loop local.get $".'x'." i32.const $v i32.add local.set $".'x'." local.get $".'n'." i32.const 1 i32.sub local.tee $".'n'." br_if 0 end end local.get $".'x',
		};
	}
	return$s;
}
for($i=$offset;$i<$offset+$count;$i++){
	mt_srand(($seed+$i)&0x7fffffff);
	$v=mt_rand(-100000,100000);
	$cases["program-$i"]='(type $t (func (param i32) (result i32))) (memory 1) (table 2 funcref) (elem (i32.const 0) $mix $other) (func $mix (type $t) local.get 0 i32.const 17 i32.mul) (func $other (type $t) local.get 0 i32.const 123 i32.xor) (func (export "run") (result i32) (local $x i32) (local $n i32) i32.const '.$v.sequence(2).')';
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
			$failure=__DIR__."/../logs/preview50-reference/failures";
			if(!is_dir($failure)){
				mkdir($failure,0777,true);
			}
			foreach(["wat","wasm"]as$ext){
				if(is_file("$d/test.$ext")){
					copy("$d/test.$ext","$failure/$seed-$name.$ext");
				}
			}
			throw new RuntimeException("$name: ".$e->getMessage(),0,$e);
		}
	}
	echo"$n cases on both backends: ".($n*2)." multi-instruction comparisons passed\n";
}finally{
	foreach(glob("$d/*")as$f){
		unlink($f);
	}rmdir($d);
}
