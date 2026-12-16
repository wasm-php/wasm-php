<?php
declare(strict_types=1);
if(($argv[1]??'')==='child'){
	require __DIR__.'/../autoload.php';
	$dir=$argv[2];
	if(is_dir(sys_get_temp_dir())){
		throw new RuntimeException('Temporary directory exists');
	}
	$before=scandir($dir);
	$r=new Wasm\Runtime();
	for($i=0;$i<1000;$i++){
		$m=$r->load($dir.'/add.wasm');
		if($m->invoke('add',[10,20])!==30){
			throw new RuntimeException('Wrong result');
		}
		$ref=WeakReference::create($m);
		unset($m);
		gc_collect_cycles();
		if($ref->get()!==null){
			throw new RuntimeException('Module retained');
		}
	}
	foreach(get_included_files()as$file){
		if(preg_match('~/(Compiler\.php|Emitter\.php)$~',$file)){
			throw new RuntimeException('Compiler/emitter loaded: '.$file);
		}
	}
	if(scandir($dir)!==$before){
		throw new RuntimeException('Directory changed');
	}
	echo"1000 isolated module lifecycles passed\n";
	exit;
}
require __DIR__.'/../autoload.php';
$d=sys_get_temp_dir().'/wasm-isolation-'.bin2hex(random_bytes(8));
mkdir($d,0700);
try{
	file_put_contents($d.'/add.wasm',hex2bin('0061736d0100000001070160027f7f017f030201000707010361646400000a09010700200020016a0b'));
	(new Wasm\Compiler())->transpile($d.'/add.wasm',$d.'/standalone.php');
	$code='$f=require '.var_export($d.'/standalone.php',true);
	$code.='; if($f()->invoke("add",[10,20])!==30 || count(get_included_files())!==2) exit(1); echo "Standalone AOT passed\\n";';
	passthru(escapeshellarg(PHP_BINARY).' -n -r '.escapeshellarg($code),$status);
	if($status!==0){
		throw new RuntimeException('Standalone failed');
	}
	chmod($d.'/add.wasm',0444);
	chmod($d,0555);
	$disabled='file_put_contents,fopen,fwrite,mkdir,rmdir,unlink,rename,copy,touch,chmod,link,symlink,tempnam,tmpfile';
	$cmd=escapeshellarg(PHP_BINARY).' -d '.escapeshellarg('sys_temp_dir='.$d.'/missing').' -d '.escapeshellarg('disable_functions='.$disabled).' '.escapeshellarg(__FILE__).' child '.escapeshellarg($d);
	passthru($cmd,$status);
	if($status!==0){
		throw new RuntimeException('Isolation child failed');
	}
}finally{
	chmod($d,0700);
	foreach(glob($d.'/*')as$f){
		unlink($f);
	}rmdir($d);
}
