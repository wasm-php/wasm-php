<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
$js=QuickJS\QuickJS::create();
try{
	$js->set('order',['quantity'=>3,'unitPrice'=>20]);
	$js->register_function('multiply',static fn($a,$b)=>$a*$b);
	echo$js->eval('multiply(order.quantity, order.unitPrice)'),PHP_EOL;
	echo$js->eval_await('Promise.resolve(42)'),PHP_EOL;
}finally{
	$js->close();
}
