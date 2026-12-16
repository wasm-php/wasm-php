<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
$dir=sys_get_temp_dir().'/wasm-coexist-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
function child(array$args):void{
	passthru(implode(' ',array_map('escapeshellarg',$args)),$status);
	if($status!==0){
		throw new RuntimeException('Child failed: '.$status);
	}
}
try{
	$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
	foreach([7,9]as$v){
		$wasm="\0asm\1\0\0\0".$sec(1,"\1\x60\0\1\x7f").$sec(3,"\1\0").$sec(7,"\1\3run\0\0").$sec(10,"\1\4\0\x41".chr($v)."\x0b");
		file_put_contents("$dir/$v.wasm",$wasm);
		(new \Wasm\Compiler())->transpile("$dir/$v.wasm","$dir/$v.php");
		$f=require"$dir/$v.php";
		if($f()->invoke("run")!==$v){
			throw new Exception("Wrong result");
		}
	}
	echo"In-process passed\n";
}finally{
	foreach(glob($dir.'/*')as$p){
		unlink($p);
	}rmdir($dir);
}
$dir=sys_get_temp_dir().'/wasm-tail-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
try{
	$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
	$body=hex2bin('002000047f41e300200041016b12000541070b0b');
	$wasm="\0asm\1\0\0\0".$sec(1,hex2bin('0160017f017f')).$sec(3,"\1\0").$sec(7,"\1\3run\0\0").$sec(10,"\1".chr(strlen($body)).$body);
	file_put_contents("$dir/t.wasm",$wasm);
	(new \Wasm\Compiler())->transpile("$dir/t.wasm","$dir/t.php");
	$factory=require"$dir/t.php";
	$module=$factory();
	if($module->invoke('run',[1000])!==7){
		throw new LogicException('Tail recursion result mismatch');
	}
	echo"Direct tail recursion passed\n";
}finally{
	foreach(glob($dir.'/*')as$p){
		unlink($p);
	}rmdir($dir);
}
