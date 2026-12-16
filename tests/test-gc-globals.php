<?php
require __DIR__.'/../autoload.php';
$d=sys_get_temp_dir().'/gcglobal-'.bin2hex(random_bytes(6));
mkdir($d);
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
try{
	foreach([["\x6c\0\x41\x7f\xfb\x1c\x0b",-1],["\x64\x6c\0\x41\x05\xfb\x1c\x0b",5],["\x6c\0\xd0\x6c\x0b",null]]as$i=>[$g,$expected]){
		$body="\0\x23\0\xfb\x1d\x0b";
		$wasm="\0asm\1\0\0\0".$sec(1,"\1\x60\0\1\x7f").$sec(3,"\1\0").$sec(6,"\1".$g).$sec(7,"\1\1f\0\0").$sec(10,"\1".chr(strlen($body)).$body);
		file_put_contents("$d/$i.wasm",$wasm);
		(new \Wasm\Compiler())->transpile("$d/$i.wasm","$d/$i.php");
		$factory=require"$d/$i.php";
		try{
			$v=$factory()->invoke('f');
			if($expected===null||$v!==$expected){
				throw new RuntimeException('Unexpected result');
			}
		}catch(\Wasm\TrapException$e){
			if($expected!==null){
				throw$e;
			}
		}
	}
	echo"GC globals: 3 cases passed\n";
}finally{
	foreach(glob("$d/*")as$p){
		unlink($p);
	}rmdir($d);
}
