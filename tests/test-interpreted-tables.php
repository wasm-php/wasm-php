<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\{Runtime,Table};
$dir=sys_get_temp_dir().'/wasm-interp-table-'.bin2hex(random_bytes(8));
mkdir($dir);
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$body=fn($s)=>chr(strlen($s)+2)."\0".$s."\x0b";
$header="\0asm\1\0\0\0".$sec(1,"\1\x60\0\1\x7f");
try{
	foreach([false,true]as$import){
		$binary=$header.($import?$sec(2,"\1\1m\1t\1\x70\1\2\4"):'').$sec(3,"\3\0\0\0").($import?'':$sec(4,"\1\x70\1\2\4")).$sec(7,"\2\1f\0\1\1g\0\2").$sec(9,"\2\0\x41\0\x0b\1\0\1\0\1\0").$sec(10,"\3".$body("\x41\x2a").$body("\x41\0\x11\0\0").$body("\x41\1\x41\0\x41\1\xfc\x0c\1\0\xfc\x0d\1\x41\1\x25\0\xd1\x1a\x41\1\x11\0\0"));
		$path="$dir/test.wasm";
		file_put_contents($path,$binary);
		foreach([null,"$dir/cache"]as$cache){
			$before=scandir($dir);
			$table=new Table(2,4);
			$m=(new Runtime($cache))->load($path,$import?['m'=>['t'=>$table]]:[]);
			if($m->invoke('f')!==42||$m->invoke('g')!==42){
				throw new RuntimeException('Table mismatch');
			}
			if($cache===null&&scandir($dir)!==$before){
				throw new RuntimeException('Unexpected file');
			}
		}
	}
	echo"Interpreted/AOT table parity passed\n";
}finally{
	foreach(glob("$dir/cache/*")?:[]as$p){
		unlink($p);
	}
	if(is_dir("$dir/cache")){
		rmdir("$dir/cache");
	}unlink("$dir/test.wasm");
	rmdir($dir);
}
