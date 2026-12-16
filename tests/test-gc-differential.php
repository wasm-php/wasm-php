<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\Compiler;
$engine=$argv[1]??'';
$tools=$argv[2]??'';
if(!is_executable($engine)||!is_executable($tools)){
	fwrite(STDERR,"Usage: php test-gc-differential.php /path/wasmtime /path/wasm-tools\n");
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
foreach([-32769,-129,-1,0,1,127,128,255,256,32768,65535,2147483647]as$v){
	$cases["struct-$v"]="(type \$s (struct (field (mut i32)))) (func (export \"run\") (result i32) (local (ref null \$s)) i32.const 0 struct.new \$s local.tee 0 i32.const $v struct.set \$s 0 local.get 0 struct.get \$s 0)";
	foreach(['s','u']as$sign){
		$cases["packed-$sign-$v"]="(type \$s (struct (field i8))) (func (export \"run\") (result i32) i32.const $v struct.new \$s struct.get_$sign \$s 0)";
	}
	$cases["array-$v"]="(type \$a (array (mut i32))) (func (export \"run\") (result i32) (local (ref null \$a)) i32.const 0 i32.const 4 array.new \$a local.tee 0 i32.const 2 i32.const $v array.set \$a local.get 0 i32.const 2 array.get \$a)";
	$cases["i31-$v"]="(func (export \"run\") (result i32) i32.const $v ref.i31 i31.get_s)";
	$cases["exception-$v"]="(tag \$e (param i32)) (func (export \"run\") (result i32) block (result i32) try_table (catch \$e 0) i32.const $v throw \$e end unreachable end)";
}
$cases['cast']='(type $s (struct (field i32))) (func (export "run") (result i32) i32.const 42 struct.new $s ref.cast (ref $s) struct.get $s 0)';
$cases['test-null']='(type $s (struct)) (func (export "run") (result i32) ref.null any ref.test (ref $s))';
$cases['typed-call']='(type $f (func (result i32))) (func $target (type $f) i32.const 42) (elem declare func $target) (func (export "run") (result i32) ref.func $target call_ref $f)';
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
	echo"$n cases on both backends: ".($n*2)." GC and exception comparisons passed\n";
}finally{
	foreach(glob("$d/*")as$f){
		unlink($f);
	}rmdir($d);
}
