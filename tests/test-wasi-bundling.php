<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
$dir=sys_get_temp_dir().'/wasm-wasi-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
try{
	$compiler=new \Wasm\Compiler();
	$compiler->transpile_bytes(base64_decode('AGFzbQEAAAABBwFgAn9/AX8DAgEABwcBA2FkZAAACgkBBwAgACABags=',true),"$dir/math.php");
	if(!is_file("$dir/runtime.php")||file_exists("$dir/wasi.php")){
		throw new Exception("Unexpected shared files");
	}
	$compiler->transpile_bytes(base64_decode('AGFzbQEAAAABNwhgAn9/AX9gAX8AYAR/f39/AX9gCX9/f39/fn5/fwF/YAR/fn9/AX9gAX8Bf2ADf35/AX9gAAAC7QIKFndhc2lfc25hcHNob3RfcHJldmlldzEOYXJnc19zaXplc19nZXQAABZ3YXNpX3NuYXBzaG90X3ByZXZpZXcxCXByb2NfZXhpdAABFndhc2lfc25hcHNob3RfcHJldmlldzERZW52aXJvbl9zaXplc19nZXQAABZ3YXNpX3NuYXBzaG90X3ByZXZpZXcxB2ZkX3JlYWQAAhZ3YXNpX3NuYXBzaG90X3ByZXZpZXcxCXBhdGhfb3BlbgADFndhc2lfc25hcHNob3RfcHJldmlldzEIZmRfd3JpdGUAAhZ3YXNpX3NuYXBzaG90X3ByZXZpZXcxB2ZkX3NlZWsABBZ3YXNpX3NuYXBzaG90X3ByZXZpZXcxCGZkX2Nsb3NlAAUWd2FzaV9zbmFwc2hvdF9wcmV2aWV3MQ5jbG9ja190aW1lX2dldAAGFndhc2lfc25hcHNob3RfcHJldmlldzELcG9sbF9vbmVvZmYAAgMCAQcFAwEAAgYIAX8BQZCIBAsHEwIGbWVtb3J5AgAGX3N0YXJ0AAoKjQUBigUBAn8jgICAgABBgAFrIgAkgICAgAAgAEEDNgJYIAAgAEHcAGo2AlQgAEEwaiIBQgA3AwAgAEHIAGpCADcDACAAQcAAakIANwMAIABBKGpCADcDACAAQThqQsCEPTcDACABQQE2AgAgAEIqNwMgAkACQCAAQfwAaiAAQfgAahCAgICAAA0AIAAoAnxBAkYNAQtBARCBgICAAAsCQAJAIABB/ABqIABB+ABqEIKAgIAADQAgACgCfEEBRg0BC0ECEIGAgIAACwJAAkBBACAAQdQAakEBIABB8ABqEIOAgIAADQAgACgCcEEDRg0BC0EDEIGAgIAACwJAQQNBAEGAiICAAEEDQQFCxgBCAEEAIABB9ABqEISAgIAARQ0AQQQQgYCAgAALAkACQCAAKAJ0IABB1ABqQQEgAEHwAGoQhYCAgAANACAAKAJwQQNGDQELQQUQgYCAgAALAkACQCAAKAJ0QgBBACAAQegAahCGgICAAA0AIAApA2hQDQELQQYQgYCAgAALIABBADoAXAJAAkAgACgCdCAAQdQAakEBIABB8ABqEIOAgIAADQAgACgCcEEDRw0AIAAtAFxB/wFxQeEARg0BC0EHEIGAgIAACwJAIAAoAnQQh4CAgABFDQBBCBCBgICAAAsCQAJAQQFCACAAQeAAahCIgICAAA0AIAApA2BCAFINAQtBCRCBgICAAAsCQAJAIABBIGogAEEBIABB8ABqEImAgIAADQAgACgCcEEBRw0AIAAtAABB/wFxQSpGDQELQQoQgYCAgAALAkACQEEBIABB1ABqQQEgAEHwAGoQhYCAgAANACAAKAJwQQNGDQELQQsQgYCAgAALIABBgAFqJICAgIAACwsLAQBBgAgLBG91dAA=',true),"$dir/app.php");
	if(file_get_contents("$dir/wasi.php")!==file_get_contents(__DIR__.'/../src/Runtime/wasi.php')){
		throw new Exception('WASI source transformed');
	}
	foreach(['math','app']as$first){
		$code='<?php $dir='.var_export($dir,true).'; $first='.var_export($first,true).';'.<<<'CODE'

$a=require "$dir/$first.php";
if(class_exists('Wasm\\Wasi',false)!==($first==='app')) throw new Exception('Incorrect adapter inclusion');
$b=require "$dir/".($first==='math'?'app':'math').'.php';
$factory=$first==='app'?$a:$b;
$math=$first==='math'?$a:$b;
if($math()->invoke('add',[2,3])!==5) throw new Exception('Math failed');
$wasi=new \Wasm\Wasi(['app','arg'],['A'=>'B'],'abc');
$wasi->mount_files([],true);
$m=$factory($wasi->imports());
if($m->run_wasi($wasi)!==0 || $wasi->get_stdout()!=='abc') throw new Exception('WASI execution failed');
require "$dir/app.php";
if(class_exists('Memory',false)||class_exists('Wasi',false)) throw new Exception('GlobalValue helper leaked');
CODE;
		file_put_contents("$dir/run.php",$code);
		passthru(escapeshellarg(PHP_BINARY).' -n '.escapeshellarg("$dir/run.php"),$status);
		if($status!==0){
			throw new Exception('WASI coexistence failed');
		}
	}
	echo"Optional WASI bundling and both load orders passed\n";
}finally{
	foreach(glob("$dir/*")as$p){
		unlink($p);
	}rmdir($dir);
}
