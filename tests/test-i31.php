<?php
require __DIR__.'/../autoload.php';
$d=sys_get_temp_dir().'/i31-'.bin2hex(random_bytes(6));
mkdir($d);
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$cases=[['\x41\x7f\xfb\x1c\xfb\x1d',-1],['\x41\x7f\xfb\x1c\xfb\x1e',2147483647],['\x41\x01\xfb\x1c\x41\x01\xfb\x1c\xd3',1],['\x41\x01\xfb\x1c\x41\x02\xfb\x1c\xd3',0],['\xd0\x6c\xd0\x6c\xd3',1],['\xd0\x6c\xfb\x1d',null]];
try{
	foreach($cases as$i=>[$raw,$expected]){
		$body="\0".stripcslashes($raw)."\x0b";
		$wasm="\0asm\1\0\0\0".$sec(1,"\1\x60\0\1\x7f").$sec(3,"\1\0").$sec(7,"\1\1f\0\0").$sec(10,"\1".chr(strlen($body)).$body);
		file_put_contents("$d/$i.wasm",$wasm);
		(new \Wasm\Compiler())->transpile("$d/$i.wasm","$d/$i.php");
		$factory=require"$d/$i.php";
		try{
			$v=$factory()->invoke('f');
			if($expected===null||$v!==$expected){
				throw new RuntimeException('Unexpected result '.var_export($v,true));
			}
		}catch(\Wasm\TrapException$e){
			if($expected!==null){
				throw$e;
			}
		}
	}
	echo"i31: 6 cases passed\n";
}finally{
	foreach(glob("$d/*")as$p){
		unlink($p);
	}rmdir($d);
}
