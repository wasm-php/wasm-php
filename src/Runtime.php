<?php
declare(strict_types=1);
namespace Wasm;
final class Runtime{
	private?string$dir=null;
	private string$cache_namespace;
	public function __construct(?string$cache_dir=null,private?RuntimeConfig$runtime_config=null,private CompilerConfig$compiler_config=new CompilerConfig()){
		if($cache_dir===null){
			return;
		}
		if(!is_dir($cache_dir)&&!@mkdir($cache_dir,0700,true)&&!is_dir($cache_dir)){
			throw new \RuntimeException('Cannot create cache directory');
		}
		$dir=realpath($cache_dir);
		if($dir===false||is_link($cache_dir)||!is_writable($dir)){
			throw new \RuntimeException('Cache directory must be writable and not a symlink');
		}
		$this->dir=$dir;
		$this->cache_namespace=hash('sha256','Wasm-short-names-v2|'.PHP_VERSION.'|'.PHP_INT_SIZE.'|'.json_encode($compiler_config,JSON_THROW_ON_ERROR));
	}
	public function load(string$path,array$imports=[],?\Wasm\ExecutionBudget$start_budget=null):\Wasm\Module{
		clearstatcache(true);
		$source=realpath($path);
		if($source===false){
			throw new \RuntimeException('Invalid input path');
		}
		$source_stat=$this->source_stat($source);
		if($this->dir===null){
			$bytes=file_get_contents($source,false,null,0,$this->compiler_config->max_input_bytes+1);
			if($bytes===false||strlen($bytes)>$this->compiler_config->max_input_bytes){
				throw new \RuntimeException('Invalid or oversized input');
			}
			return(new Compiler\Frontend($bytes,$this->compiler_config))->instantiate_interpreted($imports,$start_budget,$this->runtime_config);
		}
		$target=$this->dir.'/'.hash('sha256',$this->cache_namespace.$source).'.php';
		if($this->fresh($target,$source_stat['mtime'])){
			$factory=require$target;
			return$factory($imports,$start_budget,$this->runtime_config);
		}
		$lock_path=$target.'.lock';
		if(is_link($lock_path)){
			throw new \RuntimeException('Invalid cache lock');
		}
		$lock=fopen($lock_path,'c');
		if(!$lock){
			throw new \RuntimeException('Cannot open cache lock');
		}
		try{
			if(!flock($lock,LOCK_EX)){
				throw new \RuntimeException('Cannot lock cache');
			}
			$source_stat=$this->source_stat($source);
			if(!$this->fresh($target,$source_stat['mtime'])){
				$tmp=$target.'.'.bin2hex(random_bytes(16)).'.tmp';
				try{
					$bytes=file_get_contents($source,false,null,0,$this->compiler_config->max_input_bytes+1);
					if($bytes===false||strlen($bytes)>$this->compiler_config->max_input_bytes){
						throw new \RuntimeException('Invalid or oversized input');
					}
					(new Compiler($this->compiler_config))->transpile_bytes($bytes,$tmp);
					if($this->source_stat($source)!==$source_stat){
						throw new \RuntimeException('Input changed during compilation; retry');
					}
					if(!chmod($tmp,0600)||!touch($tmp,$source_stat['mtime'])||!rename($tmp,$target)){
						throw new \RuntimeException('Cannot publish cache artifact');
					}
					if(function_exists('opcache_invalidate')){
						opcache_invalidate($target,true);
					}
				}finally{
					if(is_file($tmp)){
						unlink($tmp);
					}
				}
			}
			$factory=require$target;
		}finally{
			fclose($lock);
		}
		return$factory($imports,$start_budget,$this->runtime_config);
	}
	private function source_stat(string$source):array{
		clearstatcache(true,$source);
		$stat=@stat($source);
		if($stat===false||($stat['mode']&0170000)!==0100000||$stat['size']>$this->compiler_config->max_input_bytes){
			throw new \RuntimeException('Invalid or oversized input');
		}
		return array_intersect_key($stat,array_flip(['mtime','ctime','size','ino','dev']));
	}
	private function fresh(string$target,int$mtime):bool{
		clearstatcache(true,$target);
		if(is_link($target)){
			throw new \RuntimeException('Invalid cache artifact');
		}
		return is_file($target)&&filemtime($target)>=$mtime;
	}
}
