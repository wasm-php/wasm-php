<?php
$root=$argv[1]??dirname(__DIR__);
require$root.'/vendor/autoload.php';
$dir=sys_get_temp_dir().'/wasm-lookup-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
try{
	$path=$root.'/vendor/wasm-php/quickjs/quickjs.wasm';
	$bytes=file_get_contents($path);
	$r=new Wasm\Runtime($dir);
	try{
		$r->load($path);
	}catch(Throwable$e){
	}
	$files=array_values(array_filter(glob($dir.'/*.php'),fn($p)=>basename($p)!=='runtime.php'));
	if(count($files)!==1){
		throw new Exception('Missing artifact');
	}
	file_put_contents($files[0],'<?php throw new LogicException("lookup sentinel");');
	$samples=[];
	for($j=0;$j<5;$j++){
		$t=hrtime(true);
		for($i=0;$i<100;$i++){
			try{
				$r->load($path);
				throw new Exception('Missing sentinel');
			}catch(LogicException$e){
				if($e->getMessage()!=='lookup sentinel'){
					throw$e;
				}
			}
		}
		$samples[]=(hrtime(true)-$t)/1e8;
	}
	echo json_encode($samples),"\n";
}finally{
	foreach(glob($dir.'/*')as$p){
		unlink($p);
	}rmdir($dir);
}
