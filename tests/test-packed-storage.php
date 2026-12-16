<?php
require __DIR__.'/../autoload.php';
function packedLeb(int$n):string{
	$s='';
	do{
		$b=$n&127;
		$n>>=7;
		$more=!(($n===0&&($b&64)===0)||($n===-1&&($b&64)!==0));
		$s.=chr($b|($more?128:0));
	}while($more);
	return$s;
}
function packedConst(int$n):string{
	return"\x41".packedLeb($n);
}
function packedOp(int...$bytes):string{
	return"\xfb".pack('C*',...$bytes);
}
function packedSection(int$id,string$s):string{
	if(strlen($s)>=128){
		throw new RuntimeException('fixture too long');
	}
	return chr($id).chr(strlen($s)).$s;
}
$d=sys_get_temp_dir().'/packed-'.bin2hex(random_bytes(6));
mkdir($d);
$count=0;
try{
	foreach([0x78=>8,0x77=>16]as$storage=>$bits){
		$mask=(1<<$bits)-1;
		$sign=1<<($bits-1);
		$c='packedConst';
		$o='packedOp';
		$get="\x20\0";
		$tee="\x22\0";
		$run=function(string$name,bool$array,string$ops,mixed$expected,bool$mutable=true,?string$data=null)use($storage,$d,&$count){
			$type=$array?"\x5e":"\x5f\1";
			$type.=chr($storage).chr((int)$mutable);
			$body="\1\1\x63\0".$ops."\x0b";
			$wasm="\0asm\1\0\0\0".packedSection(1,"\2".$type."\x60\0\1\x7f").packedSection(3,"\1\1").packedSection(7,"\1\1f\0\0").($data!==null?packedSection(12,"\1"):'').packedSection(10,"\1".chr(strlen($body)).$body).($data!==null?packedSection(11,"\1\1".chr(strlen($data)).$data):'');
			file_put_contents("$d/$count.wasm",$wasm);
			try{
				(new \Wasm\Compiler())->transpile("$d/$count.wasm","$d/$count.php");
				if($expected==='invalid'){
					throw new RuntimeException('Invalid binary accepted');
				}
				$factory=require"$d/$count.php";
				try{
					$v=$factory()->invoke('f',fuel:$expected==='fuel'?30:100000);
					if($v!==$expected){
						throw new RuntimeException('Unexpected result '.var_export($v,true));
					}
				}catch(\Wasm\ResourceLimitException$e){
					if($expected!=='fuel'){
						throw$e;
					}
				}catch(\Wasm\TrapException$e){
					if($expected!=='trap'){
						throw$e;
					}
				}
			}catch(\Wasm\ValidationException$e){
				if($expected!=='invalid'){
					throw$e;
				}
			}catch(Throwable$e){
				throw new RuntimeException("$name: ".$e->getMessage(),0,$e);
			}
			echo"$name passed\n";
			$count++;
		};
		foreach([0,$sign-1,$sign,$mask,$mask+1,-1,-$sign-1]as$v){
			$u=$v&$mask;
			$s=$u>=$sign?$u-($mask+1):$u;
			foreach([false,true]as$array){
				$new=$array?$c($v).$c(1).$o(6,0):$c($v).$o(0,0);
				$idx=$array?$c(0):'';
				foreach([false,true]as$signed){
					$read=$array?$o($signed?12:13,0):$o($signed?3:4,0,0);
					$run("i$bits ".($array?'array':'struct')." $v ".($signed?'signed':'unsigned'),$array,$new.$idx.$read,$signed?$s:$u);
				}
			}
		}
		$run("i$bits struct set",false,$o(1,0).$tee.$c($mask+2).$o(5,0,0).$get.$o(4,0,0),1);
		$run("i$bits array set",true,$c(2).$o(7,0).$tee.$c(1).$c($mask+2).$o(14,0).$get.$c(1).$o(13,0),1);
		$run("i$bits array fill",true,$c(3).$o(7,0).$tee.$c(1).$c(-1).$c(2).$o(16,0).$get.$c(2).$o(13,0),$mask);
		$run("i$bits array copy overlap",true,$c(1).$c(-1).$c(3).$o(8,0,3).$tee.$c(1).$get.$c(0).$c(2).$o(17,0,0).$get.$c(2).$o(12,0),-1);
		$run("i$bits fill fuel",true,$c(100).$o(7,0).$c(0).$c(1).$c(100).$o(16,0).$c(0),'fuel');
		$run("i$bits copy fuel",true,$c(100).$o(7,0).$tee.$c(0).$get.$c(0).$c(100).$o(17,0,0).$c(0),'fuel');
		$data="\x99".($bits===8?"\xff\x80":"\xff\xff\x00\x80");
		$run("i$bits data unaligned",true,$c(1).$c(2).$o(9,0,0).$c(1).$o(12,0),-$sign,true,$data);
		$run("i$bits init data",true,$c(2).$o(7,0).$tee.$c(0).$c(1).$c(2).$o(18,0,0).$get.$c(0).$o(13,0),$mask,true,$data);
		$run("i$bits data bounds",true,$c(2).$c(2).$o(9,0,0).$c(0).$o(13,0),'trap',true,$data);
		$run("i$bits invalid struct get",false,$o(1,0).$o(2,0,0),'invalid');
		$run("i$bits invalid array get",true,$c(1).$o(7,0).$c(0).$o(11,0),'invalid');
		$run("i$bits immutable set",false,$o(1,0).$c(1).$o(5,0,0).$c(0),'invalid',false);
		$run("i$bits immutable fill",true,$c(1).$o(7,0).$c(0).$c(1).$c(1).$o(16,0).$c(0),'invalid',false);
	}
	echo"Packed storage: $count cases passed\n";
}finally{
	foreach(glob("$d/*")as$p){
		unlink($p);
	}rmdir($d);
}
