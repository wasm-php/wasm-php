<?php
declare(strict_types=1);
require_once __DIR__.'/../autoload.php';
use Wasm\Runtime;
$dir=sys_get_temp_dir().'/wasm-php-interpreted-'.bin2hex(random_bytes(8));
mkdir($dir);
try{
	$path=$dir.'/add.wasm';
	file_put_contents($path,hex2bin('0061736d0100000001070160027f7f017f030201000707010361646400000a09010700200020016a0b'));
	$before=scandir($dir);
	foreach([new Runtime(),new Runtime(null)]as$runtime){
		$module=$runtime->load($path);
		if($module->invoke('add',[10,20])!==30){
			throw new RuntimeException('Wrong result');
		}
		if(scandir($dir)!==$before){
			throw new RuntimeException('Unexpected file');
		}
	}
	$aot=(new Runtime($dir.'/cache'))->load($path);
	if($aot->invoke('add',[10,20])!==30){
		throw new RuntimeException('AOT regression');
	}
	echo"Interpreter smoke test passed\n";
}finally{
	foreach(glob($dir.'/cache/*')?:[]as$file){
		unlink($file);
	}
	if(is_dir($dir.'/cache')){
		rmdir($dir.'/cache');
	}
	unlink($path);
	rmdir($dir);
}
