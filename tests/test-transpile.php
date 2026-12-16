<?php
declare(strict_types=1);
$dir=sys_get_temp_dir().'/wasm-compiled-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
function run_command(array$args,int$expected=0):void{
	$cmd=implode(' ',array_map('escapeshellarg',$args));
	passthru($cmd,$status);
	if($status!==$expected){
		throw new RuntimeException('Unexpected exit: '.$status);
	}
}
try{
	$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
	$wasm="\0asm\1\0\0\0".$sec(1,"\1\x60\0\0").$sec(2,"\1\1e\3hos\0\0").$sec(3,"\2\0\0").$sec(7,"\1\3run\0\2").$sec(8,"\1").$sec(10,"\2\4\0\x10\0\x0b\7\0\2\x40\x10\0\x0b\x0b");
	file_put_contents($dir.'/in.wasm',$wasm);
	run_command([PHP_BINARY,'-n',__DIR__.'/../bin/wasm2php',$dir.'/in.wasm','-o',$dir.'/out.php']);
	unlink($dir.'/in.wasm');
	file_put_contents($dir.'/run.php',<<<'CODE'
<?php
$source=file_get_contents(__DIR__.'/out.php');
foreach(['dispatch_observer','aotDispatches','run_instrumented','run_profiled','enable_telemetry','enable_profiling','foreign_ref_hits','foreign_reference_stats','engine_module','compile_straight','compile_control','compile_stack_run','cachedCompileUnlocked','eval(','function execute(','function decode(Reader','function validate(','class Reader','class WasmRuntime','function enable_adaptive_compiler(','function set_compiler_cache('] as $forbidden) if(str_contains($source,$forbidden)) throw new Exception('Embedded compiler: '.$forbidden);
$f=require __DIR__.'/out.php'; $n=0;
$m=$f(['e'=>['hos'=>function()use(&$n){++$n;}]]);
if($n!==1 || $m->compiled_count()!==2) throw new Exception('start or coverage');
if(method_exists($m,'set_compiler_cache') || class_exists('Reader',false) || class_exists('Wasm\\Runtime',false)) throw new Exception('Build-only API retained');
if(class_exists('Wasm\\Wasi',false)) throw new Exception('Unexpected WASI adapter');
$m->invoke('run'); if($n!==2) throw new Exception('call');
try {$m->invoke('run',[],0); throw new Exception('fuel bypass');} catch(\Wasm\ResourceLimitException $e){if(($e->wasm_instruction()["opcode"]??null)!==2 || ($e->wasm_instruction()["index"]??null)!==0 || $e->wasm_binary_offset()===null) throw new Exception("Incorrect packed trap location");}
if($n!==2) throw new Exception('fuel side effect');
$m2=$f(['e'=>['hos'=>function()use(&$n){$n+=10;}]]); $m2->invoke('run'); $m->invoke('run');
if($n!==23) throw new Exception('instance binding');
echo "Standalone compilation passed\n";
CODE);
	run_command([PHP_BINARY,'-n',$dir.'/run.php']);
}finally{
	foreach(glob($dir.'/*')as$p){
		unlink($p);
	}rmdir($dir);
}
