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
	foreach([0,1,4,5]as$mode){
		$active=($mode&1)===0;
		$expr=$mode>=4;
		$seg="\1".chr($mode).($active?"\x41\0\x0b":($expr?"\x70":"\0"))."\1".($expr?"\xd2\0\x0b":"\0");
		$init=$active?'':"\x41\0\x41\0\x41\1\xfc\x0c\0\0";
		$b=$build('b'.$mode,"\1\x60\0\1\x7f",$sec(2,"\1\1m\1f\0\0").$sec(3,"\1\0").$sec(4,"\1\x70\0\1").$sec(7,"\2\1t\1\0\1r\0\1").$sec(9,$seg).$sec(10,"\1".$body($init."\x41\0\x11\0\0")))(['m'=>$p->link_exports()]);
		if($b->invoke('r')!==42){
			throw new RuntimeException('Indirect call failed');
		}
		$ref=$b->link_exports()['t'][0];
		$original=$p->link_exports()['f'];
		if($ref->owner!==$original->owner||$ref->index!==$original->index){
			throw new RuntimeException('Table lost original owner');
		}
		$c=$build('c'.$mode,"\1\x60\0\1\x7f",$sec(2,"\1\1m\1t\1\x70\0\1").$sec(3,"\1\0").$sec(7,"\1\1r\0\0").$sec(10,"\1".$body("\x41\0\x11\0\0")))(['m'=>$b->link_exports()]);
		if($c->invoke('r')!==42){
			throw new RuntimeException('Transitive table call failed');
		}
		echo"Element mode $mode ownership passed\n";
	}
}finally{
	foreach(glob("$d/*")as$p){
		unlink($p);
	}rmdir($d);
}
