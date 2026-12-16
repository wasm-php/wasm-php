<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\Compiler;
$engine=$argv[1]??'';
$tools=$argv[2]??'';
if(!is_executable($engine)||!is_executable($tools)){
	fwrite(STDERR,"Usage: php test-semantic-differential.php /path/wasmtime /path/wasm-tools\n");
	exit(2);
}
function command(array$args):array{
	$p=proc_open($args,[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','w']],$pipes);
	if(!is_resource($p)){
		throw new RuntimeException('Cannot start process');
	}
	$out=stream_get_contents($pipes[1]);
	fclose($pipes[1]);
	return[proc_close($p),trim($out)];
}
$d=sys_get_temp_dir().'/wasm-semantic-'.bin2hex(random_bytes(8));
mkdir($d,0700);
mt_srand(8123);
$cases=[];
foreach(['add','sub','mul','and','or','xor','shl','shr_s','shr_u','rotl','rotr','div_s','rem_s','lt_s','lt_u']as$op){
	for($i=0;$i<12;$i++){
		$a=mt_rand(-2147483648,2147483647);
		$b=mt_rand(1,2147483647);
		$cases['i32-'.$op.'-'.$i]="i32.const $a i32.const $b i32.$op";
	}
}
foreach(['add','sub','mul','div']as$op){
	for($i=0;$i<12;$i++){
		$a=mt_rand(-10000,10000)/8;
		$b=mt_rand(1,10000)/8;
		$cases['f64-'.$op.'-'.$i]="f64.const $a f64.const $b f64.$op i32.trunc_f64_s";
	}
}
for($i=0;$i<24;$i++){
	$a=mt_rand(-100000,100000);
	$cases['memory-'.$i]="i32.const 16 i32.const $a i32.store i32.const 16 i32.load";
	$cases['global-'.$i]="i32.const $a global.set 0 global.get 0";
	$cases['call-'.$i]="i32.const $a call 0";
	$cases['simd-'.$i]="i32.const $a i32x4.splat i32x4.extract_lane 2";
	$cases['branch-'.$i]="i32.const $a if (result i32) i32.const 7 else i32.const 9 end";
}
foreach($cases as$name=>$body){
	$cases[$name]=['i32',$body];
}
foreach(['add','sub','mul','and','or','xor','shl','shr_s','shr_u','rotl','rotr','div_s','rem_s']as$op){
	for($i=0;$i<12;$i++){
		$a=mt_rand(-2147483648,2147483647)*4294967296+mt_rand(0,2147483647);
		$b=mt_rand(1,2147483647);
		$cases["i64-$op-$i"]=['i64',"i64.const $a i64.const $b i64.$op"];
	}
}
foreach(['add','sub','mul','div']as$op){
	for($i=0;$i<12;$i++){
		$a=mt_rand(-10000,10000)/8;
		$b=mt_rand(1,10000)/8;
		$cases["f64-bits-$op-$i"]=['i64',"f64.const $a f64.const $b f64.$op i64.reinterpret_f64"];
		$cases["f32-bits-$op-$i"]=['i32',"f32.const $a f32.const $b f32.$op i32.reinterpret_f32"];
	}
}
$cases['negative-zero']=['i64','f64.const -0 i64.reinterpret_f64'];
$cases['nan-class']=['i32','f64.const nan f64.const nan f64.ne'];
$cases['overflow']=['i64','i64.const 9223372036854775807 i64.const 1 i64.add'];
$cases['grow']=['i32','i32.const 1 memory.grow drop memory.size'];
$cases['fill']=['i32','i32.const 16 i32.const 171 i32.const 4 memory.fill i32.const 16 i32.load'];
$cases['copy']=['i32','i32.const 16 i32.const 123456 i32.store i32.const 18 i32.const 16 i32.const 4 memory.copy i32.const 18 i32.load'];
$cases['simd-add']=['i32','i32.const 2147483647 i32x4.splat i32.const 1 i32x4.splat i32x4.add i32x4.extract_lane 3'];
try{
	$n=0;
	foreach($cases as$name=>[$result,$body]){
		$wat="(module (memory 1) (global (mut i32) (i32.const 0)) (func (param i32) (result i32) local.get 0 i32.const 3 i32.mul) (func (export \"run\") (result $result) $body))";
		file_put_contents("$d/test.wat",$wat);
		[$rc]=command([$tools,'parse',"$d/test.wat",'-o',"$d/test.wasm"]);
		if($rc){
			throw new RuntimeException("WAT parse: $name");
		}
		[$rc,$expected]=command([$engine,'run','--invoke','run',"$d/test.wasm"]);
		if($rc||!preg_match('/^-?\d+$/D',$expected)){
			throw new RuntimeException("Reference failed: $name ($rc, $expected)");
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
				throw new RuntimeException("Mismatch $name: PHP ($backend) $actual vs $expected");
			}
		}unlink($file);
		$n++;
	}
	echo"$n cases on both backends: ".($n*2)." semantic comparisons passed\n";
}finally{
	foreach(glob("$d/*")as$f){
		unlink($f);
	}rmdir($d);
}
