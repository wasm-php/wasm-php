<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
$engine=$argv[1]??'';
$tools=$argv[2]??'';
if(!is_executable($engine)||!is_executable($tools)){
	exit(2);
}
function cmd(array$args):string{
	$p=proc_open($args,[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>STDERR],$pipes);
	if(!is_resource($p)){
		throw new RuntimeException('spawn failed');
	}
	$out=stream_get_contents($pipes[1]);
	fclose($pipes[1]);
	if(proc_close($p)!==0){
		throw new RuntimeException('command failed: '.implode(' ',$args));
	}
	return$out;
}
$d=sys_get_temp_dir().'/wasm-simd-'.bin2hex(random_bytes(8));
mkdir($d,0700);
mt_srand(46046);
$count=0;
$bytes=0;
$families=['i8x16.add','i8x16.add_sat_s','i8x16.sub_sat_u','i16x8.mul','i16x8.add_sat_u','i32x4.mul','i64x2.sub','v128.and','v128.or','v128.xor','i8x16.eq','i16x8.lt_s','i32x4.gt_u','i8x16.swizzle','f32x4.add','f64x2.mul','i8x16.narrow_i16x8_s','i16x8.narrow_i32x4_u'];
try{
	for($i=0;$i<32;$i++){
		$a=[];
		$b=[];
		for($j=0;$j<16;$j++){
			$a[]=mt_rand(-128,127);
			$b[]=mt_rand(-128,127);
		}
		$x='v128.const i8x16 '.implode(' ',$a);
		$y='v128.const i8x16 '.implode(' ',$b);
		$ops='';
		$offset=64;
		foreach($families as$op){
			$u=$x;
			$v=$y;
			if(str_starts_with($op,'f32')){
				$u='v128.const f32x4 1.5 -2.25 0 -0';
				$v='v128.const f32x4 2 4 -1 0';
			}
			if(str_starts_with($op,'f64')){
				$u='v128.const f64x2 1.5 -2.25';
				$v='v128.const f64x2 2 4';
			}
			$ops.="i32.const $offset $u $v $op v128.store align=1 ";
			$offset+=17;
		}
		foreach(['v128.not','i16x8.extend_low_i8x16_s','i32x4.extend_high_i16x8_u','i64x2.extend_low_i32x4_s','i32x4.trunc_sat_f32x4_s','f32x4.convert_i32x4_u']as$op){
			$u=$op==='i32x4.trunc_sat_f32x4_s'?'v128.const f32x4 1.5 -2.25 inf nan':$x;
			$ops.="i32.const $offset $u $op v128.store align=1 ";
			$offset+=17;
		}
		foreach(['i8x16.shl','i16x8.shr_s','i32x4.shr_u','i64x2.shl']as$op){
			$k=mt_rand(0,127);
			$ops.="i32.const $offset $x i32.const $k $op v128.store align=1 ";
			$offset+=17;
		}
		$ops.="i32.const $offset $x $y i8x16.shuffle 31 0 30 1 29 2 28 3 27 4 26 5 25 6 24 7 v128.store ";
		$offset+=17;
		$ops.="i32.const $offset $x i32.const 123 i8x16.replace_lane 7 v128.store ";
		$offset+=17;
		$ops.="i32.const $offset i32.const 64 v128.load align=1 v128.store align=1 ";
		$wat='(module (import "wasi_snapshot_preview1" "fd_write" (func $write (param i32 i32 i32 i32) (result i32))) (memory (export "memory") 2 2) (func (export "_start") '.$ops.' i32.const 0 i32.const 0 i32.store i32.const 4 i32.const 131072 i32.store i32.const 1 i32.const 0 i32.const 1 i32.const 8 call $write drop))';
		file_put_contents("$d/test.wat",$wat);
		cmd([$tools,'parse',"$d/test.wat",'-o',"$d/test.wasm"]);
		cmd([$tools,'validate',"$d/test.wasm"]);
		$expected=cmd([$engine,'run',"$d/test.wasm"]);
		$file="$d/m$i.php";
		(new \Wasm\Compiler())->transpile_bytes(file_get_contents("$d/test.wasm"),$file);
		$factory=require$file;
		foreach(['aot','interpreter']as$backend){
			$wasi=new \Wasm\Wasi();
			$m=$backend==='aot'?$factory($wasi->imports()):(new \Wasm\Runtime())->load("$d/test.wasm",$wasi->imports());
			if($m->run_wasi($wasi)!==0||strlen($expected)!==131072||$wasi->get_stdout()!==$expected){
				throw new RuntimeException("$backend snapshot mismatch case $i");
			}
			$count++;
			$bytes+=strlen($expected);
		}
	}
	echo"$count SIMD memory snapshots passed ($bytes bytes)\n";
}finally{
	foreach(glob("$d/*")as$f){
		unlink($f);
	}rmdir($d);
}
