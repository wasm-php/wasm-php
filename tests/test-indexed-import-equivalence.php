<?php
require __DIR__.'/../autoload.php';
$dir=sys_get_temp_dir().'/wasm-indexed-'.bin2hex(random_bytes(8));
mkdir($dir);
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$build=function($name,$types,$rest)use($dir,$sec){
	file_put_contents("$dir/$name.wasm","\0asm\1\0\0\0".$sec(1,$types).$rest);
	(new \Wasm\Compiler())->transpile("$dir/$name.wasm","$dir/$name.php");
	return require"$dir/$name.php";
};
try{
	$a=$build('a',"\1\x60\1\x63\0\0",$sec(4,"\1\x63\0\0\0").$sec(6,"\1\x63\0\1\xd0\0\x0b").$sec(7,"\2\1t\1\0\1g\3\0"));
	$exports=$a()->link_exports();
	foreach(['t','g']as$kind){
		foreach([true,false]as$ok){
			$desc=$kind==='t'?"\1\x63\1\0\0":"\3\x63\1\1";
			$b=$build($kind.(int)$ok,"\2\x60\0\0\x60\1".($ok?"\x63":"\x64")."\1\0",$sec(2,"\1\1m\1".$kind.$desc));
			try{
				$b(['m'=>$exports]);
				if(!$ok){
					throw new RuntimeException('Invalid import accepted');
				}
			}catch(\Wasm\LinkingException$e){
				if($ok){
					throw$e;
				}
			}
		}
	}
	echo"Indexed global/table import equivalence: 4 cases passed\n";
}finally{
	foreach(glob($dir.'/*')as$p){
		unlink($p);
	}rmdir($dir);
}
