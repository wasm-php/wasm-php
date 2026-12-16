<?php
require __DIR__.'/../autoload.php';
$d=sys_get_temp_dir().'/i31-'.bin2hex(random_bytes(6));
mkdir($d);
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$cases=[['\x41\x00\x41\x02\xfb\x09\x00\x00\x41\x01\xfb\x0b\x00',42],['\x41\x02\xfb\x07\x00\x22\x00\x41\x00\x41\x04\x41\x01\xfb\x12\x00\x00\x20\x00\x41\x00\xfb\x0b\x00',42],['\x41\x01\x41\x02\xfb\x09\x00\x00\x41\x00\xfb\x0b\x00',null],['\xfc\x09\x00\x41\x00\x41\x01\xfb\x09\x00\x00\x41\x00\xfb\x0b\x00',null]];
try{
	foreach($cases as$i=>[$raw,$expected]){
		$body="\1\1\x63\0".stripcslashes($raw)."\x0b";
		$wasm="\0asm\1\0\0\0".$sec(1,"\2\x5e\x7f\1\x60\0\1\x7f").$sec(3,"\1\1").$sec(7,"\1\1f\0\0").$sec(12,"\1").$sec(10,"\1".chr(strlen($body)).$body).$sec(11,"\1\1\x08".pack("V2",7,42));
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
	echo"data array: 4 cases passed\n";
}finally{
	foreach(glob("$d/*")as$p){
		unlink($p);
	}rmdir($d);
}
