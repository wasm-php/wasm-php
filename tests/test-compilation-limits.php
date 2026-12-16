<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\Compiler;
use Wasm\CompilerConfig;
use Wasm\Runtime;
$dir=sys_get_temp_dir().'/wasm-php-limits-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$body="\1\2\x7f\x02\x40\x01\x0b\x41\x07\x0b";
$bytes="\0asm\1\0\0\0".$sec(1,"\1\x60\0\1\x7f").$sec(3,"\1\0").$sec(7,"\1\3run\0\0").$sec(10,"\1".chr(strlen($body)).$body);
$path="$dir/input.wasm";
file_put_contents($path,$bytes);
try{{
		$output="$dir/out.php";
		(new Compiler(new CompilerConfig(max_input_bytes:strlen($bytes),max_block_depth:1,max_function_locals:2,max_module_locals:2)))->transpile($path,$output);
		if((require$output)()->invoke('run')!==7){
			throw new Exception('Boundary execution');
		}unlink($output);
		foreach(['max_input_bytes'=>strlen($bytes)-1,'max_decoded_instructions'=>1,'max_structural_work'=>1,'max_block_depth'=>0,'max_function_locals'=>1,'max_module_locals'=>1,'max_output_bytes'=>1]as$key=>$value){
			$config=new CompilerConfig(...[$key=>$value]);
			foreach([true]as$from_file){
				try{
					$compiler=new Compiler($config);
					if($from_file){
						$compiler->transpile($path,$output);
					}else{
						$compiler->transpile_bytes($bytes,$output);
					}
					throw new Exception('Accepted '.$key);
				}catch(\RuntimeException|\Wasm\Compiler\ResourceLimitException$expected){
				}
				if(file_exists($output)){
					throw new Exception('Published rejected output');
				}
			}
		}
		$runtime=new Runtime("$dir/cache");
		$runtime->load($path);
		$runtime->load($path);
		$before=glob("$dir/cache/*.php");
		try{
			(new Runtime("$dir/cache",compiler_config:new CompilerConfig(max_decoded_instructions:1)))->load($path);
			throw new Exception('Cache bypass');
		}catch(\Wasm\Compiler\ResourceLimitException$expected){
		}
		if(glob("$dir/cache/*.php")!==$before){
			throw new Exception('Rejected cache publication');
		}
		(new Runtime("$dir/cache",compiler_config:new CompilerConfig(max_block_depth:1)))->load($path);
		if(count(glob("$dir/cache/*.php"))!==count($before)+1){
			throw new Exception('Cache policy not separated');
		}
	}
	foreach([['max_input_bytes'=>0],['max_block_depth'=>1025],['max_output_bytes'=>0],['max_module_locals'=>-1]]as$invalid){
		try{
			new CompilerConfig(...$invalid);
			throw new Exception('Invalid config accepted');
		}catch(InvalidArgumentException$expected){
		}
	}
	$cmd=escapeshellarg(PHP_BINARY).' -n '.escapeshellarg(__DIR__.'/../bin/wasm2php').' '.escapeshellarg($path).' -o '.escapeshellarg($output);
	exec($cmd.' --max-block-depth=0 2>&1',$lines,$status);
	if($status===0||file_exists($output)){
		throw new Exception('CLI limit bypass');
	}
	exec($cmd.' --max-block-depth=1 2>&1',$lines,$status);
	if($status!==0||!is_file($output)){
		throw new Exception('CLI valid limits');
	}
	echo"Compilation limits passed in file/bytes, CLI and cache paths\n";
}finally{
	foreach(glob("$dir/cache/*")?:[]as$p){
		unlink($p);
	}
	if(is_dir("$dir/cache")){
		rmdir("$dir/cache");
	}
	foreach(glob("$dir/*")as$p){
		unlink($p);
	}rmdir($dir);
}
