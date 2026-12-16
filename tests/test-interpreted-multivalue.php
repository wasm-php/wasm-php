<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\{Runtime,ResourceLimitException};
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$d=sys_get_temp_dir().'/wasm-multi-'.bin2hex(random_bytes(8));
mkdir($d,0700);
try{
	$types="\2\x60\0\2\x7f\x7e\x60\2\x7f\x7e\2\x7f\x7e";
	$cases=["\x41\x2a\x42\x07\x02\x01\x0c\0\x0b","\x41\x2a\x42\x07\x02\x01\x41\1\x0d\0\x0b","\x41\x2a\x42\x07\x02\x01\x41\0\x0e\1\0\0\x0b"];
	$cases[]="\x41\x03\x21\0\x41\x2a\x42\x07\x03\x01\x20\0\x41\1\x6b\x22\0\x0d\0\x0b";
	$count=0;
	$fuelChecks=0;
	foreach($cases as$i=>$code){
		$body=($i===3?"\1\1\x7f":"\0").$code."\x0b";
		$path="$d/$i.wasm";
		file_put_contents($path,"\0asm\1\0\0\0".$sec(1,$types).$sec(3,"\1\0").$sec(7,"\1\3run\0\0").$sec(10,"\1".chr(strlen($body)).$body));
		$baseline=null;
		foreach([null,"$d/cache"]as$cache){
			$m=(new Runtime($cache))->load($path);
			$v=$m->invoke('run',[]);
			if($v!==[42,7]){
				throw new RuntimeException(var_export($v,true));
			}++$count;
			$out=[];
			foreach(range(0,40)as$fuel){
				try{
					$out[]=['ok',$m->invoke('run',fuel:$fuel)];
				}catch(ResourceLimitException$e){
					$out[]=['limit',$e->getMessage()];
				}
			}
			if($baseline!==null){
				if($out!==$baseline){
					throw new RuntimeException('Fuel mismatch case '.$i);
				}
				$fuelChecks+=count($out);
			}
			$baseline=$out;
		}
	}
	echo"$count multi-value branch/loop assertions and $fuelChecks fuel comparisons passed\n";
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
