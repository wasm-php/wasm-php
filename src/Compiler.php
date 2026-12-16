<?php
declare(strict_types=1);
namespace Wasm;
use RuntimeException;
use LogicException;
use Throwable;
final class Compiler{
	public function __construct(private CompilerConfig$compiler_config=new CompilerConfig()){}
	public function transpile(string$path,string$output):void{
		$bytes=file_get_contents($path,false,null,0,$this->compiler_config->max_input_bytes+1);
		if($bytes===false||strlen($bytes)>$this->compiler_config->max_input_bytes){
			throw new RuntimeException('Invalid or oversized input');
		}
		$this->transpile_bytes($bytes,$output);
	}
	public function transpile_bytes(string$bytes,string$output):void{
		if(strlen($bytes)>$this->compiler_config->max_input_bytes){
			throw new RuntimeException("Oversized input");
		}
		$core=new \Wasm\Compiler\Frontend($bytes,$this->compiler_config);
		$sources=$core->export_sources();
		if(in_array(strtolower(basename($output)),['runtime.php','wasi.php'],true)){
			throw new RuntimeException('Reserved runtime filename');
		}
		$shared=['runtime.php'];
		if($core->requires_wasi()){
			$shared[]='wasi.php';
		}
		$bundle="<?php declare(strict_types=1);namespace {";
		$sources_shared=[];
		foreach($shared as$name){
			$source=file_get_contents(__DIR__.'/Runtime/'.$name);
			if($source===false){
				throw new RuntimeException('Missing runtime source');
			}
			$sources_shared[$name]=$source;
			$marker=$name==='runtime.php'?'WASM2PHP_RUNTIME_ABI':'WASM2PHP_WASI_ABI';
			if(!preg_match("/define\(\s*'".$marker."'\s*,\s*'([0-9]+)'\s*\)/",$source,$match)){
				throw new LogicException('Missing runtime ABI');
			}
			$bundle.="require_once __DIR__.".var_export('/'.$name,true).";";
			$bundle.="if (!defined('$marker') || constant('$marker') !== '$match[1]') throw new \\LogicException('Incompatible runtime');";
		}
		$namespace="Wasm\\M".hash("sha256",$bytes);
		$bundle.="}namespace $namespace {use \\Wasm\\Table; use \\Wasm\\Memory; use \\Wasm\\GlobalValue; use \\Wasm\\FunctionRef; use \\Wasm\\F32Bits;return static function(array \$imports=[], ?\\Wasm\\ExecutionBudget \$start_budget=null, ?\\Wasm\\RuntimeConfig \$runtime_config=null): \\Wasm\\Module {";
		$bundle.='$runtime_config??=new \\Wasm\\RuntimeConfig(); return new \\Wasm\\Module(new \\Wasm\\ModuleInstance($imports,start_budget:$start_budget,max_memory_pages:$runtime_config->max_memory_pages,max_call_depth:$runtime_config->max_call_depth,start_fuel:$runtime_config->start_fuel,runtime_table_budget:new \\Wasm\\TableBudget($runtime_config->max_table_elements),compiled_factory:function(){return [';
		foreach($sources as$index=>$source){
			if(!str_starts_with($source,'return ')||!str_ends_with($source,';')){
				throw new LogicException('Unexpected compiler output');
			}
			$bundle.=$index.'=>'.substr($source,7,-1).',';
		}
		$bundle.="];},initialization:function(array \$imports, \$runtime_memory_budget, \$runtime_table_budget){".$core->export_initialization()."}),\$runtime_config->fuel);};}";
		if(strlen($bundle)>$this->compiler_config->max_output_bytes){
			throw new \Wasm\Compiler\ResourceLimitException('Generated output limit');
		}
		if(file_exists($output)||is_link($output)){
			throw new RuntimeException('Output must not already exist');
		}
		foreach($sources_shared as$name=>$source){
			$this->publish_runtime(dirname($output).'/'.$name,$source);
		}
		$handle=@fopen($output,'xb');
		if(!$handle){
			throw new RuntimeException('Output must not already exist');
		}
		try{
			if(fwrite($handle,$bundle)!==strlen($bundle)){
				throw new RuntimeException('Incomplete output');
			}
		}catch(Throwable$e){
			fclose($handle);
			unlink($output);
			throw$e;
		}
		fclose($handle);
	}
	private function publish_runtime(string$path,string$source):void{
		if(!file_exists($path)&&!is_link($path)){
			$tmp=$path.'.'.bin2hex(random_bytes(16)).'.tmp';
			$handle=fopen($tmp,'xb');
			if(!$handle){
				throw new RuntimeException('Cannot create runtime');
			}
			try{
				try{
					if(fwrite($handle,$source)!==strlen($source)){
						throw new RuntimeException('Incomplete runtime');
					}
				}finally{
					fclose($handle);
				}
				if(!@link($tmp,$path)){
					clearstatcache(true,$path);
					if(!file_exists($path)){
						throw new RuntimeException('Cannot publish runtime');
					}
				}
			}finally{
				unlink($tmp);
			}
		}
		clearstatcache(true,$path);
		if(is_link($path)||!is_file($path)||file_get_contents($path)!==$source){
			throw new RuntimeException('Incompatible or modified shared runtime: '.$path.'; use a new output directory');
		}
	}
}
