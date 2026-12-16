<?php
require __DIR__.'/../autoload.php';
$d=sys_get_temp_dir().'/gcconst-'.bin2hex(random_bytes(6));
mkdir($d);
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$cases=[
	['\x5f\x01\x7f\x01','\x64\x00','\x41\x2a\xfb\x00\x00','\xfb\x02\x00\x00',42],
	['\x5f\x01\x7f\x01','\x6b','\xfb\x01\x00','\xfb\x16\x00\xfb\x02\x00\x00',0],
	['\x5e\x7f\x01','\x64\x00','\x41\x2a\x41\x03\xfb\x06\x00','\x41\x01\xfb\x0b\x00',42],
	['\x5e\x7f\x01','\x64\x00','\x41\x03\xfb\x07\x00','\x41\x01\xfb\x0b\x00',0],
	['\x5e\x7f\x01','\x64\x00','\x41\x01\x41\x02\xfb\x08\x00\x02','\x41\x01\xfb\x0b\x00',2],
	['\x5f\x01\x78\x01','\x64\x00','\x41\x7f\xfb\x00\x00','\xfb\x04\x00\x00',255],
	['\x5f\x01\x7f\x01','\x64\x00','\xfb\x00\x00','',null],
	['\x5e\x64\x6c\x01','\x64\x00','\x41\x01\xfb\x07\x00','',null],
];
try{
	foreach($cases as$i=>[$t,$g,$init,$ops,$expected]){
		$body="\x00\x23\x00".stripcslashes($ops)."\x0b";
		$wasm="\x00asm\x01\x00\x00\x00".$sec(1,"\x02".stripcslashes($t)."\x60\x00\x01\x7f").$sec(3,"\x01\x01").$sec(6,"\x01".stripcslashes($g)."\x00".stripcslashes($init)."\x0b").$sec(7,"\x01\x01f\x00\x00").$sec(10,"\x01".chr(strlen($body)).$body);
		file_put_contents("$d/$i.wasm",$wasm);
		try{
			(new \Wasm\Compiler())->transpile("$d/$i.wasm","$d/$i.php");
			if($expected===null){
				throw new RuntimeException('Invalid initializer accepted');
			}
			$factory=require"$d/$i.php";
			$v=$factory()->invoke('f');
			if($v!==$expected){
				throw new RuntimeException("Case $i: unexpected result ".var_export($v,true));
			}
		}catch(\Wasm\ValidationException$e){
			if($expected!==null){
				throw$e;
			}
		}
	}
	echo"Composite constants: 8 cases passed\n";
}finally{
	foreach(glob("$d/*")as$p){
		unlink($p);
	}rmdir($d);
}
