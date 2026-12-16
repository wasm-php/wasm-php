<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\Compiler;
$engine=$argv[1]??'';
$tools=$argv[2]??'';
if(!is_executable($engine)||!is_executable($tools)){
	fwrite(STDERR,"Usage: php test-gc-expanded-differential.php /path/wasmtime /path/wasm-tools\n");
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
mt_srand(47047);
for($i=0;$i<32;$i++){
	$v=mt_rand(-2147483647,2147483647);
	$w=mt_rand(-10000,10000);
	foreach(['s','u']as$sign){
		$cases["packed16-$sign-$i"]="(type \$s (struct (field i16))) (func (export \"run\") (result i32) i32.const $v struct.new \$s struct.get_$sign \$s 0)";
		$cases["array16-$sign-$i"]="(type \$a (array i16)) (func (export \"run\") (result i32) i32.const $v i32.const 3 array.new \$a i32.const 2 array.get_$sign \$a)";
	}
	$cases["i31-u-$i"]="(func (export \"run\") (result i32) i32.const $v ref.i31 i31.get_u)";
	$cases["fill-copy-$i"]='(type $a (array (mut i32))) (func (export "run") (result i32) (local $a (ref null $a)) i32.const '.$v.' i32.const 5 array.new $a local.set $a local.get $a i32.const 1 i32.const '.$w.' i32.const 2 array.fill $a local.get $a i32.const 2 local.get $a i32.const 0 i32.const 3 array.copy $a $a local.get $a i32.const 3 array.get $a)';
	$cases["identity-$i"]='(type $s (struct (field i32))) (func (export "run") (result i32) (local $x (ref null $s)) i32.const '.$v.' struct.new $s local.tee $x local.get $x ref.eq i32.const '.$v.' struct.new $s local.get $x ref.eq i32.sub)';
	$cases["cycle-$i"]='(rec (type $s (struct (field (mut (ref null $s))) (field i32)))) (func (export "run") (result i32) (local $x (ref null $s)) ref.null $s i32.const '.$v.' struct.new $s local.set $x local.get $x local.get $x struct.set $s 0 local.get $x struct.get $s 0 struct.get $s 1)';
	$cases["subtype-$i"]='(type $base (sub (struct (field i32)))) (type $child (sub $base (struct (field i32) (field i32)))) (func (export "run") (result i32) i32.const '.$v.' i32.const '.$w.' struct.new $child struct.get $base 0)';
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
	echo"$n cases on both backends: ".($n*2)." expanded GC comparisons passed\n";
}finally{
	foreach(glob("$d/*")as$f){
		unlink($f);
	}rmdir($d);
}
