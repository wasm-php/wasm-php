<?php
declare(strict_types=1);
namespace QuickJS;
final class QuickJSException extends \RuntimeException{
	public function __construct(public readonly int$status,public readonly string$detail){
		parent::__construct('QuickJS error: '.($detail!==''?$detail:'bridge status '.$status),$status);
	}
}
