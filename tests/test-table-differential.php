<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\Compiler;
$engine=$argv[1]??'';
$tools=$argv[2]??'';
if(!is_executable($engine)||!is_executable($tools)){
	fwrite(STDERR,"Usage: php test-table-differential.php /path/wasmtime /path/wasm-tools\n");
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
mt_srand(45045);
for($i=0;$i<32;$i++){
	$x=mt_rand(-10000,10000);
	$y=mt_rand(-10000,10000);
	$k=mt_rand(0,3);
	$base='(type $t (func (result i32))) (func $a (type $t) i32.const '.$x.') (func $b (type $t) i32.const '.$y.') (table $tab 4 8 funcref) (table $other 4 funcref) (elem (table $tab) (i32.const 0) func $a $b $a $b) (elem $e func $b $a)';
	$ops=[
		'set-get'=>'i32.const '.$k.' ref.func $b table.set $tab i32.const '.$k.' table.get $tab ref.is_null i32.const '.$k.' call_indirect $tab (type $t)',
		'grow'=>'ref.func $a i32.const 2 table.grow $tab table.size $tab i32.const 5 call_indirect $tab (type $t)',
		'grow-fail'=>'ref.null func i32.const 5 table.grow $tab table.size $tab i32.const 0 call_indirect $tab (type $t)',
		'fill'=>'i32.const 0 ref.func $b i32.const 4 table.fill $tab i32.const 0 call_indirect $tab (type $t) i32.const 3 call_indirect $tab (type $t)',
		'copy-forward'=>'i32.const 1 i32.const 0 i32.const 3 table.copy $tab $tab i32.const 1 call_indirect $tab (type $t) i32.const 2 call_indirect $tab (type $t) i32.const 3 call_indirect $tab (type $t)',
		'copy-backward'=>'i32.const 0 i32.const 1 i32.const 3 table.copy $tab $tab i32.const 0 call_indirect $tab (type $t) i32.const 1 call_indirect $tab (type $t) i32.const 2 call_indirect $tab (type $t)',
		'init'=>'i32.const 1 i32.const 0 i32.const 2 table.init $tab $e elem.drop $e i32.const 1 call_indirect $tab (type $t) i32.const 2 call_indirect $tab (type $t)',
		'multiple'=>'i32.const 0 i32.const 0 i32.const 4 table.copy $other $tab i32.const '.$k.' call_indirect $other (type $t) i32.const '.$k.' call_indirect $tab (type $t)',
	];
	foreach($ops as$name=>$op){
		$arity=in_array($name,['grow','grow-fail','copy-forward','copy-backward'])?3:2;
		$cases["$name-$i"]=$base.' (func (export "run") (result '.str_repeat('i32 ',$arity).') '.$op.')';
	}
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
	echo"$n cases on both backends: ".($n*2)." table comparisons passed\n";
}finally{
	foreach(glob("$d/*")as$f){
		unlink($f);
	}rmdir($d);
}
