<?php
require __DIR__.'/../autoload.php';
$d=sys_get_temp_dir().'/brcast-'.bin2hex(random_bytes(6));
mkdir($d);
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$cases=[];
foreach([24,25]as$op){
	foreach([false,true]as$nullable){
		foreach(['i31','null','struct']as$kind){
			$ref=match($kind){
				'i31'=>"\x41\x07\xfb\x1c",'null'=>"\xd0\x6e",'struct'=>"\xfb\x01\x00",
			};
			$match=$kind==='i31'||($kind==='null'&&$nullable);
			$branch=$op===24?$match:!$match;
			$cases[]=["\x02\x6e".$ref."\xfb".chr($op).chr($nullable?3:1)."\0\x6e\x6c\x1a\x41\x00\x0f\x0b\x1a\x41\x01",(int)$branch];
		}
	}
}
$cases[]=["\x02\x6e\x41\x07\xfb\x1c\xfb\x19\x01\x00\x6e\x6c\xfb\x1d\x0f\x0b\x1a\x41\x00",7];
foreach(["\xfb\x18\x04\x00\x6e\x6c","\xfb\x18\x01\x02\x6e\x6c","\xfb\x18\x01\x00\x6c\x6e","\x1a\x41\x00\xfb\x18\x01\x00\x6e\x6c"]as$bad){
	$cases[]=["\x02\x6e\xd0\x6e".$bad."\x0b\x1a\x41\x00",null];
}
$cases[]=["\x02\x7f\xd0\x6e\xfb\x18\x01\x00\x6e\x6c\x1a\x41\x00\x0b",null];
try{
	foreach($cases as$i=>[$raw,$expected]){
		$body="\0".$raw."\x0b";
		$wasm="\0asm\1\0\0\0".$sec(1,"\2\x5f\1\x7f\1\x60\0\1\x7f").$sec(3,"\1\1").$sec(7,"\1\1f\0\0").$sec(10,"\1".chr(strlen($body)).$body);
		file_put_contents("$d/$i.wasm",$wasm);
		try{
			(new \Wasm\Compiler())->transpile("$d/$i.wasm","$d/$i.php");
		}catch(\Wasm\ValidationException|\Wasm\DecodeException$e){
			if($expected===null){
				continue;
			}
			throw$e;
		}
		if($expected===null){
			throw new RuntimeException("Invalid case $i accepted");
		}
		$factory=require"$d/$i.php";
		$v=$factory()->invoke('f');
		if($v!==$expected){
			throw new RuntimeException("Case $i: unexpected result $v");
		}
	}
	echo'branch cast: '.count($cases)." cases passed\n";
}finally{
	foreach(glob("$d/*")as$p){
		unlink($p);
	}rmdir($d);
}
