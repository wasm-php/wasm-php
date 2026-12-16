<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
$engine=$argv[1]??'';
$tools=$argv[2]??'';
if(!is_executable($engine)||!is_executable($tools)){
	fwrite(STDERR,"Usage: php test-trap-differential.php /path/wasmtime /path/wasm-tools\n");
	exit(2);
}
$d=sys_get_temp_dir().'/wasm-traps-'.bin2hex(random_bytes(8));
mkdir($d,0700);
function runCommand(array$args):array{
	global$d;
	$p=proc_open($args,[0=>['file','/dev/null','r'],1=>['file',"$d/stdout",'w'],2=>['file',"$d/stderr",'w']],$pipes);
	if(!is_resource($p)){
		throw new RuntimeException('Cannot start process');
	}
	$rc=proc_close($p);
	return[$rc,trim(file_get_contents("$d/stdout")),file_get_contents("$d/stderr")];
}
$cases=[];
foreach(['i32','i64']as$t){
	foreach(['div_s','div_u','rem_s','rem_u']as$op){
		$cases["$t-$op-zero"]=["$t.const 1 $t.const 0 $t.$op drop",'ArithmeticTrapException','Division by zero','integer divide by zero'];
	}
	$min=$t==='i32'?'-2147483648':'-9223372036854775808';
	$cases["$t-overflow"]=["$t.const $min $t.const -1 $t.div_s drop",'ArithmeticTrapException','Integer overflow','integer overflow'];
	foreach(['f32','f64']as$f){
		foreach(['s','u']as$sign){
			$cases["$t-$f-$sign-nan"]=["$f.const nan $t.trunc_{$f}_$sign drop",'ArithmeticTrapException','Invalid integer conversion','invalid conversion to integer'];
			$cases["$t-$f-$sign-inf"]=["$f.const inf $t.trunc_{$f}_$sign drop",'ArithmeticTrapException','Integer overflow','integer overflow'];
		}
	}
}
$cases['unreachable']=['unreachable','UnreachableException','Unreachable','unreachable'];
foreach(['i32.const 65535 i32.load drop','i32.const -1 i32.load8_u drop','i32.const 65536 i32.const 1 i32.store8','i32.const 65535 i32.const 0 i32.const 2 memory.fill','i32.const 0 i32.const 65535 i32.const 2 memory.copy']as$i=>$body){
	$cases["memory-$i"]=[$body,'MemoryAccessException','out of bounds','out of bounds memory access'];
}
foreach(['i32.const 1 table.get 0 drop','i32.const -1 ref.null func table.set 0']as$i=>$body){
	$cases["table-$i"]=[$body,'TableAccessException','bounds','undefined element|out of bounds table access'];
}
$cases['indirect-null']=['i32.const 0 call_indirect (type 0)','TrapException','Uninitialized element','uninitialized element|null reference'];
$cases['null-ref']=['ref.null func ref.as_non_null drop','TrapException','Null reference','null reference'];
$cases['null-struct']=['ref.null 1 struct.get 1 0 drop','TrapException','Null struct reference','null reference'];
$cases['null-array']=['ref.null 2 array.len drop','TrapException','Null array reference','null reference'];
try{
	$n=0;
	foreach($cases as$name=>[$body,$class,$message,$reference]){
		$wat='(module (type (func)) (type (struct (field i32))) (type (array i32)) (memory 1) (table 1 funcref) (func (export "run") '.$body.'))';
		file_put_contents("$d/test.wat",$wat);
		[$rc,,$err]=runCommand([$tools,'parse',"$d/test.wat",'-o',"$d/test.wasm"]);
		if($rc){
			throw new RuntimeException("Parse $name: $err");
		}
		[$rc,,$err]=runCommand([$tools,'validate',"$d/test.wasm"]);
		if($rc){
			throw new RuntimeException("Validation $name: $err");
		}
		[$rc,,$err]=runCommand([$engine,'run','--invoke','run',"$d/test.wasm"]);
		if(!$rc||!str_contains($err,'wasm trap:')||!preg_match('/wasm trap:.*(?:'.$reference.')/i',$err)){
			throw new RuntimeException("Reference $name ($rc): $err");
		}
		$file="$d/m$n.php";
		(new Wasm\Compiler())->transpile_bytes(file_get_contents("$d/test.wasm"),$file);
		$aot=(require$file)([]);
		foreach(["aot"=>$aot,"interpreter"=>(new \Wasm\Runtime())->load("$d/test.wasm")]as$backend=>$m){
			try{
				$m->invoke('run');
				throw new RuntimeException("Missing trap ($backend): $name");
			}catch(Wasm\TrapException$e){
				if(get_class($e)!=='Wasm\\'.$class||stripos($e->getMessage(),$message)===false){
					throw new RuntimeException("Wrong trap ($backend) $name: ".get_class($e).': '.$e->getMessage(),0,$e);
				}
			}
		}unlink($file);
		$n++;
	}
	echo"$n cases on both backends: ".($n*2)." trap comparisons passed\n";
}finally{
	foreach(glob("$d/*")as$f){
		unlink($f);
	}rmdir($d);
}
