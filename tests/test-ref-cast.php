<?php
require __DIR__.'/../autoload.php';
$d=sys_get_temp_dir().'/i31-'.bin2hex(random_bytes(6));
mkdir($d);
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$cases=[['\xfb\x01\x00\xfb\x14\x00',1],['\xfb\x01\x00\xfb\x14\x01',0],['\xfb\x01\x00\xfb\x16\x00\xfb\x02\x00\x00',0],['\x41\x02\xfb\x07\x02\xfb\x14\x02',1],['\x41\x02\xfb\x07\x02\xfb\x14\x00',0],['\x41\x01\xfb\x1c\xfb\x14\x6c',1],['\x41\x01\xfb\x1c\xfb\x14\x6a',0],['\xd0\x6e\xfb\x14\x6c',0],['\xd0\x6e\xfb\x15\x6c',1],['\x41\x07\xfb\x1c\xfb\x16\x6c\xfb\x1d',7],['\x41\x01\xfb\x1c\xfb\x16\x6a\x1a\x41\x00',null],['\xd0\x6e\xfb\x17\x6c\xd1',1],['\xd0\x6e\xfb\x16\x6c\x1a\x41\x00',null]];
try{
	foreach($cases as$i=>[$raw,$expected]){
		$body="\0".stripcslashes($raw)."\x0b";
		$wasm="\0asm\1\0\0\0".$sec(1,"\4\x5f\1\x7f\1\x5f\1\x7e\1\x5e\x7f\1\x60\0\1\x7f").$sec(3,"\1\3").$sec(7,"\1\1f\0\0").$sec(10,"\1".chr(strlen($body)).$body);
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
	echo"ref cast: 13 cases passed\n";
}finally{
	foreach(glob("$d/*")as$p){
		unlink($p);
	}rmdir($d);
}
