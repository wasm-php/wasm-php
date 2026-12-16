<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\Runtime;
function leb(int$n):string{
	$s='';
	do{
		$b=$n&127;
		$n>>=7;
		$s.=chr($b|($n?128:0));
	}while($n);
	return$s;
}
function sec(int$id,string$s):string{
	return chr($id).leb(strlen($s)).$s;
}
function simd(int$op,string$arg=''):string{
	return"\xfd".leb($op).$arg;
}
function vec(string$s):string{
	return simd(12,$s);
}
function i32(int$n):string{
	return"\x41".chr($n);
}
$a=pack('V*',1,2,3,4);
$b=pack('V*',5,6,7,8);
$zero=str_repeat("\0",16);
$cases=[
	'global'=>["\x23\0",$a],
	'extract'=>[vec($a).simd(27,"\x03").simd(17),pack('V*',4,4,4,4)],
	'bitselect'=>[vec($a).vec($b).vec(str_repeat("\xff",16)).simd(82),$a],
	'saturating-add'=>[vec(str_repeat(chr(127),16)).vec(str_repeat(chr(3),16)).simd(111),str_repeat(chr(127),16)],
	'float-negative-zero'=>[vec(pack('g*',-0.0,-0.0,-0.0,-0.0)).simd(224),$zero],
	'constant'=>[vec($a),$a],
	'add'=>[vec($a).vec($b).simd(174),pack('V*',6,8,10,12)],
	'multiply'=>[vec($a).vec($b).simd(181),pack('V*',5,12,21,32)],
	'shift'=>[vec($a).i32(2).simd(171),pack('V*',4,8,12,16)],
	'compare'=>[vec($a).vec($b).simd(57),str_repeat("\xff",16)],
	'xor'=>[vec($a).vec($b).simd(81),$a^$b],
	'splat'=>[i32(7).simd(17),pack('V*',7,7,7,7)],
	'replace'=>[vec($a).i32(9).simd(28,"\x02"),pack('V*',1,2,9,4)],
	'shuffle'=>[vec($a).vec($b).simd(13,implode('',array_map('chr',range(16,31)))),$b],
	'swizzle'=>[vec($a).vec(str_repeat("\x10",16)).simd(14),$zero],
	'float-add'=>[vec(pack('g*',1.5,2.5,3.5,4.5)).vec(pack('g*',2,2,2,2)).simd(228),pack('g*',3.5,4.5,5.5,6.5)],
	'convert'=>[vec($a).simd(250),pack('g*',1,2,3,4)],
	'narrow'=>[vec(str_repeat(pack('v',300),8)).vec(str_repeat(pack('v',2),8)).simd(102),str_repeat("\xff",8).str_repeat("\x02",8)],
	'relaxed-swizzle'=>[vec($a).vec(str_repeat("\x10",16)).simd(256),$zero],
	'memory'=>[i32(0).vec($a).simd(11,"\x04\0").i32(0).simd(0,"\x04\0"),$a],
	'load-lane'=>[i32(0).vec($a).simd(11,"\x04\0").i32(4).vec($zero).simd(86,"\x02\0\x03"),pack('V*',0,0,0,2)],
	'store-lane'=>[i32(0).vec($a).simd(90,"\x02\0\x03").i32(0).simd(92,"\x02\0"),pack('V*',4,0,0,0)],
	'signed-sat-sub'=>[vec(str_repeat("\x80",16)).vec(str_repeat("\x01",16)).simd(114),str_repeat("\x80",16)],
	'unsigned-sat-add'=>[vec(str_repeat("\xfe",16)).vec(str_repeat("\x03",16)).simd(112),str_repeat("\xff",16)],
	'unsigned-sat-sub'=>[vec(str_repeat("\x01",16)).vec(str_repeat("\x03",16)).simd(115),$zero],
	'i16-wrap'=>[vec(str_repeat("\xff",16)).vec(str_repeat(pack('v',1),8)).simd(142),$zero],
	'i32-wrap'=>[vec(str_repeat("\xff",16)).vec(pack('V*',1,1,1,1)).simd(174),$zero],
	'i64-wrap'=>[vec(pack('P*',PHP_INT_MAX,-1)).vec(pack('P*',1,1)).simd(206),pack('P*',PHP_INT_MIN,0)],
	'mixed-shuffle'=>[vec($a).vec($b).simd(13,implode('',array_map('chr',[0,17,2,19,4,21,6,23,8,25,10,27,12,29,14,31]))),implode('',array_map(fn($i)=>($i%2?$b:$a)[$i],range(0,15)))],
	'f64-multiply'=>[vec(pack('e*',-2.0,0.5)).vec(pack('e*',3.0,8.0)).simd(242),pack('e*',-6.0,4.0)],
	'last-valid-load'=>["\x41\xf0\xff\x03".simd(0,"\x04\0"),$zero],
	'out-of-bounds-load'=>["\x41\xf1\xff\x03".simd(0,"\x04\0"),null],
	'out-of-bounds-store'=>["\x41\xf1\xff\x03".vec($a).simd(11,"\x04\0").vec($zero),null],
];
$d=sys_get_temp_dir().'/wasm-simd-'.bin2hex(random_bytes(8));
mkdir($d,0700);
try{
	foreach($cases as$name=>[$ops,$expected]){
		$body="\0".$ops."\x0b";
		$binary="\0asm\1\0\0\0".sec(1,"\1\x60\0\1\x7b").sec(3,"\1\0").sec(5,"\1\0\1").sec(6,"\1\x7b\0".vec($a)."\x0b").sec(7,"\1\3run\0\0").sec(10,"\1".leb(strlen($body)).$body);
		$path="$d/$name.wasm";
		file_put_contents($path,$binary);
		$before=scandir($d);
		foreach([null,"$d/cache"]as$cache){
			$m=(new Runtime($cache))->load($path);
			try{
				$actual=$m->invoke('run');
			}catch(\Wasm\TrapException$e){
				if($expected!==null){
					throw$e;
				}
				$actual=null;
			}
			if($actual!==$expected){
				throw new RuntimeException("$name mismatch: ".bin2hex($actual??'').' expected '.bin2hex($expected??''));
			}
			if($cache===null&&scandir($d)!==$before){
				throw new RuntimeException('Unexpected file');
			}
		}
	}
	echo count($cases)." SIMD cases passed on both backends\n";
}finally{
	foreach(glob("$d/cache/*")?:[]as$p){
		unlink($p);
	}
	if(is_dir("$d/cache")){
		rmdir("$d/cache");
	}
	foreach(glob("$d/*")as$p){
		unlink($p);
	}rmdir($d);
}
