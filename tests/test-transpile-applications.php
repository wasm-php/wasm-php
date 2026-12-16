<?php
declare(strict_types=1);
$root=dirname(__DIR__);
$dir=sys_get_temp_dir().'/wasm-app-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
function run(array$args):void{
	passthru(implode(' ',array_map('escapeshellarg',$args)),$status);
	if($status!==0){
		throw new RuntimeException('Child failed: '.$status);
	}
}
try{
	$apps=[
		'QuickJS'=>$root.'/vendor/wasm-php/quickjs/quickjs.wasm',
		'SQLite'=>$root.'/vendor/wasm-php/sqlite/sqlite3.wasm',
	];
	foreach($apps as$app=>$source){
		if(isset($argv[1])&&$argv[1]!==$app){
			continue;
		}
		$input=$dir.'/input.wasm';
		$output=$dir.'/output.php';
		if(!copy($source,$input)){
			throw new RuntimeException('Missing application binary: '.$source);
		}
		run(array_merge([PHP_BINARY,'-n','-d','memory_limit=1G',$root.'/bin/wasm2php',$input,'-o',$output],[]));
		unlink($input);
		run([PHP_BINARY,'-n','-d','memory_limit=2G',__DIR__.'/transpile-app-worker.php',$app,$root,$output]);
		unlink($output);
	}
}finally{
	foreach(glob($dir.'/*')as$p){
		unlink($p);
	}rmdir($dir);
}
