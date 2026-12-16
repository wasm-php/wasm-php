<?php
declare(strict_types=1);
namespace SQLite;
final class SqliteStatement{
	private bool$closed=false;
	public function __construct(private \Closure$execute,private \Closure$finalize){}
	public function execute(array$params=[],int$max_rows=10000):array{
		if($this->closed){
			throw new \RuntimeException('SQLite statement closed');
		}
		return($this->execute)($params,$max_rows);
	}
	public function close():void{
		if($this->closed){
			return;
		}
		$this->closed=true;
		$rc=($this->finalize)();
		if($rc!==0){
			throw new \RuntimeException('SQLite finalize failed: '.$rc);
		}
	}
	public function __destruct(){
		try{
			$this->close();
		}catch(\Throwable){
		}
	}
	private function __clone(){}
}
