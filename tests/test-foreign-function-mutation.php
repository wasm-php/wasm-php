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
		foreach($array?["get","set","fill","copy","tail"]:["get","set","tail"]as$mode){
			$shape=$array?"\x5e\x64\0\1":"\x5f\1\x64\0\1";
			$types="\2\x60\0\1\x7f".$shape;
			$init="\xd2\0".($array?"\x41\1\xfb\6\1":"\xfb\0\1");
			$provider=$build('p'.(int)$array.$mode,$types,$sec(3,"\1\0").$sec(6,"\1\x64\1\0".$init."\x0b").$sec(7,"\1\1g\3\0").$sec(10,"\1".$body("\x41\x2a")))();
			$get=$array?"\x41\0\xfb\x0b\1":"\xfb\2\1\0";
			$prefix='';
			$expected=42;
			if($mode==='set'){
				$prefix="\x23\0".($array?"\x41\0":'')."\xd2\0".($array?"\xfb\x0e\1":"\xfb\5\1\0");
				$expected=17;
			}
			if($mode==='fill'){
				$prefix="\x23\0\x41\0\xd2\0\x41\1\xfb\x10\1";
				$expected=17;
			}
			if($mode==='copy'){
				$prefix="\x23\0\x41\0\x23\0\x41\0\x41\1\xfb\x11\1\1";
			}
			$consumer=$build('c'.(int)$array.$mode,$types,$sec(2,"\1\1m\1g\3\x64\1\0").$sec(3,"\2\0\0").$sec(7,"\2\1f\0\1\1h\0\0").$sec(10,"\2".$body("\x41\x11").$body($prefix."\x23\0".$get.($mode==='tail'?"\x15\0":"\x14\0"))))(['m'=>$provider->link_exports()]);
			if($consumer->invoke('f')!==$expected){
				throw new RuntimeException('Foreign function owner lost');
			}
			echo($array?'Array':'Structure')." $mode foreign call passed\n";
		}
	}
}finally{
	foreach(glob("$d/*")as$p){
		unlink($p);
	}rmdir($d);
}
