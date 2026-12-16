<?php
declare(strict_types=1);
require __DIR__.'/spec/text-syntax.php';
foreach([
	['(module (elem))','unexpected token'],
	['(elem $x declare)','unexpected token'],
	['(elem (table 0) (offset (i32.const 0)))','unexpected token'],
	['(elem $x func) (; nested (; comment ;) ;) (elem $x func)','duplicate elem segment'],
	['(elem $x func) (elem $y func)',null],
	['(elem (i32.const 0))',null],
	['(elem (table 0) (i32.const 0) func)',null],
	['(table funcref (elem))',null],
	['(data (i32.const 0) "(elem)")',null],
	['(module (data $d "") (data $d ""))','duplicate data segment'],
	['(data $d "") (; nested (; comment ;) ;) (data $d "")','duplicate data segment'],
	['(data $d "") (data $e "")',null],
	['(data "") (data "")',null],
	['(data $d "") (elem $d func)',null],
]as[$source,$expected]){
	if(elementTextDiagnostic($source)!==$expected){
		throw new RuntimeException('Unexpected diagnostic: '.$source);
	}
}
echo"Element text regression passed (14 cases)\n";
