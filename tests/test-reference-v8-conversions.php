<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\{Runtime,Exception};
function diff_leb(int$n):string{
	$s='';
	do{
		$b=$n&127;
		$n>>=7;
		$s.=chr($b|($n?128:0));
	}while($n);
	return$s;
}
function diff_sec(int$id,string$s):string{
	return chr($id).diff_leb(strlen($s)).$s;
}
function diff_outcome(callable$f):array{
	try{
		$v=$f();
		return['ok',is_float($v)?(is_nan($v)?'nan':bin2hex(pack('e',$v))):$v];
	}catch(Exception$e){
		return[get_class($e),$e->getMessage()];
	}
}
$d=sys_get_temp_dir().'/wasm-diff-'.bin2hex(random_bytes(8));
mkdir($d,0700);
$count=0;
$requests=[];
$actual=[];
try{
	$cases=[];
	$ints=[-2147483648,-16777217,-65537,-32769,-129,-128,-1,0,1,127,128,255,256,32767,32768,65535,65536,16777217,2147483647];
	$wide=[PHP_INT_MIN,PHP_INT_MIN+1,-9007199254740993,-4294967297,-4294967296,-2147483649,-1,0,1,2147483648,4294967295,4294967296,9007199254740993,PHP_INT_MAX];
	$floats=[-INF,-0.0,0.0,INF,NAN,-1.9,-1.0,-0.9,0.9,1.9,5e-324,-5e-324,1e-45,-1e-45,1e-38,1e38,1e300];
	foreach([24,31,32,53,63,64]as$n){
		$v=2.0**$n;
		foreach([-1,1]as$sign){
			foreach([$v-1,$v,$v+1,$v*(1-2**-53),$v*(1+2**-52),$v*(1-2**-24),$v*(1+2**-23)]as$x){
				$floats[]=$sign*$x;
			}
		}
	}
	$types=[0x7f=>$ints,0x7e=>$wide,0x7d=>$floats,0x7c=>$floats];
	$pairs=[0xa7=>[126,127],0xa8=>[125,127],0xa9=>[125,127],0xaa=>[124,127],0xab=>[124,127],0xac=>[127,126],0xad=>[127,126],0xae=>[125,126],0xaf=>[125,126],0xb0=>[124,126],0xb1=>[124,126],0xb2=>[127,125],0xb3=>[127,125],0xb4=>[126,125],0xb5=>[126,125],0xb6=>[124,125],0xb7=>[127,124],0xb8=>[127,124],0xb9=>[126,124],0xba=>[126,124],0xbb=>[125,124],0xbc=>[125,127],0xbd=>[124,126],0xbe=>[127,125],0xbf=>[126,124],0xc0=>[127,127],0xc1=>[127,127],0xc2=>[126,126],0xc3=>[126,126],0xc4=>[126,126]];
	foreach($pairs as$op=>[$p,$r]){
		$cases[]=[$p,$r,"\x20\0".chr($op),$types[$p]];
	}
	foreach([[125,127],[125,127],[124,127],[124,127],[125,126],[125,126],[124,126],[124,126]]as$op=>[$p,$r]){
		$cases[]=[$p,$r,"\x20\0\xfc".chr($op),$types[$p]];
	}
	foreach($cases as$k=>[$param,$result,$code,$values]){
		$body="\0".$code."\x0b";
		$wasm="\0asm\1\0\0\0".diff_sec(1,"\1\x60\1".chr($param)."\1".chr($result)).diff_sec(3,"\1\0").diff_sec(7,"\1\3run\0\0").diff_sec(10,"\1".diff_leb(strlen($body)).$body);
		$path="$d/$k.wasm";
		file_put_contents($path,$wasm);
		$i=(new Runtime())->load($path);
		$a=(new Runtime("$d/cache"))->load($path);
		$requests[$k]=['path'=>$path,'type'=>$param,'result'=>$result,'args'=>[]];
		foreach($values as$x){
			if($param===125){
				$x=unpack("g",pack("g",$x))[1];
			}
			if(is_float($x)&&is_nan($x)&&in_array($cases[$k][2],["\x20\0\xbc","\x20\0\xbd"],true)){
				continue;
			}
			$encode=fn($v)=>is_float($v)?bin2hex(pack('e',$v)):(string)$v;
			$requests[$k]['args'][]=[$encode($x)];
			$pair=[];
			foreach([$i,$a]as$m){
				$r=diff_outcome(fn()=>$m->invoke('run',[$x]));
				if($r[0]!=='ok'){
					$r=['trap'];
				}elseif($result===0x7e){
					$r[1]=(string)$r[1];
				}
				$pair[]=$r;
			}
			$actual[$k][]=$pair;
		}
	}
	$proc=proc_open(['node',__DIR__.'/reference-v8-conversions.js'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
	if(!is_resource($proc)){
		throw new RuntimeException('Cannot start Node.js');
	}
	fwrite($pipes[0],json_encode($requests,JSON_THROW_ON_ERROR));
	fclose($pipes[0]);
	$out=stream_get_contents($pipes[1]);
	fclose($pipes[1]);
	$err=stream_get_contents($pipes[2]);
	fclose($pipes[2]);
	if(proc_close($proc)!==0){
		throw new RuntimeException($err);
	}
	$expected=json_decode($out,true,512,JSON_THROW_ON_ERROR);
	if(count($expected)!==count($actual)){
		throw new RuntimeException('Reference module count mismatch');
	}
	foreach($actual as$k=>$rows){
		if(count($expected[$k])!==count($rows)){
			throw new RuntimeException('Reference result count mismatch');
		}
		foreach($rows as$j=>$pair){
			foreach($pair as$backend=>$r){
				if($r!==$expected[$k][$j]){
					throw new RuntimeException("Mismatch opcode ".bin2hex(substr($cases[$k][2],2))." case $j backend $backend: ".json_encode([$r,$expected[$k][$j]]));
				}++$count;
			}
		}
	}
	echo"$count V8 conversion comparisons passed\n";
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
