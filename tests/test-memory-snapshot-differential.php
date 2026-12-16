<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
$engine=$argv[1]??'';
$tools=$argv[2]??'';
if(!is_executable($engine)||!is_executable($tools)){
	fwrite(STDERR,"Usage: php test-memory-snapshot-differential.php /path/wasmtime /path/wasm-tools\n");
	exit(2);
}
function command(array$args):string{
	$p=proc_open($args,[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','w']],$pipes);
	if(!is_resource($p)){
		throw new RuntimeException('Cannot start process');
	}
	$out=stream_get_contents($pipes[1]);
	fclose($pipes[1]);
	if(proc_close($p)!==0){
		throw new RuntimeException('Command failed: '.implode(' ',$args));
	}
	return$out;
}
$d=sys_get_temp_dir().'/wasm-snapshot-'.bin2hex(random_bytes(8));
mkdir($d,0700);
try{
	$total=0;
	foreach([0,1,7,15,31,65520]as$i=>$offset){
		$pages=$i%2+1;
		$size=$pages*65536;
		$grow=$pages===2?'i32.const 1 memory.grow drop':'';
		$wat='(module (import "wasi_snapshot_preview1" "fd_write" (func $write (param i32 i32 i32 i32) (result i32))) (memory (export "memory") 1 2)
   (func (export "_start") '.$grow.'
   i32.const 0 i32.const 165 i32.const '.$size.' memory.fill
   i32.const '.$offset.' v128.const i8x16 0 1 2 3 4 5 6 7 8 9 10 11 12 13 14 255 v128.store
   i32.const 8 i32.const 0 i32.const 32 memory.copy
   i32.const 0 i32.const 0 i32.store
   i32.const 4 i32.const '.$size.' i32.store
   i32.const 1 i32.const 0 i32.const 1 i32.const 8 call $write drop))';
		file_put_contents("$d/test.wat",$wat);
		command([$tools,'parse',"$d/test.wat",'-o',"$d/test.wasm"]);
		command([$tools,'validate',"$d/test.wasm"]);
		$expected=command([$engine,'run',"$d/test.wasm"]);
		$file="$d/m$i.php";
		(new \Wasm\Compiler())->transpile_bytes(file_get_contents("$d/test.wasm"),$file);
		$factory=require$file;
		foreach(["aot","interpreter"]as$backend){
			$wasi=new \Wasm\Wasi();
			$m=$backend==="aot"?$factory($wasi->imports()):(new \Wasm\Runtime())->load("$d/test.wasm",$wasi->imports());
			if($m->run_wasi($wasi)!==0){
				throw new RuntimeException('WASI execution failed');
			}
			$actual=$wasi->get_stdout();
			if(strlen($expected)!==$size||$actual!==$expected){
				throw new RuntimeException("Snapshot mismatch ($backend) at offset $offset");
			}
			$total+=$size;
		}
	}
	echo"12 complete emitted memory snapshots passed ($total bytes)\n";
}finally{
	foreach(glob("$d/*")as$f){
		unlink($f);
	}rmdir($d);
}
