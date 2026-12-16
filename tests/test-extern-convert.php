<?php
require __DIR__.'/../autoload.php';
require_once __DIR__."/../src/Runtime/runtime.php";
$d=sys_get_temp_dir().'/extern-'.bin2hex(random_bytes(6));
mkdir($d);
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$o=new stdClass();
$cases=[
	['\xd0\x6f\xfb\x1a\xd1',0x7f,[],[],1],
	['\xd0\x6e\xfb\x1b\xd1',0x7f,[],[],1],
	['\x20\x00\xfb\x1a\xfb\x1b',0x6f,[0x6f],[$o],$o],
	['\x20\x00\xfb\x1a\xfb\x14\x6e',0x7f,[0x6f],[$o],1],
	['\x20\x00\xfb\x1a\xfb\x14\x6d',0x7f,[0x6f],[$o],0],
	['\x41\x07\xfb\x1c\xfb\x1b\xfb\x1a\xfb\x16\x6c\xfb\x1d',0x7f,[],[],7],
	['\x41\x07\xfb\x1c\xfb\x1b',"\x64\x6f",[],[],new \Wasm\I31Ref(7)],
	['\x41\x00\xfb\x1a',0x6e,[],[],false],
	['\xd0\x70\xfb\x1b',0x6f,[],[],false],
	['\x20\x00\xfb\x1a\xfb\x1b',0x6f,[0x6f],[null],null],
];
try{
	foreach($cases as$i=>[$raw,$result,$params,$args,$expected]){
		$body="\0".stripcslashes($raw)."\x0b";
		$type="\1\x60".chr(count($params)).implode('',array_map('chr',$params))."\1".(is_int($result)?chr($result):$result);
		$wasm="\0asm\1\0\0\0".$sec(1,$type).$sec(3,"\1\0").$sec(7,"\1\1f\0\0").$sec(10,"\1".chr(strlen($body)).$body);
		file_put_contents("$d/$i.wasm",$wasm);
		try{
			(new \Wasm\Compiler())->transpile("$d/$i.wasm","$d/$i.php");
		}catch(\Wasm\Compiler\ValidationException$e){
			if($expected===false){
				continue;
			}
			throw$e;
		}
		if($expected===false){
			throw new RuntimeException('Invalid case accepted '.$i);
		}
		$factory=require"$d/$i.php";
		$v=$factory()->invoke('f',$args);
		if($expected instanceof \Wasm\I31Ref?!($v instanceof \Wasm\I31Ref&&$v->bits===$expected->bits):$v!==$expected){
			throw new RuntimeException('Unexpected result case '.$i);
		}
	}
	echo'extern conversions: '.count($cases)." cases passed\n";
}finally{
	foreach(glob("$d/*")as$p){
		unlink($p);
	}rmdir($d);
}
