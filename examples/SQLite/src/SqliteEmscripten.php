<?php
declare(strict_types=1);
namespace SQLite;
use Wasm\Module;
use Wasm\Memory;
use RuntimeException;
final class SqliteEmscripten{
	public static function instantiate(callable$factory):Module{
		$imports=[];
		$register=static function(string$namespace,string$name,mixed$value)use(&$imports):void{
			$imports[$namespace][$name]=$value;
		};
		$mem=new Memory(128,512);
		$register('env','memory',$mem);
		foreach(explode(' ','faccessat fchmod chmod fchown32 fcntl64 openat ioctl fstat64 stat64 newfstatat lstat64 ftruncate64 getcwd mkdirat readlinkat rmdir unlinkat utimensat')as$n){
			$register('env','__syscall_'.$n,fn(...$a)=>-52);
		}
		foreach(['fd_close','fd_write','fd_read','fd_sync','fd_seek','fd_fdstat_get']as$n){
			$register('wasi_snapshot_preview1',$n,fn(...$a)=>8);
		}
		$register('wasi_snapshot_preview1','environ_sizes_get',function($a,$b)use($mem){
			$mem->write($a,pack('V',0));
			$mem->write($b,pack('V',0));
			return 0;
		});
		$register('wasi_snapshot_preview1','environ_get',fn()=>0);
		$register('wasi_snapshot_preview1','clock_time_get',function($a,$b,$c)use($mem){
			$mem->write($c,pack('P',(int)(microtime(true)*1e9)));
			return 0;
		});
		$register('env','emscripten_date_now',fn()=>microtime(true)*1000);
		$register('env','emscripten_get_now',fn()=>hrtime(true)/1e6);
		$register('env','emscripten_get_heap_max',fn()=>512*65536);
		$register('env','emscripten_resize_heap',fn($n)=>$n<0||$n>512*65536?0:(int)($mem->grow(max(0,(int)ceil($n/65536)-$mem->size()))>=0));
		foreach(['_tzset_js','_localtime_js']as$n){
			$register('env',$n,fn()=>throw new RuntimeException('unsupported '.$n));
		}
		foreach(['_mmap_js','_munmap_js']as$n){
			$register('env',$n,fn()=>-52);
		}
		$m=$factory($imports);
		$m->invoke("__wasm_call_ctors");
		return$m;
	}
}
