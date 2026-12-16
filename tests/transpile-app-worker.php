<?php
$app=$argv[1];
$root=$argv[2];
require$root.'/vendor/autoload.php';
$t=hrtime(true);
$factory=require$argv[3];
$load=(hrtime(true)-$t)/1e6;
function check($a,$b){
	if($a!==$b){
		throw new LogicException(var_export([$a,$b],true));
	}
}
$t=hrtime(true);
$work=0.0;
if($app==='QuickJS'){
	$o=QuickJS\QuickJS::create(factory:$factory);
	$init=(hrtime(true)-$t)/1e6;
	try{
		check($o->eval('6*7'),42);
		check($o->eval('[1,2,3].map(x=>x*7)'),[7,14,21]);
		check($o->eval('JSON.parse(JSON.stringify({x:42}))'),['x'=>42]);
		$o->register_function('multiply',fn($a,$b)=>$a*$b);
		check($o->eval('multiply(6,7)'),42);
		check($o->eval_await('Promise.resolve(42)'),42);
		try{
			$o->eval('throw new Error("bad")');
			throw new LogicException('missing exception');
		}catch(QuickJS\QuickJSException$e){
		}
		check($o->eval('7'),7);
		$o->set_memory_limit(8388608);
		check($o->eval('42'),42);
		$work=(hrtime(true)-$t)/1e6;
	}finally{
		$o->close();
	}
}else{
	$engine=SQLite\Sqlite::create(factory:$factory);
	$o=$engine->open();
	$init=(hrtime(true)-$t)/1e6;
	try{
		$o->exec('CREATE TABLE t(id INTEGER PRIMARY KEY, v INTEGER)');
		$o->exec('INSERT INTO t VALUES (1,10),(2,20),(3,30)');
		check($o->query('SELECT v FROM t WHERE id=?',[2]),[['v'=>20]]);
		try{
			$o->transaction(function($db){
				$db->exec('UPDATE t SET v=v+1');
				throw new RuntimeException('rollback');
			});
			throw new LogicException('missing rollback');
		}catch(RuntimeException$e){
		}
		check($o->query('SELECT sum(v) AS total FROM t'),[['total'=>60]]);
		$work=(hrtime(true)-$t)/1e6;
	}finally{
		$o->close();
	}
}
echo json_encode(['app'=>$app,'load_ms'=>$load,'init_ms'=>$init,'workload_ms'=>$work,'peak_bytes'=>memory_get_peak_usage(),'file_bytes'=>filesize($argv[3])],JSON_PRETTY_PRINT),"\n";
