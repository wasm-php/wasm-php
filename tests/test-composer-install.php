<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
$dir=sys_get_temp_dir().'/wasm-php-package-'.bin2hex(random_bytes(8));
if(!mkdir($dir,0700)){
	throw new RuntimeException('Cannot create test directory');
}
try{
	$file=$dir.'/add.wasm';
	file_put_contents($file,hex2bin('0061736d0100000001070160027f7f017f030201000707010361646400000a09010700200020016a0b'));
	foreach([null,$dir.'/cache']as$cache){
		$module=(new Wasm\Runtime($cache))->load($file);
		if($module->invoke('add',[10,20])!==30){
			throw new RuntimeException('Incorrect result');
		}
		echo($cache===null?'Interpreter':'AOT')." passed\n";
	}
}finally{
	$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
	foreach($it as$entry){
		if($entry->isDir()){
			rmdir($entry->getPathname());
		}else{
			unlink($entry->getPathname());
		}
	}
	rmdir($dir);
}
