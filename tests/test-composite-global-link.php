<?php
require __DIR__.'/../autoload.php';
$d=sys_get_temp_dir().'/gcglobal-link-'.bin2hex(random_bytes(6));
mkdir($d);
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$build=function($name,$types,$rest)use($d,$sec){
	file_put_contents("$d/$name.wasm","\0asm\1\0\0\0".$sec(1,$types).$rest);
	(new \Wasm\Compiler())->transpile("$d/$name.wasm","$d/$name.php");
	return require"$d/$name.php";
};
$count=0;
try{
	foreach([false,true]as$array){
		$t=$array?"\x5e\x7f\1":"\x5f\1\x7f\1";
		$init=$array?"\x41\1\xfb\7\0":"\xfb\1\0";
		foreach([0,1]as$mut){
			$a=$build('a'.(int)$array.$mut,"\1".$t,$sec(6,"\1\x64\0".chr($mut).$init."\x0b").$sec(7,"\1\1g\3\0"));
			$m=$a();
			foreach([["\x64\1",true],["\x63\1",!$mut],[$array?"\x6a":"\x6b",!$mut],["\x70",false]]as$i=>[$gt,$ok]){
				$b=$build('b'.(int)$array.$mut.$i,"\2\x60\0\0".$t,$sec(2,"\1\1m\1g\3".$gt.chr($mut)).$sec(7,"\1\1g\3\0"));
				try{
					$n=$b(['m'=>$m->link_exports()]);
					if(!$ok){
						throw new RuntimeException('Invalid link accepted');
					}
					if($n->global('g')!==$m->global('g')||$n->get_global('g')!==$m->get_global('g')){
						throw new RuntimeException('Identity lost');
					}
				}catch(\Wasm\LinkingException$e){
					if($ok){
						throw$e;
					}
				}
				$count++;
			}
		}
	}
	echo"Composite global linking: $count cases passed\n";
}finally{
	foreach(glob("$d/*")as$p){
		unlink($p);
	}rmdir($d);
}
