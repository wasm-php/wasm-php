<?php
require __DIR__.'/../autoload.php';
$d=sys_get_temp_dir().'/recursive-transport-'.bin2hex(random_bytes(6));
mkdir($d);
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$build=function($name,$types,$rest)use($d,$sec){
	file_put_contents("$d/$name.wasm","\0asm\1\0\0\0".$sec(1,$types).$rest);
	(new \Wasm\Compiler())->transpile("$d/$name.wasm","$d/$name.php");
	return require"$d/$name.php";
};
$code=fn($b)=>chr(strlen($b)).$b;
$count=0;
try{
	$group=fn($i,$mut=1)=>"\x4e\2\x5f\1\x63".chr($i+1).chr($mut)."\x5e\x63".chr($i)."\1";
	foreach([0,1]as$kind){
		$r=chr($kind);
		$s=chr($kind+1);
		$sig=fn($r)=>"\x60\1\x63".$r."\3\x7f\x63".$r."\x7e";
		$alloc="\0".($kind?"\x41\1\xfb\7\1":"\xfb\1\0")."\x0b";
		$body="\0\x41\x2a\x20\0\x42\x07\x0b";
		$p=$build('p'.$kind,"\3".$group(0)."\x60\0\1\x64".$r.$sig($r),$sec(3,"\2\2\3").$sec(7,"\2\1n\0\0\1f\0\1").$sec(10,"\2".$code($alloc).$code($body)));
		$m=$p();
		$v=$m->invoke('n');
		$wrap="\0\x20\0\x10\0\x0b";
		$rest=$sec(2,"\1\1m\1f\0\3").$sec(3,"\1\3").$sec(7,"\1\1f\0\1").$sec(10,"\1".$code($wrap));
		$c=$build('c'.$kind,"\3\x60\0\0".$group(1).$sig($s),$rest);
		$n=$c(['m'=>$m->link_exports()]);
		foreach([$v,null,$v]as$arg){
			$out=$n->invoke('f',[$arg]);
			if($out!==[42,$arg,7]){
				throw new RuntimeException('Mixed result or identity mismatch: '.var_export($out,true));
			}
			$count++;
		}
		$bad=$build('bad'.$kind,"\3\x60\0\0".$group(1,0).$sig($s),$rest);
		try{
			$bad(['m'=>$m->link_exports()]);
			throw new RuntimeException('Incompatible recursive group linked');
		}catch(\Wasm\LinkingException$e){
		}
		$count++;
	}
	echo"Recursive imported transport: $count cases passed\n";
}finally{
	foreach(glob("$d/*")as$p){
		unlink($p);
	}rmdir($d);
}
