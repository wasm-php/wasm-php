<?php
require __DIR__.'/../autoload.php';
use Wasm\Compiler\Frontend;
use Wasm\ValidationException;
$d=sys_get_temp_dir().'/variance-'.bin2hex(random_bytes(6));
mkdir($d);
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$header="\0asm\1\0\0\0";
$build=function($name,$types,$rest)use($d,$sec,$header){
	file_put_contents("$d/$name.wasm",$header.$sec(1,$types).$rest);
	(new \Wasm\Compiler())->transpile("$d/$name.wasm","$d/$name.php");
	return require"$d/$name.php";
};
$count=0;
try{
	foreach([false,true]as$array){
		$t=$array?"\x5e\x7f\0":"\x5f\1\x7f\0";
		$base="\x50\0".$t;
		$child="\x4f\1\0".$t;
		$fn=fn($p,$r)=>"\x60\1".$p."\1".$r;
		$a="\x63\0";
		$b="\x63\1";
		foreach([[$b,$a,$a,$b,true],[$a,$a,$b,$a,false],[$b,$b,$b,$a,false],[$a,$a,$a,$a,true]]as[$p,$r,$cp,$cr,$ok]){
			$types="\4".$base.$child."\x50\0".$fn($p,$r)."\x4f\1\2".$fn($cp,$cr);
			try{
				new Frontend($header.$sec(1,$types));
				if(!$ok){
					throw new RuntimeException('Invalid variance accepted');
				}
			}catch(ValidationException$e){
				if($ok){
					throw$e;
				}
			}
			$count++;
		}
		$types="\4".$base.$child."\x50\0".$fn($b,$a)."\x4f\1\2".$fn($a,$b);
		$body="\0\x41\x2a".($array?"\x41\1\xfb\x06\1":"\xfb\0\1")."\x0b";
		$provider=$build('p'.(int)$array,$types,$sec(3,"\1\3").$sec(7,"\1\1f\0\0").$sec(10,"\1".chr(strlen($body)).$body));
		$m=$provider();
		$consumer=$build('c'.(int)$array,"\4\x60\0\0\x50\0".$t."\x4f\1\1".$t."\x50\0".$fn("\x63\2","\x63\1"),$sec(2,"\1\1m\1f\0\3").$sec(7,"\1\1f\0\0"));
		$n=$consumer(['m'=>$m->link_exports()]);
		$count++;
		$v=$n->invoke('f',[null]);
		if(!is_object($v)){
			throw new RuntimeException('Missing composite result');
		}
		$count++;
		$bad=$build('bad'.(int)$array,"\3".$base.$child.$fn($a,$b),$sec(2,"\1\1m\1f\0\2"));
		try{
			$bad(['m'=>$m->link_exports()]);
			throw new RuntimeException('Unrelated function type accepted');
		}catch(\Wasm\LinkingException$e){
		}
		$count++;
	}
	echo"Function variance: $count cases passed\n";
}finally{
	foreach(glob("$d/*")as$p){
		unlink($p);
	}rmdir($d);
}
