<?php
declare(strict_types=1);
namespace QuickJS;
use Wasm\Module;
final class QuickJS{
	private int$rt=0;
	private int$ctx=0;
	private array$callback_ids=[];
	private bool$failed=false;
	private bool$busy=false;
	public function __construct(private Module$module,private int$max_bytes=1048576,private int$max_result_bytes=1048576,private?int$fuel=null){
		if($max_bytes<1||$max_bytes>16777216||$max_result_bytes<1||$max_result_bytes>16777216||($fuel!==null&&$fuel<1)){
			throw new \InvalidArgumentException('Invalid QuickJS limits');
		}
		$this->rt=$this->call('K');
		if(!$this->rt){
			throw new \RuntimeException('Runtime allocation failed');
		}
		$this->ctx=$this->call('N',[$this->rt,0]);
		if(!$this->ctx){
			$this->close();
			throw new \RuntimeException('Context allocation failed');
		}
	}
	private function call(string$name,array$args=[]):mixed{
		try{
			return$this->module->invoke($name,$args,$this->fuel);
		}catch(\Throwable$e){
			$this->failed=true;
			throw$e;
		}
	}
	private function alloc(string$s):int{
		$p=$this->call('v',[strlen($s)+1]);
		if($p<=0){
			throw new \RuntimeException('Allocation failed');
		}
		$this->module->memory()->write($p,$s."\0");
		return$p;
	}
	private function dump(int$v):string{
		$p=$this->call('oa',[$this->ctx,$v]);
		if($p<=0){
			throw new \RuntimeException('Dump failed');
		}
		$base=$p;
		try{
			$mem=$this->module->memory();
			$out='';
			$remaining=$this->max_result_bytes+1;
			while($remaining>0){
				$n=min(4096,$remaining,$mem->size()*65536-$p);
				if($n<=0){
					throw new \RuntimeException('Invalid result pointer');
				}
				$s=$mem->read($p,$n);
				$z=strpos($s,"\0");
				if($z!==false){
					return$out.substr($s,0,$z);
				}
				$out.=$s;
				$p+=$n;
				$remaining-=$n;
			}
			throw new \RuntimeException('Result byte limit exceeded');
		}finally{
			if(!$this->failed){
				$this->call('S',[$this->ctx,$base]);
			}
		}
	}
	public function set_memory_limit(int$bytes):void{
		if($bytes<1048576||$bytes>33554432){
			throw new \InvalidArgumentException('Invalid QuickJS memory limit');
		}
		$this->require_idle();
		$this->call('y',[$this->rt,$bytes]);
	}
	public function set_max_stack_size(int$bytes):void{
		if($bytes<16384||$bytes>1048576){
			throw new \InvalidArgumentException('Invalid QuickJS stack limit');
		}
		$this->require_idle();
		$this->call('D',[$this->rt,$bytes]);
	}
	public function linear_memory_bytes():int{
		$this->require_idle();
		return$this->module->memory()->size()*65536;
	}
	public function memory_usage_report():string{
		$this->require_idle();
		$this->busy=true;
		$p=0;
		try{
			$p=$this->call('A',[$this->rt]);
			if($p<=0){
				throw new \RuntimeException('Memory report allocation failed');
			}
			$mem=$this->module->memory();
			$out='';
			$limit=min($this->max_result_bytes+1,65536);
			for($i=0;$i<$limit;){
				$n=min(1024,$limit-$i,$mem->size()*65536-$p-$i);
				if($n<=0){
					throw new \RuntimeException('Invalid memory report pointer');
				}
				$chunk=$mem->read($p+$i,$n);
				$z=strpos($chunk,"\0");
				if($z!==false){
					return$out.substr($chunk,0,$z);
				}
				$out.=$chunk;
				$i+=$n;
			}
			throw new \RuntimeException('Memory report byte limit exceeded');
		}finally{
			try{
				if($p&&!$this->failed){
					$this->call('M',[$p]);
				}
			}finally{
				$this->busy=false;
			}
		}
	}
	public function set_interrupt_budget(?int$polls):void{
		if($polls!==null&&($polls<0||$polls>1000000)){
			throw new \InvalidArgumentException('Invalid interrupt budget');
		}
		$this->require_idle();
		$bridge=QuickJSEmscripten::bridge($this->module);
		if($polls===null){
			$this->call('Ga',[$this->rt]);
			unset($bridge->interrupts[$this->rt]);
		}else{
			$this->call('Fa',[$this->rt]);
			$bridge->interrupts[$this->rt]=$polls;
		}
	}
	private function require_idle():void{
		if(!$this->ctx||$this->failed||$this->busy){
			throw new \RuntimeException('QuickJS unavailable');
		}
	}
	public function eval(string$source):mixed{
		return$this->evaluate($source,null);
	}
	public function eval_await(string$source,int$max_jobs=100):mixed{
		if($max_jobs<0||$max_jobs>10000){
			throw new \InvalidArgumentException("Invalid job limit");
		}
		return$this->evaluate($source,$max_jobs);
	}
	public function register_module(string$name,string$source):void{
		if(!$this->ctx||$this->failed||$this->busy){
			throw new \RuntimeException('QuickJS unavailable');
		}
		if(!preg_match('~^[A-Za-z0-9_@][A-Za-z0-9_@./-]{0,254}$~D',$name)||strlen($source)>$this->max_bytes||str_contains($source,"\0")){
			throw new \InvalidArgumentException('Invalid module source or name');
		}
		$bridge=QuickJSEmscripten::bridge($this->module);
		if(isset($bridge->modules[$this->rt][$name])){
			throw new \LogicException('Module already registered');
		}
		if(count($bridge->modules[$this->rt]??[])>=128){
			throw new \RuntimeException('Module registry limit');
		}
		$this->call('Ha',[$this->rt,(int)isset($bridge->normalizers[$this->rt])]);
		$bridge->modules[$this->rt][$name]=$source;
	}
	public function set_module_loader(\Closure$loader,?\Closure$normalizer=null):void{
		$this->require_idle();
		$this->call('Ha',[$this->rt,(int)($normalizer!==null)]);
		$bridge=QuickJSEmscripten::bridge($this->module);
		$bridge->loaders[$this->rt]=$loader;
		if($normalizer!==null){
			$bridge->normalizers[$this->rt]=$normalizer;
		}else{
			unset($bridge->normalizers[$this->rt]);
		}
	}
	public function eval_module(string$source,int$max_jobs=100,string$filename="eval.js"):mixed{
		if($max_jobs<0||$max_jobs>10000){
			throw new \InvalidArgumentException("Invalid job limit");
		}
		return$this->evaluate($source,$max_jobs,1,$filename);
	}
	private function evaluate(string$source,?int$max_jobs,int$flags=0,string$filename="eval.js"):mixed{
		if(!$this->ctx||$this->failed||$this->busy){
			throw new \RuntimeException('QuickJS unavailable');
		}
		if(strlen($source)>$this->max_bytes){
			throw new \InvalidArgumentException('Source byte limit exceeded');
		}
		$this->busy=true;
		$p=$f=$v=$err=0;
		try{
			$p=$this->alloc($source);
			$f=$this->alloc($filename);
			$v=$this->call('pa',[$this->ctx,$p,strlen($source),$f,0,$flags]);
			if(!$v){
				throw new \RuntimeException('Evaluation failed');
			}
			$err=$this->call('na',[$this->ctx,$v]);
			if($err){
				throw new QuickJSException(1,$this->dump($err));
			}
			if($max_jobs!==null){
				$state=$this->call("wa",[$this->ctx,$v]);
				if($state>=0){
					for($i=0;$state===0&&$i<$max_jobs&&$this->call("fa",[$this->rt]);$i++){
						$this->execute_jobs(1);
						$state=$this->call("wa",[$this->ctx,$v]);
					}
					if($state===0){
						throw new \RuntimeException("Promise still pending");
					}
					if($state!==1&&$state!==2){
						throw new \RuntimeException("Unexpected Promise state");
					}
					$result=$this->call("xa",[$this->ctx,$v]);
					if(!$result){
						throw new \RuntimeException("Promise result unavailable");
					}
					try{
						if($state===2){
							throw new QuickJSException(1,$this->dump($result));
						}
						return json_decode($this->dump($result),true,512,JSON_THROW_ON_ERROR);
					}finally{
						if(!$this->failed){
							$this->call("P",[$this->ctx,$result]);
						}
					}
				}
			}
			return json_decode($this->dump($v),true,512,JSON_THROW_ON_ERROR);
		}finally{
			try{
				if(!$this->failed){
					foreach([$err,$v]as$h){
						if($h){
							$this->call('P',[$this->ctx,$h]);
						}
					}
					foreach([$p,$f]as$h){
						if($h){
							$this->call('M',[$h]);
						}
					}
				}
			}finally{
				$this->busy=false;
			}
		}
	}
	public function has_pending_jobs():bool{
		if(!$this->ctx||$this->failed||$this->busy){
			throw new \RuntimeException('QuickJS unavailable');
		}
		return(bool)$this->call('fa',[$this->rt]);
	}
	public function run_pending_jobs(int$max_jobs=100):int{
		if($max_jobs<1||$max_jobs>10000){
			throw new \InvalidArgumentException('Invalid job limit');
		}
		if(!$this->ctx||$this->failed||$this->busy){
			throw new \RuntimeException('QuickJS unavailable');
		}
		$this->busy=true;
		try{
			return$this->execute_jobs($max_jobs);
		}finally{
			$this->busy=false;
		}
	}
	private function execute_jobs(int$max_jobs):int{
		$p=0;
		$count=0;
		try{
			$p=$this->alloc("\0\0\0\0");
			while($count<$max_jobs&&$this->call('fa',[$this->rt])){
				$this->module->memory()->write($p,pack('V',0));
				$v=$this->call('ga',[$this->rt,1,$p]);
				if($v){
					$ctx=unpack('V',$this->module->memory()->read($p,4))[1];
					try{
						if($ctx!==$this->ctx){
							throw new \RuntimeException('Unexpected job context');
						}
						$result=$this->dump($v);
						if($result!=='1'){
							throw new QuickJSException(1,$result);
						}
					}finally{
						if(!$this->failed&&$ctx){
							$this->call('P',[$ctx,$v]);
						}
					}
				}
				++$count;
			}
			return$count;
		}finally{
			if($p&&!$this->failed){
				$this->call('M',[$p]);
			}
		}
	}
	public function register_function(string$name,callable$callback):void{
		if(!$this->ctx||$this->failed||$this->busy){
			throw new \RuntimeException('QuickJS unavailable');
		}
		if(!preg_match('/^[A-Za-z_$][A-Za-z0-9_$]{0,127}$/D',$name)){
			throw new \InvalidArgumentException('Invalid callback name');
		}
		$bridge=QuickJSEmscripten::bridge($this->module);
		$id=$bridge->next=($bridge->next??0)+1;
		$mem=$this->module->memory();
		$ctx=$this->ctx;
		$limit=$this->max_result_bytes;
		$this->callback_ids[]=$id;
		$bridge->handlers[$id]=static function($invoke,$actual,$argc,$argv)use($callback,$mem,$ctx,$limit){
			if($actual!==$ctx||$argc<0||$argc>128){
				throw new \RuntimeException('Invalid callback arguments');
			}
			$args=[];
			for($i=0;$i<$argc;$i++){
				$v=$invoke('Ea',[$argv,$i]);
				$p=$invoke('oa',[$ctx,$v]);
				if($p<=0){
					throw new \RuntimeException('Callback dump failed');
				}
				try{
					$s='';
					for($j=0;$j<=$limit;$j++){
						$c=$mem->read($p+$j,1);
						if($c==="\0"){
							break;
						}
						$s.=$c;
					}
					if(strlen($s)>$limit){
						throw new \RuntimeException('Callback argument too large');
					}
					$args[]=json_decode($s,true,512,JSON_THROW_ON_ERROR);
				}finally{
					$invoke('S',[$ctx,$p]);
				}
			}
			// Only PHP callback/encoding failures are translated; WASM traps propagate.
			try{
				$result=$callback(...$args);
				$json=json_encode($result,JSON_THROW_ON_ERROR);
				if(strlen($json)>$limit){
					throw new \RuntimeException('Callback result too large');
				}
			}catch(\Throwable$e){
				$err=$invoke('x',[$ctx]);
				try{
					return$invoke('w',[$ctx,$err]);
				}finally{
					$invoke('P',[$ctx,$err]);
				}
			}
			// JSON is embedded as a quoted string, never as executable host input.
			$source='JSON.parse('.json_encode($json,JSON_THROW_ON_ERROR).')';
			$p=$f=0;
			try{
				foreach([[$source,'p'],['callback.js','f']]as[$text,$slot]){
					$$slot=$invoke('v',[strlen($text)+1]);
					if(!$$slot){
						throw new \RuntimeException('Allocation failed');
					}
					$mem->write($$slot,$text."\0");
				}
				return$invoke('pa',[$ctx,$p,strlen($source),$f,0,0]);
			}finally{
				foreach([$p,$f]as$ptr){
					if($ptr){
						$invoke('M',[$ptr]);
					}
				}
			}
		};
		$p=$key=$fn=$global=0;
		try{
			$p=$this->alloc($name);
			$key=$this->call('_',[$ctx,$p]);
			$fn=$this->call('Da',[$ctx,$p,0,0,$id]);
			$global=$this->call('ua',[$ctx]);
			$this->call('ja',[$ctx,$global,$key,$fn]);
		}finally{
			if(!$this->failed){
				foreach([$global,$fn,$key]as$v){
					if($v){
						$this->call('P',[$ctx,$v]);
					}
				}
				if($p){
					$this->call('M',[$p]);
				}
			}
		}
	}
	public function set(string$name,mixed$value):void{
		$key=json_encode($name,JSON_THROW_ON_ERROR);
		$json=json_encode(json_encode($value,JSON_THROW_ON_ERROR),JSON_THROW_ON_ERROR);
		$this->eval('Object.defineProperty(globalThis,'.$key.',{value:JSON.parse('.$json.'),writable:true,configurable:true,enumerable:true});null');
	}
	public function get(string$name):mixed{
		return$this->eval('globalThis['.json_encode($name,JSON_THROW_ON_ERROR).']');
	}
	public function close():void{
		if($this->busy){
			throw new \RuntimeException('QuickJS busy');
		}
		$c=$this->ctx;
		$r=$this->rt;
		$this->ctx=$this->rt=0;
		if($r){
			$bridge=QuickJSEmscripten::bridge($this->module);
			unset($bridge->normalizers[$r],$bridge->loaders[$r],$bridge->modules[$r],$bridge->interrupts[$r]);
			foreach($this->callback_ids as$id){
				unset($bridge->handlers[$id]);
			}
			$this->callback_ids=[];
		}
		if(!$this->failed){
			if($c){
				$this->call('O',[$c]);
			}
			if($r){
				$this->call('L',[$r]);
			}
		}
	}
	public function is_closed():bool{
		return!$this->ctx;
	}
	public function is_failed():bool{
		return$this->failed;
	}
	public function __destruct(){
		try{
			$this->close();
		}catch(\Throwable){
		}
	}
}
