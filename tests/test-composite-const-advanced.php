<?php
require __DIR__.'/../autoload.php';
$d=sys_get_temp_dir().'/gcconst-advanced-'.bin2hex(random_bytes(6));
mkdir($d);
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$build=function($name,$types,$rest)use($d,$sec){
	file_put_contents("$d/$name.wasm","\0asm\1\0\0\0".$sec(1,$types).$rest);
	(new \Wasm\Compiler())->transpile("$d/$name.wasm","$d/$name.php");
	return require"$d/$name.php";
};
$check=function($ok){
	if(!$ok){
		throw new RuntimeException('Advanced constant assertion failed');
	}
};
try{
	$t="\2\x5f\1\x7f\1\x5e\x64\0\1";
	$g="\2\x64\0\0\x41\x14\x41\x16\x6a\xfb\0\0\x0b\x64\1\0\x23\0\x41\2\xfb\6\1\x0b";
	$f=$build('nested',$t,$sec(6,$g).$sec(7,"\2\1s\3\0\1a\3\1"));
	$a=$f();
	$b=$f();
	$check($a->get_global('s')->fields[0]===42);
	$check($a->get_global('a')->elements[0]===$a->get_global('s'));
	$check($a->get_global('a')->elements[1]===$a->get_global('s'));
	$check($a->get_global('s')!==$b->get_global('s'));
	$f=$build('imported',$t,$sec(2,"\1\1m\1s\3\x64\0\0").$sec(6,"\1\x64\1\0\x23\0\x41\1\xfb\6\1\x0b").$sec(7,"\1\1a\3\1"));
	$check($f(['m'=>$a->link_exports()])->get_global('a')->elements[0]===$a->get_global('s'));
	$t="\2\x60\0\1\x7f\x5f\1\x64\0\0";
	$body="\0\x41\x2a\x0b";
	$body2="\0\x23\0\xfb\2\1\0\x14\0\x0b";
	$f=$build('fun',$t,$sec(3,"\2\0\0").$sec(6,"\1\x64\1\0\xd2\0\xfb\0\1\x0b").$sec(7,"\1\1f\0\1").$sec(10,"\2".chr(strlen($body)).$body.chr(strlen($body2)).$body2));
	$check($f()->invoke('f')===42);
	foreach(["\xd2\x01\xfb\0\1","\x41\1\x42\1\x6a\xfb\0\1"]as$i=>$init){
		try{
			$build('bad'.$i,$t,$sec(3,"\1\0").$sec(6,"\1\x64\1\0".$init."\x0b").$sec(10,"\1".chr(strlen($body)).$body));
			throw new RuntimeException('Invalid initializer accepted');
		}catch(\Wasm\ValidationException$e){
		}
	}
	echo"Advanced composite constants: 8 assertions passed\n";
}finally{
	foreach(glob("$d/*")as$p){
		unlink($p);
	}rmdir($d);
}
