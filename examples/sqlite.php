<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
$engine=SQLite\Sqlite::create();
$db=$engine->open();
try{
	$db->exec('CREATE TABLE orders(id INTEGER PRIMARY KEY, total INTEGER)');
	$db->transaction(function($db){
		$db->exec('INSERT INTO orders VALUES (?, ?)',[1,60]);
		$db->exec('INSERT INTO orders VALUES (?, ?)',[2,40]);
	});
	$rows=$db->query('SELECT total FROM orders WHERE id = ?',[1]);
	echo$rows[0]['total'],PHP_EOL;
}finally{
	$db->close();
}
