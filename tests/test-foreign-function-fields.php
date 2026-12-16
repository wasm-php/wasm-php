<?php
require __DIR__.'/../autoload.php';
$d=sys_get_temp_dir().'/foreign-fields-'.bin2hex(random_bytes(6));
mkdir($d);
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$build=function($name,$types,$rest)use($d,$sec){
	file_put_contents("$d/$name.wasm","\0asm\1\0\0\0".$sec(1,$types).$rest);
	(new \Wasm\Compiler())->transpile("$d/$name.wasm","$d/$name.php");
	return require"$d/$name.php";
};
$body=fn($s)=>chr(strlen($s)+2)."\0".$s."\x0b";
try{
	foreach([false,true]as$array){
		$shape=$array?"\x5e\x64\0\1":"\x5f\1\x64\0\1";
		$types="\2\x60\0\1\x7f".$shape;
		$init="\xd2\0".($array?"\x41\1\xfb\6\1":"\xfb\0\1");
		$provider=$build('p'.(int)$array,$types,$sec(3,"\1\0").$sec(6,"\1\x64\1\0".$init."\x0b").$sec(7,"\1\1g\3\0").$sec(10,"\1".$body("\x41\x2a")))();
		$get=$array?"\x41\0\xfb\x0b\1":"\xfb\2\1\0";
		$consumer=$build('c'.(int)$array,$types,$sec(2,"\1\1m\1g\3\x64\1\0").$sec(3,"\1\0").$sec(7,"\1\1f\0\0").$sec(10,"\1".$body("\x23\0".$get."\x14\0")))(['m'=>$provider->link_exports()]);
		if($consumer->invoke('f')!==42){
			throw new RuntimeException('Foreign function owner lost');
		}
		echo($array?'Array':'Structure')." foreign call passed\n";
	}
}finally{
	foreach(glob("$d/*")as$p){
		unlink($p);
	}rmdir($d);
}
