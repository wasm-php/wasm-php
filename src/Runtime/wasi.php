<?php
declare(strict_types=1);
namespace{
	if(defined('WASM2PHP_WASI_ABI')){
		if(constant('WASM2PHP_WASI_ABI')!=='2'){
			throw new \LogicException("Incompatible runtime");
		}
	}else{
		foreach([
			0=>'Wasm\\WasiExit',
			1=>'Wasm\\Wasi',
		]as$class){
			if(class_exists($class,false)||interface_exists($class,false)||trait_exists($class,false)){
				throw new \LogicException("Conflicting runtime class: ".$class);
			}
		}
	}
}
namespace Wasm{
	use Closure;
	use Throwable;
	use RuntimeException;
	use LogicException;
	use InvalidArgumentException;
	use LengthException;
	use OutOfBoundsException;
	if(!\defined('WASM2PHP_WASI_ABI')){
		final class WasiExit extends RuntimeException{
			public function __construct(public readonly int$status){
				parent::__construct('WASI exit '.$status);
			}
		}
		final class Wasi{
			private?ModuleInstance$module=null;
			private string$stdout='';
			private string$stderr='';
			private int$position=0;
			private array$environment;
			private array$files=[];
			private array$fds=[];
			private array$stream_rights=[2|self::POLL_FD_READWRITE,64|self::POLL_FD_READWRITE,64|self::POLL_FD_READWRITE];
			private array$dirs=[];
			private array$dir_fds=[];
			private array$times=[];
			private function now():int{
				return(int)(microtime(true)*1e9);
			}
			private function touch_meta(string$name,int$index):void{
				$this->times[$name][$index]=$this->now();
			}
			private function init_meta(string$name):void{
				$this->times[$name]=array_fill(0,3,$this->now());
			}
			private function set_times(string$name,int$a,int$m,int$flags):int{
				if(!$this->writable){
					return 76;
				}
				if(!isset($this->times[$name])){
					return 44;
				}
				if(($flags&~15)||($flags&3)===3||($flags&12)===12||(($flags&1)&&$a<0)||(($flags&4)&&$m<0)){
					return 28;
				}
				$now=$this->now();
				if($flags&3){
					$this->times[$name][0]=($flags&2)?$now:$a;
				}
				if($flags&12){
					$this->times[$name][1]=($flags&8)?$now:$m;
				}
				if($flags){
					$this->times[$name][2]=$now;
				}
				return 0;
			}
			private const FD_ALLOCATE=256,POLL_FD_READWRITE=134217728;
			private const FILE_RIGHTS=1|2|4|8|16|32|64|self::FD_ALLOCATE|2097152|4194304|8388608|self::POLL_FD_READWRITE;
			private const DIR_RIGHTS=512|1024|8192|16384|65536|131072|262144|524288|1048576|2097152|8388608|33554432|67108864;
			private function directory(int$fd):?array{
				if(!$this->mounted){
					return null;
				}
				if($fd===3){
					return$this->root_descriptor;
				}
				return$this->dir_fds[$fd]??null;
			}
			private function relative(array$d,$p,$n):?string{
				$name=$this->path($p,$n);
				if($name===null){
					return null;
				}
				$name=$d['name']===''?$name:$d['name'].'/'.$name;
				return$this->valid_path($name)?$name:null;
			}
			private function next_fd():int{
				for($i=4;isset($this->fds[$i])||isset($this->dir_fds[$i]);$i++);
				return$i;
			}
			private array$root_descriptor=['name'=>'','rights'=>self::DIR_RIGHTS,'inherit'=>self::DIR_RIGHTS|self::FILE_RIGHTS];
			private bool$mounted=false;
			private bool$writable=false;
			public function mount_files(array$files,bool$writable=false):void{
				if($this->module!==null||$this->mounted){
					throw new LogicException('Already mounted or running');
				}
				if(count($files)>256){
					throw new LengthException('Too many files');
				}
				$total=0;
				foreach($files as$name=>$data){
					if(!is_string($name)||!$this->valid_path($name)||!is_string($data)){
						throw new InvalidArgumentException('Invalid virtual file');
					}
					$total+=strlen($data);
				}
				if($total>1048576){
					throw new LengthException('Filesystem capacity');
				}
				$dirs=[];
				foreach($files as$name=>$data){
					$parts=explode('/',$name);
					array_pop($parts);
					$prefix='';
					foreach($parts as$part){
						$prefix=$prefix===''?$part:$prefix.'/'.$part;
						if(array_key_exists($prefix,$files)){
							throw new InvalidArgumentException('File/directory collision');
						}
						$dirs[$prefix]=true;
					}
				}
				if(count($dirs)>256){
					throw new LengthException('Too many directories');
				}
				$this->dirs=$dirs;
				$this->files=$files;
				foreach(array_merge([''],array_keys($dirs),array_keys($files))as$name){
					$this->init_meta((string)$name);
				}
				$this->mounted=true;
				$this->writable=$writable;
			}
			/** Best-effort POSIX path validation; callers must control host directories. */
			private function host_path(string$path,bool$create=false):?array{
				if($path===''||str_contains($path,"\0")||str_contains($path,'://')){
					throw new InvalidArgumentException('Local host path required');
				}
				if(DIRECTORY_SEPARATOR!=='/'){
					throw new RuntimeException('Host file access requires POSIX paths');
				}
				if($path[0]!=='/'){
					$path=getcwd().'/'.$path;
				}
				$parts=explode('/',substr($path,1));
				$prefix='';
				foreach($parts as$i=>$part){
					if($part===''||$part==='.'||$part==='..'){
						throw new InvalidArgumentException('Noncanonical host path');
					}
					$prefix.='/'.$part;
					clearstatcache(true,$prefix);
					$st=@lstat($prefix);
					$last=$i===count($parts)-1;
					if($last&&$create){
						if($st!==false){
							throw new RuntimeException('Destination exists');
						}
						return null;
					}
					if($st===false||($st['mode']&0170000)!==($last?0100000:0040000)){
						throw new InvalidArgumentException('Invalid host path component');
					}
				}
				return$st;
			}
			/** Import only explicitly selected regular files; never expose host paths to WASM. */
			public function mount_host_files(array$paths,bool$writable=false):void{
				if($this->module!==null||$this->mounted){
					throw new LogicException('Already mounted or running');
				}
				if(count($paths)>256){
					throw new LengthException('Too many files');
				}
				$files=[];
				$remaining=1048576;
				foreach($paths as$name=>$path){
					if(!is_string($name)||!$this->valid_path($name)||!is_string($path)){
						throw new InvalidArgumentException('Invalid host file');
					}
					$expected=$this->host_path($path);
					$h=@fopen($path,'rb');
					if($h===false){
						throw new RuntimeException('Cannot open host file');
					}
					try{
						$st=fstat($h);
						if($st===false||($st['mode']&0170000)!==0100000||$st['dev']!==$expected['dev']||$st['ino']!==$expected['ino']){
							throw new RuntimeException('Not a regular file');
						}
						$data=stream_get_contents($h,$remaining+1);
						if($data===false){
							throw new RuntimeException('Cannot read host file');
						}
						if(strlen($data)>$remaining){
							throw new LengthException('Filesystem capacity');
						}
						$remaining-=strlen($data);
						$files[$name]=$data;
					}finally{
						fclose($h);
					}
				}
				$this->mount_files($files,$writable);
			}
			/** Explicit host-only export to a new file. Never overwrite an existing path. */
			public function export_host_file(string$name,string$destination):void{
				if(!$this->mounted||!$this->writable){
					throw new LogicException('Writable mount required');
				}
				if(!array_key_exists($name,$this->files)){
					throw new InvalidArgumentException('Unknown virtual file');
				}
				$this->host_path($destination,true);
				$h=@fopen($destination,'xb');
				if($h===false){
					throw new RuntimeException('Cannot create destination');
				}
				try{
					$data=$this->files[$name];
					$offset=0;
					while($offset<strlen($data)){
						$n=fwrite($h,substr($data,$offset));
						if($n===false||$n===0){
							throw new RuntimeException('Export failed; destination may be partial');
						}
						$offset+=$n;
					}
					if(!fflush($h)){
						throw new RuntimeException('Export flush failed');
					}
				}finally{
					fclose($h);
				}
			}
			public function files():array{
				return$this->files;
			}
			private function valid_path(string$p):bool{
				if($p===''||strlen($p)>255||str_contains($p,"\0")||str_contains($p,'\\')){
					return false;
				}
				foreach(explode('/',$p)as$part){
					if($part===''||$part==='.'||$part==='..'){
						return false;
					}
				}
				return true;
			}
			private function parent_exists(string$name):bool{
				$i=strrpos($name,'/');
				return$i===false||isset($this->dirs[substr($name,0,$i)]);
			}
			private function path($p,$n):?string{
				$p=$this->u($p);
				$n=$this->u($n);
				$this->check($p,$n);
				if($n>255){
					return null;
				}
				$name=$this->mem()->read($p,$n);
				return$this->valid_path($name)?$name:null;
			}
			private function stat(string$name,int$out):int{
				$dir=$name===''||isset($this->dirs[$name]);
				if(!$dir&&!array_key_exists($name,$this->files)){
					return 44;
				}
				$this->put($this->u($out),pack('PPCx7PPPPP',0,0,$dir?3:4,1,$dir?0:strlen($this->files[$name]),...$this->times[$name]));
				return 0;
			}
			private function mkdir($fd,$p,$n):int{
				if(($d=$this->directory($fd))===null){
					return 8;
				}
				if(!$this->writable||!($d['rights']&512)){
					return 76;
				}
				$name=$this->relative($d,$p,$n);
				if($name===null){
					return 76;
				}
				if(!$this->parent_exists($name)){
					return 44;
				}
				if(isset($this->dirs[$name])||array_key_exists($name,$this->files)){
					return 20;
				}
				if(count($this->dirs)>=256){
					return 51;
				}
				$this->dirs[$name]=true;
				$this->init_meta($name);
				return 0;
			}
			private function open_file($fd,$lookup,$p,$n,$flags,$rights,$inherit,$fdflags,$out):int{
				if(!$this->mounted){
					return 76;
				}
				if(($d=$this->directory($fd))===null){
					return 8;
				}
				if(!($d['rights']&8192)){
					return 76;
				}
				$p=$this->u($p);
				$n=$this->u($n);
				$out=$this->u($out);
				$this->check($out,4);
				$this->check($p,$n);
				if($n>255){
					return 37;
				}
				$name=$this->relative($d,$p,$n);
				if($name===null){
					return 76;
				}
				if(($rights&~$d['inherit'])||($inherit&~$d['inherit'])){
					return 76;
				}
				if($flags&2){
					if(($lookup&~1)||$flags!==2||$fdflags||($rights&~self::DIR_RIGHTS)){
						return 58;
					}
					if(!isset($this->dirs[$name])){
						return array_key_exists($name,$this->files)?54:44;
					}
					if(count($this->fds)+count($this->dir_fds)>=64){
						return 33;
					}
					$i=$this->next_fd();
					$this->dir_fds[$i]=['name'=>$name,'rights'=>$rights,'inherit'=>$inherit];
					$this->word($out,$i);
					return 0;
				}
				if(($flags&1)&&!($d['rights']&1024)){
					return 76;
				}
				if(($flags&8)&&!($d['rights']&524288)){
					return 76;
				}
				if(isset($this->dirs[$name])){
					return 31;
				}
				if(!$this->parent_exists($name)){
					return 44;
				}
				if(($lookup&~1)||($flags&~13)||$inherit||($fdflags&~1)||($rights&~self::FILE_RIGHTS)){
					return 58;
				}
				if(!$this->writable&&(($rights&(64|self::FD_ALLOCATE|4194304|8388608))||($flags&9))){
					return 76;
				}
				if(count($this->fds)+count($this->dir_fds)>=64){
					return 33;
				}
				if(!array_key_exists($name,$this->files)){
					if(!($flags&1)){
						return 44;
					}
					if(count($this->files)>=256){
						return 51;
					}
					$this->files[$name]='';
					$this->init_meta($name);
				}elseif(($flags&5)===5){
					return 20;
				}
				if($flags&8){
					$this->files[$name]='';
					$this->touch_meta($name,1);
					$this->touch_meta($name,2);
				}
				$i=$this->next_fd();
				$this->fds[$i]=['name'=>$name,'pos'=>0,'rights'=>$rights,'flags'=>$fdflags];
				$this->word($out,$i);
				return 0;
			}
			private function rename_path($fd,$p,$n,$tofd,$q,$m):int{
				if(($d=$this->directory($fd))===null||($t=$this->directory($tofd))===null){
					return 8;
				}
				if(!$this->writable||!($d['rights']&65536)||!($t['rights']&131072)){
					return 76;
				}
				$from=$this->relative($d,$p,$n);
				$to=$this->relative($t,$q,$m);
				if($from===null||$to===null){
					return 76;
				}
				if(!array_key_exists($from,$this->files)){
					return isset($this->dirs[$from])?58:44;
				}
				if($from===$to){
					return 0;
				}
				if(!$this->parent_exists($to)){
					return 44;
				}
				if(isset($this->dirs[$to])){
					return 31;
				}
				if(array_key_exists($to,$this->files)){
					return 20;
				}
				$this->files[$to]=$this->files[$from];
				unset($this->files[$from]);
				$this->times[$to]=$this->times[$from];
				unset($this->times[$from]);
				$this->touch_meta($to,2);
				foreach($this->fds as&$f){
					if($f['name']===$from){
						$f['name']=$to;
					}
				}
				unset($f);
				return 0;
			}
			private function file_io($fd,$p,$n,$result,bool$write,?int$offset=null):int{
				if(!isset($this->fds[$fd])){
					return 8;
				}
				$f=&$this->fds[$fd];
				if(!($f['rights']&($write?64:2))||($offset!==null&&!($f['rights']&4))){
					return 76;
				}
				if($write&&!$this->writable){
					return 76;
				}
				if($offset!==null&&($offset<0||$offset>1048576)){
					return 28;
				}
				$result=$this->u($result);
				$this->check($result,4);
				$vec=$this->vectors($p,$n);
				$old=$this->files[$f['name']];
				$pos=$offset??(($write&&($f['flags']&1))?strlen($old):$f['pos']);
				$total=0;
				if($write){
					$total=array_sum(array_column($vec,1));
					$end=$pos+$total;
					if($total&&max(strlen($old),$end)-strlen($old)>1048576-array_sum(array_map('strlen',$this->files))){
						return 51;
					}
					if($total){
						$data='';
						foreach($vec as[$ptr,$len]){
							$data.=$this->mem()->read($ptr,$len);
						}
						$old=str_pad($old,max(strlen($old),$pos),"\0");
						$this->files[$f['name']]=substr_replace($old,$data,$pos,$total);
					}
				}else{
					foreach($vec as[$ptr,$len]){
						$data=substr($old,$pos+$total,$len);
						$this->put($ptr,$data);
						$total+=strlen($data);
						if(strlen($data)<$len){
							break;
						}
					}
				}
				if($total){
					$this->touch_meta($f['name'],$write?1:0);
					if($write){
						$this->touch_meta($f['name'],2);
					}
				}
				if($offset===null&&$total){
					$f['pos']=$pos+$total;
				}
				$this->word($result,$total);
				return 0;
			}
			private function remove_path($fd,$p,$n,bool$dir):int{
				if(($d=$this->directory($fd))===null){
					return 8;
				}
				if(!$this->writable||!($d['rights']&($dir?33554432:67108864))){
					return 76;
				}
				$name=$this->relative($d,$p,$n);
				if($name===null){
					return 76;
				}
				if($dir){
					if(!isset($this->dirs[$name])){
						return array_key_exists($name,$this->files)?54:44;
					}
					foreach(array_merge(array_keys($this->files),array_keys($this->dirs))as$child){
						if(str_starts_with((string)$child,$name.'/')){
							return 55;
						}
					}
					foreach($this->dir_fds as$f){
						if($f['name']===$name){
							return 10;
						}
					}
					unset($this->dirs[$name],$this->times[$name]);
					return 0;
				}
				if(!array_key_exists($name,$this->files)){
					return isset($this->dirs[$name])?31:44;
				}
				foreach($this->fds as$f){
					if($f['name']===$name){
						return 10;
					}
				}
				unset($this->files[$name],$this->times[$name]);
				return 0;
			}
			private function allocate($fd,int$offset,int$length):int{
				if(!isset($this->fds[$fd])){
					return 8;
				}
				$f=$this->fds[$fd];
				if(!($f['rights']&self::FD_ALLOCATE)||!$this->writable){
					return 76;
				}
				if($offset<0||$length<0){
					return 28;
				}
				if($offset>1048576||$length>1048576-$offset){
					return 51;
				}
				$old=$this->files[$f['name']];
				$end=$offset+$length;
				if($end<=strlen($old)){
					return 0;
				}
				if($end-strlen($old)>1048576-array_sum(array_map('strlen',$this->files))){
					return 51;
				}
				$this->files[$f['name']]=str_pad($old,$end,"\0");
				$this->touch_meta($f['name'],1);
				$this->touch_meta($f['name'],2);
				return 0;
			}
			private function resize($fd,$size):int{
				if(!isset($this->fds[$fd])){
					return 8;
				}
				$f=$this->fds[$fd];
				if(!($f['rights']&4194304)||!$this->writable){
					return 76;
				}
				if($size<0||$size>1048576){
					return 28;
				}
				$old=$this->files[$f['name']];
				if($size-strlen($old)>1048576-array_sum(array_map('strlen',$this->files))){
					return 51;
				}
				$this->files[$f['name']]=str_pad(substr($old,0,$size),$size,"\0");
				$this->touch_meta($f['name'],1);
				$this->touch_meta($f['name'],2);
				return 0;
			}
			private function readdir($fd,$p,$n,$cookie,$out):int{
				if(($d=$this->directory($fd))===null){
					return 8;
				}
				if(!($d['rights']&16384)){
					return 76;
				}
				if($cookie<0){
					return 28;
				}
				$p=$this->u($p);
				$n=$this->u($n);
				$out=$this->u($out);
				$this->check($p,$n);
				$this->check($out,4);
				$entries=[];
				foreach([$this->dirs,$this->files]as$i=>$items){
					foreach($items as$name=>$v){
						$prefix=$d['name']===''?'':$d['name'].'/';
						if(!str_starts_with((string)$name,$prefix)){
							continue;
						}
						$child=substr((string)$name,strlen($prefix));
						if(!str_contains($child,'/')){
							$entries[$child]=$i?4:3;
						}
					}
				}
				ksort($entries,SORT_STRING);
				$data='';
				$index=0;
				foreach($entries as$name=>$type){
					$index++;
					if($index<=$cookie){
						continue;
					}
					$name=(string)$name;
					$data.=pack('PPVCx3',$index,0,strlen($name),$type).$name;
					if(strlen($data)>=$n){
						break;
					}
				}
				$data=substr($data,0,$n);
				$this->put($p,$data);
				$this->word($out,strlen($data));
				return 0;
			}
			private function seek_file($fd,$offset,$whence,$out):int{
				if(!isset($this->fds[$fd])){
					return 8;
				}
				$f=&$this->fds[$fd];
				if(!($f['rights']&4)){
					return 76;
				}
				$out=$this->u($out);
				$this->check($out,8);
				$base=match($whence){
					0=>0,1=>$f['pos'],2=>strlen($this->files[$f['name']]),default=>null,
				};
				if($base===null||$offset<-$base||$offset>1048576-$base){
					return 28;
				}
				$f['pos']=$base+$offset;
				$this->put($out,pack('P',$f['pos']));
				return 0;
			}
			public function __construct(private array$args=[],array$env=[],private string$stdin='',private int$output_limit=1048576){
				$this->environment=[];
				foreach($env as$k=>$v){
					$this->environment[]=$k.'='.$v;
				}
				foreach(array_merge($args,$this->environment)as$s){
					if(!is_string($s)||str_contains($s,"\0")){
						throw new InvalidArgumentException('Invalid WASI string');
					}
				}
				if($output_limit<0){
					throw new InvalidArgumentException('Invalid output limit');
				}
			}
			public function get_stdout():string{
				return$this->stdout;
			}
			public function get_stderr():string{
				return$this->stderr;
			}
			public function run(ModuleInstance$module,int$fuel=100000,?\Wasm\ExecutionBudget$budget=null):int{
				if($this->module!==null){
					throw new RuntimeException('WASI already running');
				}
				$this->module=$module;
				try{
					$module->invoke('_start',[],$fuel,$budget);
					return 0;
				}catch(WasiExit$e){
					$budget?->checkpoint();
					return$e->status;
				}finally{
					$this->module=null;
				}
			}
			private function mem():Memory{
				return($this->module??throw new RuntimeException('Use WASI run()'))->memory();
			}
			private function u(int$v):int{
				return$v&0xffffffff;
			}
			private function check(int$p,int$n):void{
				if($p<0||$n<0||$p+$n>$this->mem()->size()*65536){
					throw new OutOfBoundsException('WASI memory bounds');
				}
			}
			private function put(int$p,string$s):void{
				$this->check($p,strlen($s));
				$this->mem()->write($p,$s);
			}
			private function word(int$p,int$v):void{
				$this->put($p,pack('V',$v));
			}
			private function vectors(int$p,int$n):array{
				$p=$this->u($p);
				$n=$this->u($n);
				if($n>1024){
					throw new LengthException('Too many iovecs');
				}
				$this->check($p,$n*8);
				$out=[];
				for($i=0;$i<$n;$i++){
					$v=unpack('Vptr/Vlen',$this->mem()->read($p+$i*8,8));
					$this->check($v['ptr'],$v['len']);
					$out[]=[$v['ptr'],$v['len']];
				}
				return$out;
			}
			private function sizes(array$a,int$count,int$size):int{
				$count=$this->u($count);
				$size=$this->u($size);
				$this->check($count,4);
				$this->check($size,4);
				$this->word($count,count($a));
				$this->word($size,array_sum(array_map('strlen',$a))+count($a));
				return 0;
			}
			private function strings(array$a,int$p,int$b):int{
				$p=$this->u($p);
				$b=$this->u($b);
				$data=$a?implode("\0",$a)."\0":'';
				$this->check($p,count($a)*4);
				$this->check($b,strlen($data));
				foreach($a as$s){
					$this->word($p,$b);
					$p+=4;
					$this->put($b,$s."\0");
					$b+=strlen($s)+1;
				}
				return 0;
			}
			// Bounded virtual polling; no host descriptors or sockets are exposed.
			private function poll($in,$out,$count,$result):int{
				$in=$this->u($in);
				$out=$this->u($out);
				$count=$this->u($count);
				$result=$this->u($result);
				if($count===0||$count>256){
					return 28;
				}
				$this->check($in,$count*48);
				$this->check($out,$count*32);
				$this->check($result,4);
				$raw=$this->mem()->read($in,$count*48);
				$events=[];
				$timers=[];
				$start=hrtime(true);
				$event=static fn($u,$e,$t,$n=0)=>pack('PvCx5Pvx6',$u,$e,$t,$n,0);
				for($i=0;$i<$count;$i++){
					$s=substr($raw,$i*48,48);
					$u=unpack('P',$s)[1];
					$t=ord($s[8]);
					if($t===0){
						$id=unpack('V',substr($s,16,4))[1];
						$timeout=unpack('P',substr($s,24,8))[1];
						$flags=unpack('v',substr($s,40,2))[1];
						if($id>1||$timeout<0||($flags&~1)){
							return 28;
						}
						$delay=$flags?max(0,$timeout-($id===0?$this->now():hrtime(true))):$timeout;
						$timers[$i]=[$u,$delay];
					}elseif($t===1||$t===2){
						$fd=unpack('V',substr($s,16,4))[1];
						$f=$this->fds[$fd]??null;
						$rights=$f['rights']??$this->stream_rights[$fd]??null;
						$err=$rights===null?8:((($rights&self::POLL_FD_READWRITE)&&($rights&($t===1?2:64)))?0:76);
						$n=0;
						if(!$err&&$t===1){
							$n=$f===null?max(0,strlen($this->stdin)-$this->position):max(0,strlen($this->files[$f['name']])-$f['pos']);
						}
						$events[$i]=$event($u,$err,$t,$n);
					}else{
						return 28;
					}
				}
				if(!$events){
					$delay=min(array_column($timers,1));
					if($delay>100000000){
						return 58;
					}while(($left=$delay-(hrtime(true)-$start))>0){
						usleep((int)ceil($left/1000));
					}
				}
				$elapsed=hrtime(true)-$start;
				foreach($timers as$i=>[$u,$delay]){
					if($delay<=$elapsed){
						$events[$i]=$event($u,0,0);
					}
				}
				ksort($events);
				$this->put($out,implode('',$events));
				$this->word($result,count($events));
				return 0;
			}
			public function imports():array{
				$calls=[
					'args_sizes_get'=>fn($p,$q)=>$this->sizes($this->args,$p,$q),
					'args_get'=>fn($p,$q)=>$this->strings($this->args,$p,$q),
					'environ_sizes_get'=>fn($p,$q)=>$this->sizes($this->environment,$p,$q),
					'environ_get'=>fn($p,$q)=>$this->strings($this->environment,$p,$q),
					'fd_write'=>function($fd,$p,$n,$result){
						if(isset($this->fds[$fd])){
							return$this->file_io($fd,$p,$n,$result,true);
						}
						if($fd!==1&&$fd!==2){
							return 8;
						}
						if(!($this->stream_rights[$fd]&64)){
							return 76;
						}
						$result=$this->u($result);
						$this->check($result,4);
						$vec=$this->vectors($p,$n);
						$total=array_sum(array_column($vec,1));
						if($total>$this->output_limit-strlen($this->stdout)-strlen($this->stderr)){
							return 51;
						}
						$data='';
						foreach($vec as[$ptr,$len]){
							$data.=$this->mem()->read($ptr,$len);
						}
						if($fd===1){
							$this->stdout.=$data;
						}else{
							$this->stderr.=$data;
						}
						$this->word($result,$total);
						return 0;
					},
					'fd_read'=>function($fd,$p,$n,$result){
						if(isset($this->fds[$fd])){
							return$this->file_io($fd,$p,$n,$result,false);
						}
						if($fd!==0){
							return 8;
						}
						if(!($this->stream_rights[0]&2)){
							return 76;
						}
						$result=$this->u($result);
						$this->check($result,4);
						$vec=$this->vectors($p,$n);
						$total=0;
						foreach($vec as[$ptr,$len]){
							$data=substr($this->stdin,$this->position,$len);
							$this->put($ptr,$data);
							$this->position+=strlen($data);
							$total+=strlen($data);
							if(strlen($data)<$len){
								break;
							}
						}
						$this->word($result,$total);
						return 0;
					},
					'random_get'=>function($p,$n){
						$p=$this->u($p);
						$n=$this->u($n);
						$this->check($p,$n);
						if($n>1048576){
							return 28;
						}
						if($n){
							$this->put($p,random_bytes($n));
						}
						return 0;
					},
					'poll_oneoff'=>fn(...$a)=>$this->poll(...$a),
					'clock_time_get'=>function($id,$precision,$p){
						if($id!==0&&$id!==1){
							return 28;
						}
						$this->put($this->u($p),pack('P',$id===0?(int)(microtime(true)*1e9):hrtime(true)));
						return 0;
					},
					'clock_res_get'=>function($id,$p){
						if($id!==0&&$id!==1){
							return 28;
						}
						$this->put($this->u($p),pack('P',$id===0?1000:1));
						return 0;
					},
					'proc_exit'=>fn($status)=>throw new WasiExit($this->u($status)),
					'fd_prestat_get'=>function($fd,$p){
						if(!$this->mounted||$fd!==3){
							return 8;
						}
						$this->put($this->u($p),pack('VV',0,1));
						return 0;
					},
					'fd_prestat_dir_name'=>function($fd,$p,$n){
						if(!$this->mounted||$fd!==3){
							return 8;
						}
						if($this->u($n)<1){
							return 28;
						}
						$this->put($this->u($p),'.');
						return 0;
					},
					'path_open'=>fn(...$args)=>$this->open_file(...$args),
					'fd_seek'=>fn(...$args)=>$this->seek_file(...$args),
					'fd_tell'=>function($fd,$out){
						if(!isset($this->fds[$fd])){
							return 8;
						}
						$f=$this->fds[$fd];
						if(!($f['rights']&32)){
							return 76;
						}
						$this->put($this->u($out),pack('P',$f['pos']));
						return 0;
					},
					'fd_filestat_get'=>function($fd,$out){
						if(($d=$this->directory($fd))!==null){
							return($d['rights']&2097152)?$this->stat($d['name'],$out):76;
						}
						if(!isset($this->fds[$fd])){
							return 8;
						}
						$f=$this->fds[$fd];
						if(!($f['rights']&2097152)){
							return 76;
						}
						return$this->stat($f['name'],$out);
					},
					'path_filestat_get'=>function($fd,$flags,$p,$n,$out){
						if(($d=$this->directory($fd))===null){
							return 8;
						}
						if(!($d['rights']&262144)){
							return 76;
						}
						if($flags&~1){
							return 28;
						}
						$name=$this->relative($d,$p,$n);
						return$name===null?76:$this->stat($name,$out);
					},
					'path_create_directory'=>fn(...$args)=>$this->mkdir(...$args),
					'fd_pread'=>fn($fd,$p,$n,$offset,$out)=>$this->file_io($fd,$p,$n,$out,false,$offset),
					'fd_pwrite'=>fn($fd,$p,$n,$offset,$out)=>$this->file_io($fd,$p,$n,$out,true,$offset),
					'path_rename'=>fn(...$a)=>$this->rename_path(...$a),
					'fd_fdstat_get'=>function($fd,$out){
						$inherit=0;
						if(($f=$this->directory($fd))!==null){
							$type=3;
							$flags=0;
							$rights=$f['rights'];
							$inherit=$f['inherit'];
						}elseif(isset($this->fds[$fd])){
							$f=$this->fds[$fd];
							$type=4;
							$flags=$f['flags'];
							$rights=$f['rights'];
						}elseif($fd>=0&&$fd<=2){
							$type=2;
							$flags=0;
							$rights=$this->stream_rights[$fd];
						}else{
							return 8;
						}
						$this->put($this->u($out),pack('Cxvx4PP',$type,$flags,$rights,$inherit));
						return 0;
					},
					'fd_fdstat_set_rights'=>function($fd,$base,$inherit){
						if($fd===3&&$this->mounted){
							$f=&$this->root_descriptor;
							if(($base&~$f['rights'])||($inherit&~$f['inherit'])){
								return 76;
							}
							$f['rights']=$base;
							$f['inherit']=$inherit;
							return 0;
						}
						if(isset($this->dir_fds[$fd])){
							$f=&$this->dir_fds[$fd];
							if(($base&~$f['rights'])||($inherit&~$f['inherit'])){
								return 76;
							}
							$f['rights']=$base;
							$f['inherit']=$inherit;
							return 0;
						}
						if(isset($this->fds[$fd])){
							$current=$this->fds[$fd]['rights'];
						}elseif(isset($this->stream_rights[$fd])){
							$current=$this->stream_rights[$fd];
						}else{
							return 8;
						}
						if($inherit!==0||($base&~$current)!==0){
							return 76;
						}
						if(isset($this->fds[$fd])){
							$this->fds[$fd]['rights']=$base;
						}else{
							$this->stream_rights[$fd]=$base;
						}
						return 0;
					},
					'fd_fdstat_set_flags'=>function($fd,$flags){
						if(!isset($this->fds[$fd])){
							return 8;
						}
						if(!($this->fds[$fd]['rights']&8)){
							return 76;
						}
						if($flags&~1){
							return 58;
						}
						$this->fds[$fd]['flags']=$flags;
						return 0;
					},
					'fd_allocate'=>fn($fd,$offset,$length)=>$this->allocate($fd,$offset,$length),
					'fd_sync'=>fn($fd)=>!isset($this->fds[$fd])?8:(($this->fds[$fd]['rights']&16)?0:76),
					'fd_datasync'=>fn($fd)=>!isset($this->fds[$fd])?8:(($this->fds[$fd]['rights']&1)?0:76),
					'fd_readdir'=>fn(...$a)=>$this->readdir(...$a),
					'path_unlink_file'=>fn($fd,$p,$n)=>$this->remove_path($fd,$p,$n,false),
					'path_remove_directory'=>fn($fd,$p,$n)=>$this->remove_path($fd,$p,$n,true),
					'fd_filestat_set_times'=>function($fd,$a,$m,$flags){
						$f=$this->fds[$fd]??$this->directory($fd);
						if($f===null){
							return 8;
						}
						if(!($f['rights']&8388608)){
							return 76;
						}
						return$this->set_times($f['name'],$a,$m,$flags);
					},
					'path_filestat_set_times'=>function($fd,$lookup,$p,$n,$a,$m,$flags){
						$d=$this->directory($fd);
						if($d===null){
							return 8;
						}
						if(!($d['rights']&1048576)){
							return 76;
						}
						if($lookup&~1){
							return 28;
						}
						$name=$this->relative($d,$p,$n);
						return$name===null?76:$this->set_times($name,$a,$m,$flags);
					},
					'fd_filestat_set_size'=>fn($fd,$size)=>$this->resize($fd,$size),
					'fd_close'=>function($fd){
						if(isset($this->dir_fds[$fd])){
							unset($this->dir_fds[$fd]);
							return 0;
						}
						if(!isset($this->fds[$fd])){
							return 8;
						}
						unset($this->fds[$fd]);
						return 0;
					},
				];
				foreach($calls as$name=>$call){
					$calls[$name]=static function(...$args)use($call){
						try{
							return$call(...$args);
						}catch(OutOfBoundsException){
							return 21;
						}catch(LengthException){
							return 28;
						}
					};
				}
				return["wasi_snapshot_preview1"=>$calls];
			}
		}
	}
}
namespace{if(!defined('WASM2PHP_WASI_ABI')){
	define('WASM2PHP_WASI_ABI','2');
}}
