<?php
declare(strict_types=1);
namespace SQLite;
final class SqliteBlob{
	public function __construct(public readonly string$bytes){}
}
