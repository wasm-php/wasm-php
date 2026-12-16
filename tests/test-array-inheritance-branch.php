<?php
require __DIR__.'/../autoload.php';
$d=sys_get_temp_dir().'/array-inheritance-'.bin2hex(random_bytes(6));
mkdir($d);
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$cases=[];
foreach([0,1,2]as$source){
	foreach([0,1,2]as$target){
		$alloc="\x41\x01\xfb\x07".chr($source);
		foreach([24,25]as$op){
			$branch=$op===24?$source>=$target:$source<$target;
			$cases[]=["\x02\x6e".$alloc."\xfb".chr($op)."\x01\0\x6e".chr($target)."\x1a\x41\0\x0f\x0b\x1a\x41\1",(int)$branch];
		}
	}
}
try{
	foreach($cases as$i=>[$raw,$expected]){
		$body="\0".$raw."\x0b";
		$wasm="\0asm\1\0\0\0".$sec(1,"\4\x50\0\x5e\x7f\1\x50\1\0\x5e\x7f\1\x4f\1\1\x5e\x7f\1\x60\0\1\x7f").$sec(3,"\1\3").$sec(7,"\1\1f\0\0").$sec(10,"\1".chr(strlen($body)).$body);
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
	echo"array inheritance branch: 18 cases passed\n";
}finally{
	foreach(glob("$d/*")as$p){
		unlink($p);
	}rmdir($d);
}
