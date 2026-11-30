<?php
declare(strict_types=1);
$erpRoot=$argv[1]??'';
if(!is_dir($erpRoot.'/src')){fwrite(STDERR,"Pass the real ERP source directory as the first argument.\n");exit(1);}
spl_autoload_register(static function(string $class)use($erpRoot):void{if(str_starts_with($class,'MiniErp\\')){ $p=$erpRoot.'/src/'.str_replace('\\','/',substr($class,8)).'.php';if(is_file($p))require $p;}});
require dirname(__DIR__).'/php/Support.php';require dirname(__DIR__).'/php/Context.php';
use MiniErp\shared\database\Connection;
use MiniErp\shared\database\TransactionManager;
use SalesOeQa\Clock;
use SalesOeQa\Context;
use SalesOeQa\FixtureError;
use SalesOeQa\ObservedConnection;

final class MemoryConnection implements Connection {
    public array $rows=[];public array $saved=[];public string $schema='QA_TEST';public int $commits=0;public int $rollbacks=0;
    public function query(string $sql,array $parameters=[]):array{if(str_contains($sql,'SCHEMA_NAME'))return [['SCHEMA_NAME'=>$this->schema]];if(str_contains($sql,'COUNT(*)'))return [['SALES_LINE_ID'=>'1','N'=>count($this->rows)]];return [];}
    public function execute(string $sql,array $parameters=[]):int{$this->rows[]=$sql;return 1;}
    public function executeSchema(string $sql):void{throw new RuntimeException('DDL should not be reached');}
    public function begin():void{$this->saved=$this->rows;}
    public function commit():void{$this->commits++;}
    public function rollback():void{$this->rows=$this->saved;$this->rollbacks++;}
}
$checks=0;
function check(bool $condition,string $message):void{global $checks;if(!$condition)throw new RuntimeException($message);$checks++;}
function mustThrow(callable $fn,string $class):Throwable{try{$fn();}catch(Throwable $e){check($e instanceof $class,'Unexpected exception '.get_class($e));return $e;}throw new RuntimeException('Expected exception '.$class);}

$clock=new Clock('2026-11-26','Asia/Kolkata');check($clock->today()==='2026-11-26','date injection');
$clock->setInstant('2026-11-25T18:29:59Z');check($clock->today()==='2026-11-25','before local midnight');
$clock->setInstant('2026-11-25T18:30:00Z');check($clock->today()==='2026-11-26','after local midnight');
$clock->setDate('2028-02-29');check($clock->today()==='2028-02-29','valid leap day');mustThrow(fn()=>$clock->setDate('2027-02-29'),FixtureError::class);
$memory=new MemoryConnection();Context::guardSchema($memory,'QA_TEST');$memory->schema='PRODUCTION';
mustThrow(fn()=>Context::guardSchema($memory,'QA_TEST'),FixtureError::class);check($memory->rows===[],'schema rejection performed no writes');

foreach(['availability-unavailable','reservation-rejected','release-rejected','oe-persistence-failed','before-commit-rejected']as$fault){
    $memory=new MemoryConnection();$db=new ObservedConnection($memory);$db->arm($fault);
    mustThrow(fn()=>(new TransactionManager($db))->run(function($tx)use($fault){
        if($fault==='availability-unavailable')$tx->query('SELECT ON_HAND FROM ME_INV_STOCK_BALANCE FOR UPDATE');
        elseif($fault==='reservation-rejected')$tx->execute('INSERT INTO ME_INV_RESERVATION VALUES (1)');
        elseif($fault==='release-rejected')$tx->execute('UPDATE ME_INV_STOCK_BALANCE SET RESERVED = RESERVED - :quantity');
        elseif($fault==='oe-persistence-failed')$tx->execute("UPDATE ME_OE_DOCUMENTS SET STATUS = 'SUBMITTED'");
        else $tx->execute('INSERT INTO ME_INV_RESERVATION VALUES (1)');
    }),MiniErp\shared\database\DatabaseError::class);
    check($db->faultsTriggered===1,'fault fired exactly once');check($memory->commits===0,'uncommitted fault did not commit');check($memory->rows===[],'fault rolled back all preceding mutations');
}
$memory=new MemoryConnection();$db=new ObservedConnection($memory);$db->arm('commit-response-lost');
mustThrow(fn()=>(new TransactionManager($db))->run(fn($tx)=>$tx->execute('INSERT INTO ME_INV_RESERVATION VALUES (1)')),MiniErp\shared\AppError::class);
check($memory->commits===1,'lost response follows real commit');check(count($memory->rows)===1,'committed mutation retained');check($memory->rollbacks===0,'did not pretend a committed mutation rolled back');
mustThrow(fn()=>$db->executeSchema('DROP TABLE ANYTHING'),FixtureError::class);
$memory=new MemoryConnection();$db=new ObservedConnection($memory);$db->observeOrder(7,'11');$db->begin();
$db->execute('INSERT INTO ME_INV_RESERVATION VALUES (1)');$db->execute('INSERT INTO ME_INV_RESERVATION VALUES (2)');
check($db->maxActiveDuplicates===2,'observed a duplicate before rollback');$db->rollback();check($memory->rows===[],'duplicate mutations rolled back');check($db->maxActiveDuplicates===2,'rollback did not erase observed duplicate evidence');
echo json_encode(['unit_checks'=>$checks,'live_oracle'=>false,'errors'=>[]],JSON_PRETTY_PRINT)."\n";
