<?php
require __DIR__.'/../autoload.php';
$d=sys_get_temp_dir().'/gc-owner-'.bin2hex(random_bytes(6));
mkdir($d);
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$body=fn($s)=>chr(strlen($s)+2)."\0".$s."\x0b";
$types="\3\x60\0\1\x7f\x5e\x63\0\1\x60\0\1\x64\1";
$build=function($name,$rest)use($d,$sec,$types){
	file_put_contents("$d/$name.wasm","\0asm\1\0\0\0".$sec(1,$types).$rest);
	(new \Wasm\Compiler())->transpile("$d/$name.wasm","$d/$name.php");
	return require"$d/$name.php";
};
try{
	foreach(['new','init','null','copy']as$mode){
		$seg="\1\5\x63\0\1".($mode==='null'?"\xd0\0":"\xd2\0")."\x0b";
		$ops=$mode==='init'?"\x23\0\x41\0\x41\0\x41\1\xfb\x13\1\0\x23\0":"\x41\0\x41\1\xfb\x0a\1\0";
		$factory=$build('p'.$mode,$sec(3,"\2\0\2").$sec(6,"\1\x64\1\0\x41\1\xfb\7\1\x0b").$sec(7,"\2\1g\0\1\1a\3\0").$sec(9,$seg).$sec(10,"\2".$body("\x41\x2a").$body($ops)));
		$p=$factory();
		$q=$factory();
		$a=$p->invoke('g');
		$b=$q->invoke('g');
		if($a===$b||$a->owner===$b->owner){
			throw new RuntimeException('Instance allocation shared');
		}
		$prefix=$mode==='copy'?"\x23\0\x41\0\x23\1\x41\0\x41\1\xfb\x11\1\1":'';
		$c=$build('c'.$mode,$sec(2,"\2\1m\1a\3\x64\1\0\1m\1b\3\x64\1\0").$sec(3,"\1\0").$sec(7,"\1\1f\0\0").$sec(10,"\1".$body($prefix."\x23\0\x41\0\xfb\x0b\1\x14\0")));
		$consumer=$c(['m'=>['a'=>new \Wasm\GlobalValue($a,false,0x10001,null,$a->owner),'b'=>new \Wasm\GlobalValue($b,false,0x10001,null,$b->owner)]]);
		try{
			$v=$consumer->invoke('f');
			if($mode==='null'||$v!==42){
				throw new RuntimeException('Unexpected call result');
			}
		}catch(\Wasm\TrapException$e){
			if($mode!=='null'){
				throw$e;
			}
		}
		if($mode!=='null'&&$mode!=='copy'&&$a->elements[0]->owner!==$a->owner){
			throw new RuntimeException('Segment lost owner');
		}
		if($mode==='copy'&&$a->elements[0]->owner!==$b->owner){
			throw new RuntimeException('Copy lost owner');
		}
		echo"$mode ownership passed\n";
	}
}finally{
	foreach(glob("$d/*")as$p){
		unlink($p);
	}rmdir($d);
}
