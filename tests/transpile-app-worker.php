<?php
$app=$argv[1];
$root=$argv[2];
$t=hrtime(true);
$factory=require$argv[3];
$load=(hrtime(true)-$t)/1e6;
foreach(glob($root.'/examples/'.$app.'/src/*.php')as$p){
	require_once$p;
}
$t=hrtime(true);
$m=$app==='QuickJS'?QuickJS\QuickJSEmscripten::instantiate($factory):SQLite\SqliteEmscripten::instantiate($factory);
$init=(hrtime(true)-$t)/1e6;
function check($a,$b){
	if($a!==$b){
		throw new LogicException(var_export([$a,$b],true));
	}
}
$t=hrtime(true);
if($app==='QuickJS'){
	$o=new QuickJS\QuickJS($m);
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
	}check($o->eval('7'),7);
	$o->set_memory_limit(8388608);
	check($o->eval('42'),42);
	$o->close();
}else{
	$o=new SQLite\Sqlite($m);
	$o->query('CREATE TABLE t(id INTEGER PRIMARY KEY, v INTEGER)');
	$o->query('INSERT INTO t VALUES (1,10),(2,20),(3,30)');
	check($o->query_params('SELECT v FROM t WHERE id=?',[2]),[[20]]);
	$o->begin();
	$o->query('UPDATE t SET v=v+1');
	$o->rollback();
	check($o->query('SELECT sum(v) FROM t'),[[60]]);
	$o->close();
}
echo json_encode(['app'=>$app,'load_ms'=>$load,'init_ms'=>$init,'workload_ms'=>(hrtime(true)-$t)/1e6,'compiled'=>$m->compiled_count(),'peak_bytes'=>memory_get_peak_usage(),'file_bytes'=>filesize($argv[3])],JSON_PRETTY_PRINT),"\n";
