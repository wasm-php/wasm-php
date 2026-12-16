<?php
declare(strict_types=1);
namespace SQLite;
use Wasm\Module;
final class Sqlite{
	private int$db=0;
	private string$close_export;
	public function __construct(private Module$module){
		$exports=array_column($module->inspect()['exports'],null,'name');
		$this->close_export=isset($exports['sqlite3_close'])?'sqlite3_close':'sqlite3_close_v2';
		foreach(['sqlite3_malloc','sqlite3_free','sqlite3_open',$this->close_export,'sqlite3_prepare_v2','sqlite3_step','sqlite3_finalize','sqlite3_column_count','sqlite3_column_type','sqlite3_column_int64','sqlite3_column_double','sqlite3_column_text','sqlite3_column_blob','sqlite3_column_bytes']as$name){
			if(!isset($exports[$name])){
				throw new \RuntimeException('Missing SQLite export: '.$name);
			}
		}
		$p=$this->alloc(4);
		try{
			$module->memory()->write($p,pack('V',0));
			$rc=$this->with_string(':memory:',fn($s)=>$module->invoke('sqlite3_open',[$s,$p]));
			$this->db=$this->ptr($p);
			if($rc!==0||!$this->db){
				$this->close();
				throw new \RuntimeException('SQLite open failed: '.$rc);
			}
		}finally{
			$module->invoke('sqlite3_free',[$p]);
		}
	}
	private function alloc(int$n):int{
		$p=$this->module->invoke('sqlite3_malloc',[$n]);
		if(!is_int($p)||$p<=0){
			throw new \RuntimeException('SQLite allocation failed');
		}
		return$p;
	}
	private function ptr(int$p):int{
		return unpack('V',$this->module->memory()->read($p,4))[1];
	}
	private function with_string(string$s,callable$fn):mixed{
		if(str_contains($s,"\0")){
			throw new \InvalidArgumentException('Embedded NUL');
		}
		$p=$this->alloc(strlen($s)+1);
		try{
			$this->module->memory()->write($p,$s."\0");
			return$fn($p);
		}finally{
			$this->module->invoke('sqlite3_free',[$p]);
		}
	}
	public function query(string$sql,int$max_rows=10000):array{
		return$this->query_params($sql,[],$max_rows,false);
	}
	public function query_params(string$sql,array$params,int$max_rows=10000,bool$check_count=true):array{
		if(!array_is_list($params)){
			throw new \InvalidArgumentException("Parameters must be a positional list");
		}
		if(!$this->db){
			throw new \RuntimeException('SQLite connection closed');
		}
		if($max_rows<0){
			throw new \InvalidArgumentException('Negative row limit');
		}
		$m=$this->module;
		return$this->with_string($sql,function($s)use($m,$sql,$max_rows,$params,$check_count){
			$p=$this->alloc(8);
			$stmt=0;
			try{
				$m->memory()->write($p,str_repeat("\0",8));
				$rc=$m->invoke('sqlite3_prepare_v2',[$this->db,$s,strlen($sql)+1,$p,$p+4]);
				$stmt=$this->ptr($p);
				if($rc!==0){
					throw new \RuntimeException('SQLite prepare failed: '.$rc);
				}
				$tail=$this->ptr($p+4);
				if($tail<$s||$tail>$s+strlen($sql)||trim(substr($sql,$tail-$s))!==''){
					throw new \RuntimeException('Only one SQL statement supported');
				}
				if(!$stmt){
					if($params){
						throw new \InvalidArgumentException("No statement to bind");
					}
					return[];
				}
				if($check_count&&$m->invoke("sqlite3_bind_parameter_count",[$stmt])!==count($params)){
					throw new \InvalidArgumentException("Parameter count mismatch");
				}
				foreach($params as$i=>$value){
					$this->bind($stmt,$i+1,$value);
				}
				$rows=[];
				while(($rc=$m->invoke('sqlite3_step',[$stmt]))===100){
					if(count($rows)>=$max_rows){
						throw new \RuntimeException('SQLite row limit exceeded');
					}
					$row=[];
					$n=$m->invoke('sqlite3_column_count',[$stmt]);
					for($i=0;$i<$n;$i++){
						$t=$m->invoke('sqlite3_column_type',[$stmt,$i]);
						$row[]=match($t){
							1=>$m->invoke('sqlite3_column_int64',[$stmt,$i]),2=>$m->invoke('sqlite3_column_double',[$stmt,$i]),3,4=>$this->column_bytes($stmt,$i,$t),5=>null,default=>throw new \RuntimeException('Unknown SQLite column type'),
						};
					}
					$rows[]=$row;
				}
				if($rc!==101){
					throw new \RuntimeException('SQLite step failed: '.$rc);
				}
				return$rows;
			}finally{
				try{
					if($stmt){
						$m->invoke('sqlite3_finalize',[$stmt]);
					}
				}finally{
					$m->invoke('sqlite3_free',[$p]);
				}
			}
		});
	}
	public function prepare(string$sql):SqliteStatement{
		if(!$this->db){
			throw new \RuntimeException('SQLite connection closed');
		}
		$m=$this->module;
		$stmt=$this->with_string($sql,function($s)use($m,$sql){
			$p=$this->alloc(8);
			$stmt=0;
			$ok=false;
			try{
				$m->memory()->write($p,str_repeat("\0",8));
				$rc=$m->invoke('sqlite3_prepare_v2',[$this->db,$s,strlen($sql)+1,$p,$p+4]);
				$stmt=$this->ptr($p);
				$tail=$this->ptr($p+4);
				if($rc!==0){
					throw new \RuntimeException('SQLite prepare failed: '.$rc);
				}
				if(!$stmt||$tail<$s||$tail>$s+strlen($sql)||trim(substr($sql,$tail-$s))!==''){
					throw new \RuntimeException('Expected one SQL statement');
				}
				$ok=true;
				return$stmt;
			}finally{
				try{
					if(!$ok&&$stmt){
						$m->invoke('sqlite3_finalize',[$stmt]);
					}
				}finally{
					$m->invoke('sqlite3_free',[$p]);
				}
			}
		});
		return new SqliteStatement(
			function(array$params,int$max_rows)use($m,$stmt){
				if(!array_is_list($params)||$max_rows<0){
					throw new \InvalidArgumentException('Invalid parameters or row limit');
				}
				$m->invoke('sqlite3_reset',[$stmt]); // May return the previous step error.
				if($m->invoke('sqlite3_clear_bindings',[$stmt])!==0){
					throw new \RuntimeException('SQLite clear bindings failed');
				}
				if($m->invoke('sqlite3_bind_parameter_count',[$stmt])!==count($params)){
					throw new \InvalidArgumentException('Parameter count mismatch');
				}
				foreach($params as$i=>$v){
					$this->bind($stmt,$i+1,$v);
				}
				$rows=[];
				try{
					while(($rc=$m->invoke('sqlite3_step',[$stmt]))===100){
						if(count($rows)>=$max_rows){
							throw new \RuntimeException('SQLite row limit exceeded');
						}
						$row=[];
						$n=$m->invoke('sqlite3_column_count',[$stmt]);
						for($i=0;$i<$n;$i++){
							$t=$m->invoke('sqlite3_column_type',[$stmt,$i]);
							$row[]=match($t){
								1=>$m->invoke('sqlite3_column_int64',[$stmt,$i]),2=>$m->invoke('sqlite3_column_double',[$stmt,$i]),3,4=>$this->column_bytes($stmt,$i,$t),5=>null,default=>throw new \RuntimeException('Unknown SQLite column type'),
							};
						}
						$rows[]=$row;
					}
					if($rc!==101){
						throw new \RuntimeException('SQLite step failed: '.$rc);
					}
					return$rows;
				}finally{
					$m->invoke('sqlite3_reset',[$stmt]);
				}
			},
			fn()=>$m->invoke('sqlite3_finalize',[$stmt]),
		);
	}
	public function begin():void{
		$this->query('BEGIN');
	}
	public function commit():void{
		$this->query('COMMIT');
	}
	public function rollback():void{
		$this->query('ROLLBACK');
	}
	public function transaction(callable$fn):mixed{
		$this->begin();
		try{
			$result=$fn($this);
			$this->commit();
			return$result;
		}catch(\Throwable$e){
			try{
				$this->rollback();
			}catch(\Throwable$rollback){
				throw new \RuntimeException('Rollback failed: '.$rollback->getMessage(),0,$e);
			}
			throw$e;
		}
	}
	private function bind(int$stmt,int$index,mixed$value):void{
		$m=$this->module;
		if($value===null){
			$rc=$m->invoke('sqlite3_bind_null',[$stmt,$index]);
		}elseif(is_int($value)){
			$rc=$m->invoke('sqlite3_bind_int64',[$stmt,$index,$value]);
		}elseif(is_float($value)){
			$rc=$m->invoke('sqlite3_bind_double',[$stmt,$index,$value]);
		}elseif(is_string($value)||$value instanceof SqliteBlob){
			$blob=$value instanceof SqliteBlob;
			$bytes=$blob?$value->bytes:$value;
			$p=$this->alloc(strlen($bytes)+1);
			try{
				$m->memory()->write($p,$bytes."\0");
				$rc=$m->invoke($blob?'sqlite3_bind_blob':'sqlite3_bind_text',[$stmt,$index,$p,strlen($bytes),-1]);
			}finally{
				$m->invoke('sqlite3_free',[$p]);
			}
		}else{
			throw new \InvalidArgumentException('Unsupported SQLite parameter type');
		}
		if($rc!==0){
			throw new \RuntimeException('SQLite bind failed: '.$rc);
		}
	}
	private function column_bytes(int$stmt,int$i,int$type):string{
		$p=$this->module->invoke($type===3?'sqlite3_column_text':'sqlite3_column_blob',[$stmt,$i]);
		$n=$this->module->invoke('sqlite3_column_bytes',[$stmt,$i]);
		if($n===0){
			return'';
		}
		if(!$p||$n<0){
			throw new \RuntimeException('Invalid SQLite column buffer');
		}
		return$this->module->memory()->read($p,$n);
	}
	private function snapshot_ready(string$export):void{
		if(!$this->db){
			throw new \RuntimeException('SQLite connection closed');
		}
		if(!in_array($export,array_column($this->module->inspect()['exports'],'name'),true)){
			throw new \RuntimeException('Missing SQLite export: '.$export);
		}
	}
	private function diagnostic(string$name,array$args):mixed{
		$this->snapshot_ready($name);
		return$this->module->invoke($name,$args);
	}
	private function diagnostic_string(string$name,array$args):string{
		$p=$this->diagnostic($name,$args);
		$m=$this->module->memory();
		if($p<=0||$p>=$m->size()*65536){
			throw new \RuntimeException('Invalid diagnostic pointer');
		}
		$s=$m->read($p,min(4096,$m->size()*65536-$p));
		$end=strpos($s,"\0");
		if($end===false){
			throw new \RuntimeException('Unterminated diagnostic string');
		}
		return substr($s,0,$end);
	}
	public function version():string{
		return$this->diagnostic_string('sqlite3_libversion',[]);
	}
	public function error_message():string{
		return$this->diagnostic_string('sqlite3_errmsg',[$this->db]);
	}
	public function extended_error_code():int{
		return$this->diagnostic('sqlite3_extended_errcode',[$this->db]);
	}
	public function changes():int{
		return$this->diagnostic('sqlite3_changes',[$this->db]);
	}
	public function last_insert_row_id():int{
		return$this->diagnostic('sqlite3_last_insert_rowid',[$this->db]);
	}
	public function in_transaction():bool{
		return$this->diagnostic('sqlite3_get_autocommit',[$this->db])===0;
	}
	public function serialize(int$max_bytes=16777216):string{
		$this->snapshot_ready('sqlite3_serialize');
		if($max_bytes<0){
			throw new \InvalidArgumentException('Negative snapshot limit');
		}
		$m=$this->module;
		$size=$this->alloc(8);
		$data=0;
		try{
			$m->memory()->write($size,str_repeat("\0",8));
			$data=$this->with_string('main',fn($schema)=>$m->invoke('sqlite3_serialize',[$this->db,$schema,$size,0]));
			$n=unpack('P',$m->memory()->read($size,8))[1];
			if(!$data||$n<0||$n>$max_bytes){
				throw new \RuntimeException('Invalid or oversized SQLite snapshot');
			}
			return$m->memory()->read($data,$n);
		}finally{
			try{
				if($data){
					$m->invoke('sqlite3_free',[$data]);
				}
			}finally{
				$m->invoke('sqlite3_free',[$size]);
			}
		}
	}
	public function deserialize(string$bytes,int$max_bytes=16777216):void{
		$this->snapshot_ready('sqlite3_deserialize');
		$n=strlen($bytes);
		if($n===0||$n>$max_bytes||$n>2147483647){
			throw new \InvalidArgumentException('Invalid snapshot size');
		}
		$m=$this->module;
		$this->with_string('main',function($schema)use($m,$bytes,$n){
			$p=$this->alloc($n);
			$transferred=false;
			try{
				$m->memory()->write($p,$bytes);
				// FREEONCLOSE | RESIZEABLE: SQLite owns the buffer even on a returned error.
				$transferred=true;
				$rc=$m->invoke('sqlite3_deserialize',[$this->db,$schema,$p,$n,$n,3]);
				if($rc!==0){
					throw new \RuntimeException('SQLite deserialize failed: '.$rc);
				}
			}finally{
				if(!$transferred){
					$m->invoke('sqlite3_free',[$p]);
				}
			}
		});
	}
	public function save_snapshot(string$path,int$max_bytes=16777216):void{
		$bytes=$this->serialize($max_bytes);
		$tmp=tempnam(dirname($path),'.wasm-snapshot-');
		if($tmp===false){
			throw new \RuntimeException('Snapshot temporary file failed');
		}
		try{
			if(file_put_contents($tmp,$bytes)!==strlen($bytes)||!rename($tmp,$path)){
				throw new \RuntimeException('Snapshot write failed');
			}
		}finally{
			if(is_file($tmp)){
				unlink($tmp);
			}
		}
	}
	public function load_snapshot(string$path,int$max_bytes=16777216):void{
		if($max_bytes<1||$max_bytes>=PHP_INT_MAX){
			throw new \InvalidArgumentException('Invalid snapshot limit');
		}
		$bytes=file_get_contents($path,false,null,0,$max_bytes+1);
		if($bytes===false){
			throw new \RuntimeException('Snapshot read failed');
		}
		$this->deserialize($bytes,$max_bytes);
	}
	public function close():void{
		if($this->db){
			$rc=$this->module->invoke($this->close_export,[$this->db]);
			if($rc!==0){
				throw new \RuntimeException('SQLite close failed: '.$rc);
			}
			$this->db=0;
		}
	}
}
