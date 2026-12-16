<?php
declare(strict_types=1);
namespace QuickJS;
use Wasm\Module;
/** Restricted host for @jitl/quickjs-wasmfile-release-sync 0.32.0. */
final class QuickJSEmscripten{
	private static?\WeakMap$bridges=null;
	public static function bridge(Module$m):object{
		return self::$bridges[$m]??throw new \LogicException("Not a QuickJS module");
	}
	public static function instantiate(callable$factory):Module{
		$imports=[];
		$register=static function(string$namespace,string$name,mixed$value)use(&$imports):void{
			$imports[$namespace][$name]=$value;
		};
		$mem=new \Wasm\Memory(256,512);
		$register('a','a',$mem);
		foreach(str_split('bqrjmn')as$n){
			$register('a',$n,fn(...$args)=>throw new \RuntimeException('Unsupported QuickJS host import: '.$n));
		}
		foreach(['l','e','f','d','o','c','k','p']as$n){
			$register('a',$n,match($n){
				'p'=>fn()=>microtime(true)*1000,
				'k'=>fn($n)=>$n>=0&&$n<=33554432?(int)($mem->grow(max(0,(int)ceil($n/65536)-$mem->size()))>=0):0,
				'f'=>function($a,$b)use($mem){
					$mem->write($a,pack('V',0));
					$mem->write($b,pack('V',0));
					return 0;
				},
				'd'=>fn()=>52,'o'=>fn()=>70,'c'=>fn()=>8,default=>fn()=>0,
			});
		}
		$bridge=(object)['handlers'=>[],'modules'=>[],'loaders'=>[],'normalizers'=>[],'interrupts'=>[]];
		$register('a','i',function($rt)use($bridge){
			if(!isset($bridge->interrupts[$rt])){
				return 0;
			}
			if($bridge->interrupts[$rt]<=0){
				return 1;
			}--$bridge->interrupts[$rt];
			return 0;
		});
		$register('a','g',new \Wasm\ScopedHostCallback(function($invoke,$rt,$ctx,$base,$name)use($bridge,$mem){
			$read=static function($ptr)use($mem){
				$s='';
				for($i=0;$i<256;$i++){
					$c=$mem->read($ptr+$i,1);
					if($c==="\0"){
						return$s;
					}
					$s.=$c;
				}
				throw new \RuntimeException('Module name too long');
			};
			try{
				$result=($bridge->normalizers[$rt])($read($base),$read($name));
			}catch(\Throwable){
				return 0;
			}
			if(!is_string($result)||$result===''||strlen($result)>255||str_contains($result,"\0")){
				return 0;
			}
			$p=$invoke('v',[strlen($result)+1]);
			if($p){
				$mem->write($p,$result."\0");
			}
			return$p;
		}));
		$register('a','h',new \Wasm\ScopedHostCallback(function($invoke,$rt,$ctx,$ptr)use($bridge,$mem){
			$name='';
			for($i=0;$i<256;$i++){
				$c=$mem->read($ptr+$i,1);
				if($c==="\0"){
					break;
				}
				$name.=$c;
			}
			if($i===256){
				return 0;
			}
			$source=$bridge->modules[$rt][$name]??null;
			if($source===null&&isset($bridge->loaders[$rt])){
				try{
					$source=($bridge->loaders[$rt])($name);
				}catch(\Throwable){
					return 0;
				}
			}
			if(!is_string($source)||strlen($source)>1048576||str_contains($source,"\0")){
				return 0;
			}
			$p=$invoke('v',[strlen($source)+1]);
			if($p){
				$mem->write($p,$source."\0");
			}
			return$p;
		}));
		$register('a','s',new \Wasm\ScopedHostCallback(function($invoke,$ctx,$this_value,$argc,$argv,$id)use($bridge){
			return($bridge->handlers[$id]??throw new \LogicException('Unknown callback'))($invoke,$ctx,$argc,$argv);
		}));
		$register('a','t',function($rt,$id)use($bridge){
			unset($bridge->handlers[$id]);
		});
		$m=$factory($imports);
		self::$bridges??=new \WeakMap();
		self::$bridges[$m]=$bridge;
		$m->invoke('u');
		return$m;
	}
}
