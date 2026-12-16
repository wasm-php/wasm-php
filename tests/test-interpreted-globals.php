<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\{Runtime,GlobalValue,Memory};
$dir=sys_get_temp_dir().'/wasm-interp-globals-'.bin2hex(random_bytes(8));
mkdir($dir);
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
try{
	$path="$dir/test.wasm";
	$binary="\0asm\1\0\0\0".$sec(1,"\1\x60\0\1\x7f").$sec(2,"\2\1m\1g\3\x7f\0\1m\1b\2\0\1").$sec(3,"\1\0").$sec(6,"\1\x7f\1\x23\0\x41\2\x6a\x0b").$sec(7,"\2\1f\0\0\1g\3\1").$sec(10,"\1\x0b\0\x23\1\x41\1\x6a\x24\1\x23\1\x0b").$sec(11,"\1\0\x23\0\x0b\3abc");
	file_put_contents($path,$binary);
	foreach([null,"$dir/cache"]as$cache){
		$memory=new Memory(1,1);
		$global=new GlobalValue(10,false);
		$before=scandir($dir);
		$m=(new Runtime($cache))->load($path,['m'=>['g'=>$global,'b'=>$memory]]);
		if($m->get_global('g')!==12||$m->invoke('f')!==13||$m->get_global('g')!==13||$memory->read(10,3)!=='abc'){
			throw new RuntimeException('GlobalValue/memory mismatch');
		}
		$m->set_global('g',20);
		if($m->invoke('f')!==21){
			throw new RuntimeException('GlobalValue mutation mismatch');
		}
		if($cache===null&&scandir($dir)!==$before){
			throw new RuntimeException('Unexpected file');
		}
	}
	echo"Interpreted/AOT global and imported memory parity passed\n";
}finally{
	foreach(glob("$dir/cache/*")?:[]as$p){
		unlink($p);
	}
	if(is_dir("$dir/cache")){
		rmdir("$dir/cache");
	}unlink($path);
	rmdir($dir);
}
