<?php
require __DIR__.'/../autoload.php';
$d=sys_get_temp_dir().'/gc-boundary-'.bin2hex(random_bytes(6));
mkdir($d);
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$n=0;
$run=function($types,$globals,$expected,$field='fields')use($d,$sec,&$n){
	$i=++$n;
	$p="$d/$i";
	file_put_contents($p.'.wasm',"\0asm\1\0\0\0".$sec(1,$types).$sec(6,$globals).$sec(7,"\1\1g\3\0"));
	try{
		(new \Wasm\Compiler())->transpile($p.'.wasm',$p.'.php');
		if($expected===false){
			throw new RuntimeException("Invalid case $i accepted");
		}
		$f=require$p.'.php';
		$v=$f()->get_global('g')->$field;
		if($v!==$expected){
			throw new RuntimeException("Case $i: ".var_export($v,true));
		}
	}catch(\Wasm\ValidationException$e){
		if($expected!==false){
			throw$e;
		}
	}
	echo"Case $i passed\n";
};
try{
	foreach([0x78=>255,0x77=>65535]as$t=>$mask){
		$run("\1\x5f\1".chr($t)."\1","\1\x64\0\0\x41\x7f\xfb\0\0\x0b",[$mask]);
		$run("\1\x5e".chr($t)."\1","\1\x64\0\0\x41\x7f\x41\0\xfb\x08\0\2\x0b",[$mask,0],'elements');
	}
	$t="\1\x5f\1\x7e\0";
	$run($t,"\1\x64\0\0\x42".str_repeat("\xff",9)."\0\x42\1\x7c\xfb\0\0\x0b",[PHP_INT_MIN]);
	$run($t,"\1\x64\0\0\x42\x7f\x42\2\x7e\xfb\0\0\x0b",[-2]);
	$run($t,"\1\x64\0\0\x42\0\x42\1\x7d\xfb\0\0\x0b",[-1]);
	$run("\1\x5f\1\x70\0","\1\x64\0\0\xfb\1\0\x0b",[null]);
	$run("\1\x5f\1\x70\0","\1\x64\0\0\xd0\x70\xfb\0\0\x0b",[null]);
	$run("\1\x5f\1\x7f\0","\1\x64\0\0\x23\1\xfb\0\0\x0b",false);
	$run("\1\x5f\1\x7f\0","\2\x7f\1\x41\0\x0b\x64\0\0\x23\0\xfb\0\0\x0b",false);
	$run("\1\x5f\1\x64\x6b\0","\1\x64\0\0\xfb\1\0\x0b",false);
	$run("\1\x4e\1\x5f\1\x63\0\0","\1\x64\0\0\xfb\1\0\x0b",[null]);
	$run("\1\x5f\1\x7f\0","\1\x64\x6b\0\x41\x2a\xfb\0\0\x0b",[42]);
	echo"$n boundary cases passed\n";
}finally{
	foreach(glob("$d/*")as$p){
		unlink($p);
	}rmdir($d);
}
