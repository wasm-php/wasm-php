<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\{Runtime,ThrownException,ResourceLimitException};
$dir=sys_get_temp_dir().'/wasm-exn-'.bin2hex(random_bytes(8));
mkdir($dir);
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$body=fn($s)=>chr(strlen($s)+2)."\0".$s."\x0b";
$h="\0asm\1\0\0\0".$sec(1,"\2\x60\1\x7f\0\x60\0\1\x7f");
try{
	$provider=$h.$sec(3,"\1\1").$sec(13,"\1\0\0").$sec(7,"\2\1t\4\0\1f\0\0").$sec(10,"\1".$body("\x41\x2a\x08\0"));
	file_put_contents("$dir/provider.wasm",$provider);
	$consumer=$h.$sec(2,"\2\1m\1t\4\0\0\1m\1f\0\1").$sec(3,"\1\1").$sec(7,"\1\1g\0\1").$sec(10,"\1".$body("\x02\x7f\x1f\x40\1\0\0\0\x1f\x40\0\x10\0\x1a\x0b\x0b\x41\0\x0b"));
	file_put_contents("$dir/consumer.wasm",$consumer);
	$baseline=null;
	foreach([null,"$dir/cache"]as$a){
		foreach([null,"$dir/cache"]as$b){
			$p=(new Runtime($a))->load("$dir/provider.wasm");
			try{
				$p->invoke('f');
				throw new RuntimeException('Expected exception');
			}catch(ThrownException$e){
				if($e->payload!==[42]||$e->tag!==$p->link_exports()['t']){
					throw new RuntimeException('Wrong exception');
				}
			}
			$before=scandir($dir);
			$c=(new Runtime($b))->load("$dir/consumer.wasm",['m'=>$p->link_exports()]);
			if($c->invoke('g')!==42){
				throw new RuntimeException('Wrong catch result');
			}
			$out=[];
			foreach(range(0,20)as$fuel){
				try{
					$out[]=['ok',$c->invoke('g',fuel:$fuel)];
				}catch(ResourceLimitException$e){
					$out[]=['limit',$e->getMessage()];
				}
			}
			$baseline??=$out;
			if($out!==$baseline){
				throw new RuntimeException('Nested catch fuel mismatch: '.json_encode([$baseline,$out]));
			}
			if(!in_array(['ok',42],$out,true)||$out[0][0]!=='limit'){
				throw new RuntimeException('Invalid fuel coverage');
			}
			if($b===null&&scandir($dir)!==$before){
				throw new RuntimeException('Unexpected file');
			}
		}
	}
	echo"Nested exception linking and 84 fuel outcomes passed\n";
}finally{
	foreach(glob("$dir/cache/*")?:[]as$f){
		unlink($f);
	}
	if(is_dir("$dir/cache")){
		rmdir("$dir/cache");
	}
	foreach(glob("$dir/*")as$f){
		unlink($f);
	}rmdir($dir);
}
