<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
$engine=$argv[1]??'';
$tools=$argv[2]??'';
if(!is_executable($engine)||!is_executable($tools)){
	exit(2);
}
function cmd(array$args):string{
	$p=proc_open($args,[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>STDERR],$pipes);
	if(!is_resource($p)){
		throw new RuntimeException('spawn failed');
	}
	$out=stream_get_contents($pipes[1]);
	fclose($pipes[1]);
	if(proc_close($p)!==0){
		throw new RuntimeException('command failed: '.implode(' ',$args));
	}
	return$out;
}
$d=sys_get_temp_dir().'/wasm-memory-'.bin2hex(random_bytes(8));
mkdir($d,0700);
mt_srand(44044);
$count=0;
$bytes=0;
try{
	for($i=0;$i<32;$i++){
		$a=32+mt_rand(0,60000);
		$b=mt_rand(0,255);
		$v=mt_rand(-2147483647,2147483647);
		$ops="i32.const 0 i32.const $b i32.const 65536 memory.fill ";
		$ops.="i32.const $a i32.const 0 i32.const 16 memory.init 0 data.drop 0 ";
		$ops.="i32.const ".($a+3)." i32.const $a i32.const 16 memory.copy i32.const $a i32.const ".($a+3)." i32.const 16 memory.copy ";
		foreach(['i32.store','i32.store8','i32.store16','i64.store','i64.store8','i64.store16','i64.store32','f32.store','f64.store']as$j=>$op){
			$type=explode('.',$op)[0];
			$ops.='i32.const '.($a+33+$j*9)." $type.const $v $op align=1 ";
		}
		foreach(['i32.load','i32.load8_s','i32.load8_u','i32.load16_s','i32.load16_u','i64.load','i64.load8_s','i64.load8_u','i64.load16_s','i64.load16_u','i64.load32_s','i64.load32_u','f32.load','f64.load']as$j=>$op){
			$type=explode('.',$op)[0];
			$ops.='i32.const '.(1024+$j*8).' i32.const '.($a+$j%8)." $op align=1 $type.store ";
		}
		$ops.='i32.const 2048 i32.const 1 memory.grow i32.store i32.const 2052 i32.const 1 memory.grow i32.store i32.const 2056 memory.size i32.store ';
		$wat='(module (import "wasi_snapshot_preview1" "fd_write" (func $write (param i32 i32 i32 i32) (result i32))) (memory (export "memory") 1 2) (data "abcdefghijklmnop") (func (export "_start") '.$ops.' i32.const 0 i32.const 0 i32.store i32.const 4 i32.const 131072 i32.store i32.const 1 i32.const 0 i32.const 1 i32.const 8 call $write drop))';
		file_put_contents("$d/test.wat",$wat);
		cmd([$tools,'parse',"$d/test.wat",'-o',"$d/test.wasm"]);
		cmd([$tools,'validate',"$d/test.wasm"]);
		$expected=cmd([$engine,'run',"$d/test.wasm"]);
		$file="$d/m$i.php";
		(new \Wasm\Compiler())->transpile_bytes(file_get_contents("$d/test.wasm"),$file);
		$factory=require$file;
		foreach(['aot','interpreter']as$backend){
			$wasi=new \Wasm\Wasi();
			$m=$backend==='aot'?$factory($wasi->imports()):(new \Wasm\Runtime())->load("$d/test.wasm",$wasi->imports());
			if($m->run_wasi($wasi)!==0||strlen($expected)!==131072||$wasi->get_stdout()!==$expected){
				throw new RuntimeException("$backend snapshot mismatch case $i");
			}
			$count++;
			$bytes+=strlen($expected);
		}
	}
	echo"$count full memory snapshots passed ($bytes bytes)\n";
}finally{
	foreach(glob("$d/*")as$f){
		unlink($f);
	}rmdir($d);
}
