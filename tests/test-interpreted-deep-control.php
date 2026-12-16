<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\Runtime;
function leb_dc(int$n):string{
	$s='';
	do{
		$b=$n&127;
		$n>>=7;
		$s.=chr($b|($n?128:0));
	}while($n);
	return$s;
}
function sec_dc(int$id,string$s):string{
	return chr($id).leb_dc(strlen($s)).$s;
}
$d=sys_get_temp_dir().'/wasm-deep-'.bin2hex(random_bytes(8));
mkdir($d,0700);
try{
	foreach([64,256]as$depth){
		$body="\0".str_repeat("\x02\x7f",$depth)."\x41\x2a\x0c".leb_dc($depth-1).str_repeat("\x0b",$depth+1);
		$wasm="\0asm\1\0\0\0".sec_dc(1,"\1\x60\0\1\x7f").sec_dc(3,"\1\0").sec_dc(7,"\1\3run\0\0").sec_dc(10,"\1".leb_dc(strlen($body)).$body);
		file_put_contents("$d/test.wasm",$wasm);
		$m=(new Runtime())->load("$d/test.wasm");
		if($m->invoke('run')!==42){
			throw new RuntimeException('Deep branch result');
		}
		echo"Depth $depth passed\n";
	}
}finally{
	unlink("$d/test.wasm");
	rmdir($d);
}
