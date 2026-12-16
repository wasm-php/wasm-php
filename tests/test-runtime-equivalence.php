<?php
require __DIR__.'/../autoload.php';
$dir=sys_get_temp_dir().'/wasm-equiv-'.bin2hex(random_bytes(8));
mkdir($dir);
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$build=function($name,$types,$rest)use($dir,$sec){
	file_put_contents("$dir/$name.wasm","\0asm\1\0\0\0".$sec(1,$types).$rest);
	(new \Wasm\Compiler())->transpile("$dir/$name.wasm","$dir/$name.php");
	return require"$dir/$name.php";
};
try{
	$a=$build('a',"\1\x60\1\x63\0\0",$sec(3,"\1\0").$sec(7,"\1\1f\0\0").$sec(10,"\1\2\0\x0b"));
	$ref=$a()->link_exports()['f'];
	foreach([true,false]as$ok){
		$b=$build($ok?'b':'c',"\2\x60\0\0\x60\1".($ok?"\x63":"\x64")."\1\0",$sec(2,"\1\1m\1f\0\1"));
		try{
			$b(['m'=>['f'=>$ref]]);
			if(!$ok){
				throw new RuntimeException('Invalid import accepted');
			}
		}catch(\Wasm\LinkingException$e){
			if($ok){
				throw$e;
			}
		}
	}
	echo"Runtime recursive import equivalence: 2 cases passed\n";
}finally{
	foreach(glob($dir.'/*')as$p){
		unlink($p);
	}rmdir($dir);
}
