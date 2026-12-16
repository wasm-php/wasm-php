<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\Compiler;
use Wasm\Exception;
// Deterministic mutations of a small valid exported function. Never execute mutated code.
$seed=hex2bin('0061736d010000000105016000017f030201000707010372756e00000a0601040041070b');
$dir=sys_get_temp_dir().'/wasm-fuzz-'.bin2hex(random_bytes(8));
if(!mkdir($dir,0700)){
	throw new RuntimeException('Cannot create test directory');
}
mt_srand(20261214,MT_RAND_MT19937);
$accepted=0;
$rejected=0;
try{
	for($i=0;$i<1500;$i++){
		$bytes=$seed;
		if($i<strlen($seed)){
			$bytes=substr($seed,0,$i);
		}else{
			$p=mt_rand(0,strlen($bytes)-1);
			$bytes[$p]=chr(mt_rand(0,255));
			if($i%3===0){
				$bytes=substr_replace($bytes,chr(mt_rand(0,255)),$p,0);
			}
			if($i%5===0){
				$bytes=substr_replace($bytes,'',$p,1);
			}
		}
		$out="$dir/module.php";
		try{
			(new Compiler())->transpile_bytes($bytes,$out);
		}catch(Exception$e){
			if(glob("$dir/*")){
				throw new RuntimeException("Rejected case $i published artifacts");
			}
			$rejected++;
			continue;
		}catch(Throwable$e){
			throw new RuntimeException("Unexpected failure case $i: ".bin2hex($bytes),0,$e);
		}
		// Parse only; no require/eval of arbitrary generated modules.
		exec(escapeshellarg(PHP_BINARY)." -n -l ".escapeshellarg($out)." 2>&1",$lines,$status);
		if($status!==0){
			throw new RuntimeException("Invalid generated PHP case $i: ".implode("\n",$lines));
		}
		$lines=[];
		$accepted++;
		foreach(glob("$dir/*")as$file){
			unlink($file);
		}
	}
	if(!$accepted||!$rejected){
		throw new RuntimeException('Missing fuzz coverage');
	}
	echo"Compiler mutation fuzz: $accepted accepted and parsed, $rejected rejected\n";
}finally{
	foreach(glob("$dir/*")as$file){
		unlink($file);
	}rmdir($dir);
}
