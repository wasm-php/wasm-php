<?php
require __DIR__.'/../autoload.php';
$d=sys_get_temp_dir().'/gcsub-'.bin2hex(random_bytes(6));
mkdir($d);
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$build=function($name,$types)use($d,$sec){
	file_put_contents("$d/$name.wasm","\0asm\1\0\0\0".$sec(1,$types));
	(new \Wasm\Compiler())->transpile("$d/$name.wasm","$d/$name.php");
	$f=require"$d/$name.php";
	return(new ReflectionProperty(\Wasm\Module::class,"module"))->getValue($f());
};
$count=0;
$check=function($actual,$expected)use(&$count){
	if($actual!==$expected){
		throw new RuntimeException('Subtype assertion '.($count+1));
	}
	$count++;
};
try{
	foreach([false,true]as$array){
		$t=$array?"\x5e\x7f\0":"\x5f\1\x7f\0";
		$chain="\x50\0".$t."\x50\1\0".$t."\x4f\1\1".$t;
		$a=$build('a'.(int)$array,"\3".$chain);
		$b=$build('b'.(int)$array,"\4\x60\0\0\x50\0".$t."\x50\1\1".$t."\x4f\1\2".$t);
		$check($a->matches_indexed_type(0x10002,$b,0x10001),true);
		$check($a->matches_indexed_type(0x10002,$b,0x10002),true);
		$check($a->matches_indexed_type(0x10000,$b,0x10003),false);
		$check($a->matches_indexed_type(0x20002,$b,0x10001),false);
		$check($a->matches_indexed_type(0x10002,$b,0x20001),true);
		$check($a->composite_abstract_subtype(0x10002,0x6e),true);
		$check($a->composite_abstract_subtype(0x20002,0x16e),false);
		$check($a->composite_abstract_subtype(0x10002,0x1006e),false);
	}
	$a=$build('recA',"\1\x4e\2\x5f\1\x63\1\0\x5e\x63\0\0");
	$b=$build('recB',"\2\x60\0\0\x4e\2\x5f\1\x63\2\0\x5e\x63\1\0");
	$c=$build('recC',"\1\x4e\2\x5f\1\x63\1\0\x5e\x63\0\1");
	$check($a->matches_indexed_type(0x10000,$b,0x10001),true);
	$check($a->matches_indexed_type(0x10001,$b,0x10002),true);
	$check($a->matches_indexed_type(0x10000,$c,0x10000),false);
	$check($a->matches_indexed_type(0x10001,$c,0x10001),false);
	echo"Composite subtype checks: $count passed\n";
}finally{
	foreach(glob("$d/*")as$p){
		unlink($p);
	}rmdir($d);
}
