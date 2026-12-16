<?php
require __DIR__.'/../autoload.php';
$d=sys_get_temp_dir().'/gctransport-'.bin2hex(random_bytes(6));
mkdir($d);
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$build=function($name,$types,$rest)use($d,$sec){
	file_put_contents("$d/$name.wasm","\0asm\1\0\0\0".$sec(1,$types).$rest);
	(new \Wasm\Compiler())->transpile("$d/$name.wasm","$d/$name.php");
	return require"$d/$name.php";
};
try{
	foreach([false,true]as$array){
		$t=$array?"\x5e\x7f\1":"\x5f\1\x7f\1";
		$body="\0\x41\x2a".($array?"\x41\1\xfb\x06\0":"\xfb\0\0")."\x0b";
		$identity="\0\x20\0\x0b";
		$a=$build('a'.(int)$array,"\3".$t."\x60\0\1\x64\0\x60\1\x63\0\1\x63\0",$sec(3,"\2\1\2").$sec(7,"\2\1n\0\0\1f\0\1").$sec(10,"\2".chr(strlen($body)).$body.chr(strlen($identity)).$identity));
		$m=$a();
		$v=$m->invoke('n');
		if($m->invoke('f',[$v])!==$v){
			throw new RuntimeException('Local identity');
		}
		$b=$build('b'.(int)$array,"\3\x60\0\0".$t."\x60\1\x63\1\1\x63\1",$sec(2,"\1\1m\1f\0\2").$sec(3,"\1\2").$sec(7,"\1\1f\0\1").$sec(10,"\1\6\0\x20\0\x10\0\x0b"));
		$n=$b(['m'=>$m->link_exports()]);
		if($n->invoke('f',[$v])!==$v){
			throw new RuntimeException('Foreign identity');
		}
		if($n->invoke('f',[null])!==null){
			throw new RuntimeException('Null identity');
		}
		try{
			$n->invoke('f',[42]);
			throw new RuntimeException('Invalid reference accepted');
		}catch(\Wasm\Exception$e){
		}
	}
	echo"Composite transport: 8 cases passed\n";
}finally{
	foreach(glob("$d/*")as$p){
		unlink($p);
	}rmdir($d);
}
