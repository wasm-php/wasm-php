<?php
declare(strict_types=1);
require dirname(__DIR__).'/autoload.php';
use Wasm\Runtime;
function leb_b(int$n):string{
	$s='';
	do{
		$b=$n&127;
		$n>>=7;
		$s.=chr($b|($n?128:0));
	}while($n);
	return$s;
}
function sec_b(int$id,string$s):string{
	return chr($id).leb_b(strlen($s)).$s;
}
function fixture_b(string$ops,string$extra='',string$types="\1\x60\0\1\x7f",int$type=0,string$locals="\0"):string{
	$body=$locals.$ops."\x0b";
	return"\0asm\1\0\0\0".sec_b(1,$types).sec_b(3,"\1".chr($type)).$extra.sec_b(7,"\1\3run\0\0").sec_b(10,"\1".leb_b(strlen($body)).$body);
}
function median_b(array$v):float{
	sort($v);
	return$v[intdiv(count($v),2)];
}
$iterations=filter_var($argv[2]??'10000',FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>1000000]]);
if($iterations===false){
	throw new InvalidArgumentException('Iterations must be 1..1000000');
}
$vector=pack('V*',1,2,3,4);
$cases=[
	'loop'=>[fixture_b("\x41\0\x21\0\x03\x40\x20\0\x41\1\x6a\x22\0\x41"."\x90\xce\0"."\x49\x0d\0\x0b\x20\0",locals:"\1\1\x7f"),10000],
	'scalar'=>[fixture_b("\x41\x06\x41\x07\x6c"),42],
	'memory'=>[fixture_b("\x41\0\x41\x2a\x36\2\0\x41\0\x28\2\0",extra:sec_b(5,"\1\0\1")),42],
	'simd'=>[fixture_b("\xfd\x0c".$vector."\xfd\x0c".$vector."\xfd".leb_b(174),types:"\1\x60\0\1\x7b"),pack('V*',2,4,6,8)],
	'gc'=>[fixture_b("\x41\x2a\xfb\0\0\xfb\2\0\0",types:"\2\x5f\1\x7f\1\x60\0\1\x7f",type:1),42],
];
$d=sys_get_temp_dir().'/wasm-backends-'.bin2hex(random_bytes(8));
mkdir($d,0700);
function cleanup_b(string$dir):void{
	foreach(new FilesystemIterator($dir)as$p){
		if($p->isDir()&&!$p->isLink()){
			cleanup_b($p->getPathname());
		}else{
			unlink($p->getPathname());
		}
	}rmdir($dir);
}
try{
	$results=[];
	foreach($cases as$name=>[$binary,$expected]){
		$path="$d/$name.wasm";
		file_put_contents($path,$binary);
		foreach(['interpreter','aot']as$backend){
			$loads=[];
			$warm=[];
			$runs=[];
			$peaks=[];
			for($sample=0;$sample<3;$sample++){
				gc_collect_cycles();
				memory_reset_peak_usage();
				$base=memory_get_usage();
				$before=scandir($d);
				$t=hrtime(true);
				$r=new Runtime($backend==='aot'?"$d/cache-$name-$sample":null,runtime_config:new \Wasm\RuntimeConfig(fuel:1000000));
				$m=$r->load($path);
				$loads[]=(hrtime(true)-$t)/1e6;
				if($m->invoke('run',fuel:1000000)!==$expected){
					throw new RuntimeException("$name $backend incorrect result");
				}
				unset($m);
				gc_collect_cycles();
				$t=hrtime(true);
				$m=$r->load($path);
				$warm[]=(hrtime(true)-$t)/1e6;
				for($i=0;$i<($name==='loop'?2:100);$i++){
					$m->invoke('run',fuel:1000000);
				}
				$t=hrtime(true);
				for($i=0;$i<($name==='loop'?max(1,intdiv($iterations,100)):$iterations);$i++){
					if($m->invoke('run',fuel:1000000)!==$expected){
						throw new RuntimeException('Incorrect result');
					}
				}
				$runs[]=(hrtime(true)-$t)/1e6;
				$peaks[]=max(0,memory_get_peak_usage()-$base);
				if($backend==='interpreter'&&scandir($d)!==$before){
					throw new RuntimeException('Unexpected file');
				}
				unset($m,$r);
				gc_collect_cycles();
			}
			$results[$name][$backend]=['cold_load_ms'=>median_b($loads),'repeat_load_ms'=>median_b($warm),'invoke_ms'=>median_b($runs),'peak_delta_bytes'=>median_b($peaks)];
		}
	}
	echo json_encode(['php'=>PHP_VERSION,'iterations'=>$iterations,'samples'=>3,'loop_invocations'=>max(1,intdiv($iterations,100)),'results'=>$results],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR),"\n";
}finally{
	cleanup_b($d);
}
