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
	foreach([false,true]as$array){
		$types="\2\x60\0\1\x7f".($array?"\x5e\x64\0\1":"\x5f\1\x64\0\1");
		$init="\xd2\0".($array?"\x41\1\xfb\6\1":"\xfb\0\1");
		$b=$build('b'.(int)$array,$types,$sec(2,"\1\1m\1f\0\0").$sec(6,"\1\x64\1\0".$init."\x0b").$sec(7,"\2\1f\0\0\1g\3\0"))(['m'=>$p->link_exports()]);
		$ref=$b->link_exports()['f'];
		if($ref->owner!==$p->link_exports()['f']->owner||$ref->index!==0){
			throw new RuntimeException('Re-export lost original identity');
		}
		$g=$b->get_global('g');
		$stored=$array?$g->elements[0]:$g->fields[0];
		if($stored->owner!==$p->link_exports()['f']->owner||$stored->index!==0){
			throw new RuntimeException('Initializer lost original identity');
		}
		$get=$array?"\x41\0\xfb\x0b\1":"\xfb\2\1\0";
		$c=$build('c'.(int)$array,$types,$sec(2,"\2\1m\1f\0\0\1m\1g\3\x64\1\0").$sec(3,"\1\0").$sec(7,"\2\1f\0\0\1r\0\1").$sec(10,"\1".$body("\x23\0".$get."\x14\0")))(['m'=>$b->link_exports()]);
		if($c->link_exports()['f']->owner!==$p->link_exports()['f']->owner||$c->invoke('r')!==42){
			throw new RuntimeException('Transitive ownership failed');
		}
		echo($array?'Array':'Structure')." imported identity passed\n";
	}
}finally{
	foreach(glob("$d/*")as$p){
		unlink($p);
	}rmdir($d);
}
