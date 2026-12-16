<?php
require __DIR__.'/../autoload.php';
$d=sys_get_temp_dir().'/import-owner-'.bin2hex(random_bytes(6));
mkdir($d);
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$body=fn($s)=>chr(strlen($s)+2)."\0".$s."\x0b";
$build=function($name,$types,$rest)use($d,$sec){
	file_put_contents("$d/$name.wasm","\0asm\1\0\0\0".$sec(1,$types).$rest);
	(new \Wasm\Compiler())->transpile("$d/$name.wasm","$d/$name.php");
	return require"$d/$name.php";
};
try{
	$p=$build('p',"\1\x60\0\1\x7f",$sec(3,"\1\0").$sec(7,"\1\1f\0\0").$sec(10,"\1".$body("\x41\x2a")))();
	foreach([3,7]as$mode){
		$seg="\1".chr($mode).($mode===7?"\x70":"\0")."\1".($mode===7?"\xd2\0\x0b":"\0");
		$init="\x41\0\x41\0\x41";
		$b=$build('b'.$mode,"\1\x60\0\1\x7f",$sec(2,"\1\1m\1f\0\0").$sec(3,"\3\0\0\0").$sec(4,"\1\x70\0\1").$sec(7,"\4\1t\1\0\1r\0\1\1z\0\2\1x\0\3").$sec(9,$seg).$sec(10,"\3".$body("\xd2\0\x14\0").$body($init."\0\xfc\x0c\0\0\x41\0").$body($init."\1\xfc\x0c\0\0\x41\0")))(['m'=>$p->link_exports()]);
		if($b->invoke('r')!==42){
			throw new RuntimeException('Declared imported reference failed');
		}
		if($b->invoke('z')!==0){
			throw new RuntimeException('Zero length init failed');
		}
		try{
			$b->invoke('x');
			throw new RuntimeException('Declarative segment was not empty');
		}catch(\Wasm\TableAccessException$e){
		}
		if($b->link_exports()['t'][0]!==null){
			throw new RuntimeException('Declarative segment modified table');
		}
		echo"Declarative mode $mode: call, empty init, bounds trap, unchanged table passed\n";
	}
}finally{
	foreach(glob("$d/*")as$p){
		unlink($p);
	}rmdir($d);
}
