<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\Compiler;
use Wasm\Exception;
$tool=$argv[1]??throw new InvalidArgumentException('Usage: php tests/test-differential-fuzz.php /path/to/wasm-tools [cases] [seed] [offset]');
$count=(int)($argv[2]??10000);
$seed=filter_var($argv[3]??20261215,FILTER_VALIDATE_INT);
$offset=filter_var($argv[4]??0,FILTER_VALIDATE_INT);
if($seed===false||$seed<0||$seed>4294967295||$offset===false||$offset<0||$offset>PHP_INT_MAX-$count){
	throw new InvalidArgumentException('Invalid seed or offset');
}
if($count<1||!is_executable($tool)){
	throw new InvalidArgumentException('Invalid tool or count');
}
$dir=sys_get_temp_dir().'/wasm-diff-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
function command(array$args):array{
	$p=proc_open($args,[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','w']],$pipes);
	if(!is_resource($p)){
		throw new RuntimeException('Cannot start tool');
	}
	$s=stream_get_contents($pipes[1]);
	fclose($pipes[1]);
	return[proc_close($p),$s];
}
$wat=[
	'(module (func (export "run") (result i32) i32.const 7))',
	'(module (memory 1) (func (param i32) (result i32) local.get 0 i32.load))',
	'(module (func (result v128) v128.const i32x4 1 2 3 4))',
	'(module (type $s (struct (field i32))) (func (result (ref $s)) i32.const 1 struct.new $s))',
	'(module (rec (type $a (struct (field (ref null $a))))) (func (result (ref null $a)) ref.null $a))',
	'(module (tag $e (param i32)) (func i32.const 1 throw $e))',
	'(module (table 2 funcref) (func (param i32) block loop local.get 0 br_if 1 br 0 end end))',
];
$seeds=[];
$stats=[0,0,0,0];
$mismatches=[];
mt_srand($seed,MT_RAND_MT19937);
try{
	foreach($wat as$w){
		file_put_contents("$dir/seed.wat",$w);
		[$rc]=command([$tool,'parse',"$dir/seed.wat",'-o',"$dir/seed.wasm"]);
		if($rc){
			throw new RuntimeException('Seed parse failed');
		}
		$seeds[]=file_get_contents("$dir/seed.wasm");
	}
	unlink("$dir/seed.wat");
	unlink("$dir/seed.wasm");
	for($i=0;$i<$offset+$count;$i++){
		$b=$seeds[$i%count($seeds)];
		$p=mt_rand(0,strlen($b)-1);
		if($i>=count($seeds)){
			switch($i%5){
				case 0:$b=substr($b,0,$p);
					break;
				case 1:$b[$p]=chr(mt_rand(0,255));
					break;
				case 2:$b=substr_replace($b,chr(mt_rand(0,255)),$p,0);
					break;
				case 3:$b=substr_replace($b,'',$p,1);
					break;
				case 4:$b[$p]=chr(ord($b[$p])^(1<<mt_rand(0,7)));
					break;
			}
		}
		if($i<$offset){
			continue;
		}
		file_put_contents("$dir/input.wasm",$b);
		[$rc]=command([$tool,'validate',"$dir/input.wasm"]);
		if($rc!==0&&$rc!==1){
			throw new RuntimeException("Validator exit $rc");
		}
		$valid=$rc===0;
		unlink("$dir/input.wasm");
		$accepted=true;
		try{
			(new Compiler())->transpile_bytes($b,"$dir/module.php");
		}catch(Exception$e){
			$accepted=false;
			if(glob("$dir/*")){
				throw new RuntimeException("Rejected case $i published files");
			}
		}
		if($accepted){
			[$rc]=command([PHP_BINARY,'-n','-l',"$dir/module.php"]);
			if($rc){
				throw new RuntimeException("PHP syntax failure $i");
			}
			foreach(glob("$dir/*")as$f){
				unlink($f);
			}
		}
		$stats[($valid?0:2)+($accepted?0:1)]++;
		if($valid!==$accepted&&count($mismatches)<20){
			$mismatches[]=[$i,$valid,$accepted,bin2hex($b)];
		}
	}
	echo json_encode(['seed'=>$seed,'offset'=>$offset,'cases'=>$count,'both_accept'=>$stats[0],'reference_only'=>$stats[1],'compiler_only'=>$stats[2],'both_reject'=>$stats[3],'sample_disagreements'=>$mismatches],JSON_PRETTY_PRINT),"\n";
}finally{
	foreach(glob("$dir/*")as$f){
		unlink($f);
	}rmdir($dir);
}
if($stats[1]||$stats[2]){
	exit(1);
}
