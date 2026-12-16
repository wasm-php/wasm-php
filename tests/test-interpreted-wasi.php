<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\{Runtime,Wasi};
$dir=sys_get_temp_dir().'/wasm-wasi-parity-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
try{
	$bytes=base64_decode('AGFzbQEAAAABNwhgAn9/AX9gAX8AYAR/f39/AX9gCX9/f39/fn5/fwF/YAR/fn9/AX9gAX8Bf2ADf35/AX9gAAAC7QIKFndhc2lfc25hcHNob3RfcHJldmlldzEOYXJnc19zaXplc19nZXQAABZ3YXNpX3NuYXBzaG90X3ByZXZpZXcxCXByb2NfZXhpdAABFndhc2lfc25hcHNob3RfcHJldmlldzERZW52aXJvbl9zaXplc19nZXQAABZ3YXNpX3NuYXBzaG90X3ByZXZpZXcxB2ZkX3JlYWQAAhZ3YXNpX3NuYXBzaG90X3ByZXZpZXcxCXBhdGhfb3BlbgADFndhc2lfc25hcHNob3RfcHJldmlldzEIZmRfd3JpdGUAAhZ3YXNpX3NuYXBzaG90X3ByZXZpZXcxB2ZkX3NlZWsABBZ3YXNpX3NuYXBzaG90X3ByZXZpZXcxCGZkX2Nsb3NlAAUWd2FzaV9zbmFwc2hvdF9wcmV2aWV3MQ5jbG9ja190aW1lX2dldAAGFndhc2lfc25hcHNob3RfcHJldmlldzELcG9sbF9vbmVvZmYAAgMCAQcFAwEAAgYIAX8BQZCIBAsHEwIGbWVtb3J5AgAGX3N0YXJ0AAoKjQUBigUBAn8jgICAgABBgAFrIgAkgICAgAAgAEEDNgJYIAAgAEHcAGo2AlQgAEEwaiIBQgA3AwAgAEHIAGpCADcDACAAQcAAakIANwMAIABBKGpCADcDACAAQThqQsCEPTcDACABQQE2AgAgAEIqNwMgAkACQCAAQfwAaiAAQfgAahCAgICAAA0AIAAoAnxBAkYNAQtBARCBgICAAAsCQAJAIABB/ABqIABB+ABqEIKAgIAADQAgACgCfEEBRg0BC0ECEIGAgIAACwJAAkBBACAAQdQAakEBIABB8ABqEIOAgIAADQAgACgCcEEDRg0BC0EDEIGAgIAACwJAQQNBAEGAiICAAEEDQQFCxgBCAEEAIABB9ABqEISAgIAARQ0AQQQQgYCAgAALAkACQCAAKAJ0IABB1ABqQQEgAEHwAGoQhYCAgAANACAAKAJwQQNGDQELQQUQgYCAgAALAkACQCAAKAJ0QgBBACAAQegAahCGgICAAA0AIAApA2hQDQELQQYQgYCAgAALIABBADoAXAJAAkAgACgCdCAAQdQAakEBIABB8ABqEIOAgIAADQAgACgCcEEDRw0AIAAtAFxB/wFxQeEARg0BC0EHEIGAgIAACwJAIAAoAnQQh4CAgABFDQBBCBCBgICAAAsCQAJAQQFCACAAQeAAahCIgICAAA0AIAApA2BCAFINAQtBCRCBgICAAAsCQAJAIABBIGogAEEBIABB8ABqEImAgIAADQAgACgCcEEBRw0AIAAtAABB/wFxQSpGDQELQQoQgYCAgAALAkACQEEBIABB1ABqQQEgAEHwAGoQhYCAgAANACAAKAJwQQNGDQELQQsQgYCAgAALIABBgAFqJICAgIAACwsLAQBBgAgLBG91dAA=',true);
	file_put_contents("$dir/app.wasm",$bytes);
	foreach([null,"$dir/cache"]as$cache){
		$before=scandir($dir);
		$wasi=new Wasi(['app','arg'],['A'=>'B'],'abc');
		$wasi->mount_files([],true);
		$m=(new Runtime($cache))->load("$dir/app.wasm",$wasi->imports());
		if($m->run_wasi($wasi)!==0||$wasi->get_stdout()!=='abc'){
			throw new Exception('WASI execution failed');
		}
		if($cache===null&&scandir($dir)!==$before){
			throw new Exception('Unexpected file');
		}
	}
	echo"WASI execution passed on both backends\n";
}finally{
	foreach(glob("$dir/cache/*")?:[]as$p){
		unlink($p);
	}
	if(is_dir("$dir/cache")){
		rmdir("$dir/cache");
	}
	foreach(glob("$dir/*")as$p){
		unlink($p);
	}rmdir($dir);
}
