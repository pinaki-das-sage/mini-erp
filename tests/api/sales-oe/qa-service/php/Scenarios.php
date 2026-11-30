<?php
declare(strict_types=1);
namespace SalesOeQa;

use MiniErp\inventory\ReservationService;
use MiniErp\shared\database\OciConnection;
use MiniErp\shared\database\TransactionContext;
use MiniErp\shared\database\TransactionManager;
use MiniErp\shared\security\Actor;

final class Scenarios
{
    public const IMPLEMENTED = [10,11,12,13,14,40,45,48,49,52,64,78,85,91,105,110,117];
    public function __construct(private readonly Context $c) {}
    public function run(int $case, string $variant): array {
        return match ($case) {
            10,11,12 => $this->stock($case), 13,52 => $this->fault($case,$variant), 14 => $this->competition(),
            40 => $this->standalone(), 45 => $this->integrity(), 48,49 => $this->returnDelete($case,$variant),
            64 => $this->replaceSource($variant), 78 => $this->unauthorizedEvent($variant), 85 => $this->invoiceSource($variant), 91 => $this->quoteWithoutStock($variant),
            105 => $this->externalCommit(), 110 => $this->fractional(), 117 => $this->calendar($variant),
            default => throw new FixtureError(424,'LOGISTICS_OWNER_REQUIRED','This case requires the missing Logistics owner module (Trip creation, persisted event history, and supported callbacks). The service does not fabricate Logistics evidence.')
        };
    }
    private function stock(int $case): array {
        $c=$this->c; $available=$case===11?24:25; $quantities=$case===12?['15','15']:['25'];
        $o=$c->draftOrder($quantities); $id=$c->documentId($o['order_number']); $c->stock($available);
        $before=$c->state($o); $trace=count($c->db->trace); $response=$c->action($o); $after=$c->state($o);
        return ['before'=>$before,'response'=>$response,'after'=>$after,'inventory'=>[
            ...$c->inventoryEvidence($id,$trace),'available'=>Context::decimal3((string)$available),
            'requested'=>Context::decimal3((string)array_sum(array_map('intval',$quantities))),
            'line_quantities'=>array_map(Context::decimal3(...),$quantities)]];
    }
    private function fault(int $case,string $variant): array {
        $c=$this->c; $o=$c->draftOrder(); $c->stock(25);
        $release=str_contains($variant,'release');
        if($release)$o=$c->requireResult($c->action($o),'Submit release fixture Order');
        $before=$c->state($o); $id=$c->documentId($o['order_number']);
        $fault=match($variant){
            'availability-confirmed-unavailable'=>'availability-unavailable',
            'reservation-confirmed-rejection'=>'reservation-rejected',
            'failure-before-commit'=>'oe-persistence-failed',
            default=>'commit-response-lost'
        };
        $trace=count($c->db->trace);$c->db->arm($fault);$start=microtime(true);
        try{$response=$c->action($o,$release?'return_to_draft':'submit');}
        finally{$c->db->fault='';}
        if($c->db->faultsTriggered!==1)throw new FixtureError(422,'FAULT_NOT_REACHED','The application rejected the operation before the requested fault point. This is not a successful failure-injection test.');
        $retry=null;
        if($fault==='commit-response-lost'){
            $original=$c->lastActionInput;
            $retry=$c->call('order.'.($release?'return_to_draft':'submit').'.exact-retry',fn()=>$c->orders()->action($c->actor,$o['order_number'],$release?'return_to_draft':'submit',$original));
        }
        $recovery=$c->recovery($o,$start);
        if($retry!==null){$recovery['completed']=$recovery['completed']&&$retry['status']===200;$recovery['exact_retry_performed']=true;}
        return ['before'=>$before,'response'=>$response,'after'=>$c->state($o),'inventory'=>$c->inventoryEvidence($id,$trace),
            'recovery'=>$recovery,'retry_response'=>$retry,'fault'=>['mode'=>$fault,'triggered'=>$c->db->faultsTriggered]];
    }
    private function competition():array {
        $c=$this->c;$a=$c->draftOrder();$b=$c->draftOrder();$c->stock(25);
        $race=$c->parallelSubmit([$a,$b]);$aNow=$c->state($a)['order'];$bNow=$c->state($b)['order'];
        $stock=$c->db->query('SELECT ON_HAND - RESERVED AS AVAILABLE FROM ME_INV_STOCK_BALANCE WHERE COMPANY_ID = :company_id AND PRODUCT_ID = :product_id',
            ['company_id'=>$c->actor->companyId,'product_id'=>$c->config['productId']])[0]['AVAILABLE'];
        return [...$race,'orders'=>[$aNow,$bNow],'inventory'=>['reservations'=>[
            ...$c->reservations($c->documentId($a['order_number'])),...$c->reservations($c->documentId($b['order_number']))],
            'available_after'=>Context::decimal3((string)$stock)],
            'concurrency_scope'=>'Both real Oracle workers enter the same stock-lock barrier. This does not prove every possible Oracle lock ordering.'];
    }
    private function standalone():array {
        $c=$this->c;$customer=$c->customer();$c->setup['customer']=$customer;$c->stock(25);$trace=count($c->db->trace);
        $create=$c->call('order.create',fn()=>$c->orders()->create($c->actor,[
            'customer_code'=>$customer['customer_code'],'warehouse_id'=>$c->config['warehouseId'],'order_date'=>$c->clock->today(),
            'notes'=>$c->request['run_marker'],'lines'=>[['product_id'=>$c->config['productId'],'quantity'=>'25','unit_price'=>'1.00','description'=>'QA standalone fixture']]]));
        $o=$c->requireResult($create,'Standalone Order requirement');$id=$c->documentId($o['order_number']);$c->recordIds[]=$o['order_number'];
        $callsBefore=$c->inventoryEvidence($id,$trace)['availability_calls'];$response=$c->action($o);
        return ['create_response'=>$create,'draft'=>$o,'response'=>$response,'after'=>$c->state($o),
            'inventory'=>[...$c->inventoryEvidence($id,$trace),'calls_before_submit'=>$callsBefore]];
    }
    private function integrity():array {
        $c=$this->c;$customer=$c->customer();$c->setup['customer']=$customer;$q=$c->quote($customer);$qId=$c->documentId($q['quote_number']);
        $child=$c->sourceOrder($customer,$c->clock->today());
        $c->transaction(function(TransactionContext $tx)use($c,$qId,$child){
            $tx->execute("UPDATE ME_OE_DOCUMENTS SET STATUS = 'DRAFT' WHERE CNY# = :company_id AND RECORD# = :id",['company_id'=>$c->actor->companyId,'id'=>$child['id']]);
            $tx->execute('INSERT INTO ME_OE_SOURCE_LINKS (CNY#, SOURCE_DOCUMENT_RECORD#, TARGET_DOCUMENT_RECORD#) VALUES (:company_id,:source_id,:target_id)',
                ['company_id'=>$c->actor->companyId,'source_id'=>$qId,'target_id'=>$child['id']]);
        });
        $snapshot=fn()=>['parent'=>$c->quotes()->get($c->actor,$q['quote_number']),'source_claims'=>$c->claims($qId)];
        $before=$snapshot();$response=$c->call('quote.delete',fn()=>$c->quotes()->action($c->actor,$q['quote_number'],'delete',['expected_version'=>$q['current_version']]));
        return ['before'=>$before,'response'=>$response,'after'=>$snapshot()];
    }
    private function returnDelete(int $case,string $variant):array {
        if(in_array($variant,['current-trip','prior-history-no-current-trip'],true))throw new FixtureError(424,'LOGISTICS_OWNER_REQUIRED','This variant needs actual Trip/history fixtures from the missing Logistics module.');
        $c=$this->c;$o=$c->draftOrder();$c->stock(25);$o=$c->requireResult($c->action($o),'Submit lifecycle fixture');$id=$c->documentId($o['order_number']);
        if($variant==='invoice-reference'){
            $number=$o['invoice_number']??null;
            if(!$number)throw new FixtureError(422,'INVOICE_FIXTURE_REQUIRED','Order Submit did not return an Invoice fixture.');
            $i=$c->invoices()->get($c->actor,$number);$c->recordIds[]=$number;
            $c->requireResult($c->call('invoice.submit',fn()=>$c->invoices()->action($c->actor,$number,'submit',['expected_version'=>$i['current_version']])),'Submit downstream Invoice');
        }
        $snapshot=function()use($c,$o,$id){return [...$c->state($o),'source_claims'=>$c->claims($id)];};
        $before=$snapshot();$start=microtime(true);$trace=count($c->db->trace);
        $actor=$variant==='non-admin-return'?new Actor('qa-fixture-denied','qa-fixture-denied',[],$c->actor->companyId,false):$c->actor;
        $fault=$variant==='release-confirmed-rejection'?'release-rejected':($variant==='release-committed-response-lost'?'commit-response-lost':'');
        $c->db->arm($fault);
        try{$response=$c->action($o,$case===49?'delete':'return_to_draft',$actor,$variant==='history-unavailable');}
        finally{$c->db->fault='';}
        if($fault!==''&&$c->db->faultsTriggered!==1)throw new FixtureError(422,'FAULT_NOT_REACHED','Requested release fault was not reached; the application rejected the action earlier.');
        $after=$snapshot();
        return ['before'=>$before,'response'=>$response,'after'=>$after,'inventory'=>$c->inventoryEvidence($id,$trace),
            'recovery'=>$after['order']===null?['completed'=>$c->reservations($id)===[],'elapsed_ms'=>(int)round((microtime(true)-$start)*1000),'method'=>'authoritative-state-readback']:$c->recovery($o,$start)];
    }
    private function replaceSource(string $variant):array {
        $c=$this->c;$o=$c->draftOrder();$oldId=$c->documentId($c->setup['quote']['quote_number']);
        $q=$c->quote($c->setup['customer']);$q=$c->requireResult($c->call('quote.submit',fn()=>$c->quotes()->action($c->actor,$q['quote_number'],'submit',['expected_version'=>$q['current_version']])),'Submit alternative source');
        $newId=$c->documentId($q['quote_number']);
        $snapshot=function()use($c,$o,$oldId,$newId){$state=$c->state($o);$target=$state['order'];$target['source_number']=$target['source_quote_number']??null;
            return ['target'=>$target,'old_source_claims'=>$c->claims($oldId),'new_source_claims'=>$c->claims($newId),'customer_balance'=>$state['customer_balance']];};
        $before=$snapshot();$input=['expected_version'=>$o['current_version'],'source_quote_number'=>$variant==='clear-source-success'?null:$q['quote_number']];
        if($variant==='clear-source-success')$input=[...$input,'customer_code'=>$c->setup['customer']['customer_code'],'warehouse_id'=>$c->config['warehouseId'],'lines'=>[['product_id'=>$c->config['productId'],'quantity'=>'25','unit_price'=>'1.00','description'=>'QA cleared source']]];
        if($variant==='source-replacement-failure-before-commit')$c->db->arm('before-commit-rejected');
        try{$response=$c->call('order.update',fn()=>$c->orders()->update($c->actor,$o['order_number'],$input));}
        finally{$c->db->fault='';}
        if($variant==='source-replacement-failure-before-commit'&&$c->db->faultsTriggered===0)throw new FixtureError(422,'FAULT_NOT_REACHED','The immutable-source guard rejected replacement before replacement work began; the requested rollback point cannot be exercised on this implementation.');
        return ['before'=>$before,'response'=>$response,'after'=>$snapshot(),'new_source_number'=>$q['quote_number']];
    }
    private function invoiceSource(string $variant):array {
        $c=$this->c;$o=$c->draftOrder();$c->stock(25);$o=$c->requireResult($c->action($o),'Submit Invoice-source fixture');
        $number=$o['invoice_number']??null;if(!$number)throw new FixtureError(422,'INVOICE_FIXTURE_REQUIRED','Order Submit did not create an Invoice.');
        $i=$c->invoices()->get($c->actor,$number);$c->recordIds[]=$number;
        if($variant==='claimed-source-normal-mutation-guard')return ['source_mutation'=>$c->action($o,'return_to_draft')];
        $sourceId=$c->documentId($o['order_number']);
        $c->transaction(fn(TransactionContext $tx)=>$tx->execute("UPDATE ME_OE_DOCUMENTS SET STATUS = 'DRAFT' WHERE CNY# = :company_id AND RECORD# = :id",['company_id'=>$c->actor->companyId,'id'=>$sourceId]));
        $snapshot=fn()=>[...$c->invoiceSnapshot($i),'source_claims'=>$c->claims($sourceId)];
        $before=$snapshot();$response=$c->call('invoice.submit',fn()=>$c->invoices()->action($c->actor,$number,'submit',['expected_version'=>$i['current_version']]));
        return ['before'=>$before,'response'=>$response,'after'=>$snapshot()];
    }
    private function unauthorizedEvent(string $variant):array {
        $c=$this->c;$o=$c->draftOrder();$c->stock(25);$o=$c->requireResult($c->action($o),'Submit authorization fixture');
        $provider=new \MiniErp\sales\orders\LogisticsOrderAdapter(new \MiniErp\logistics\SalesOrderProvider($c->db));
        $fulfillment=new \MiniErp\sales\orders\SalesFulfillment($c->db,$provider,new ReservationService($c->db,$provider->getPlannedQuantity(...)));
        $actor=new Actor('qa-fixture-denied','qa-fixture-denied',[],$c->actor->companyId,false);
        $method=match($variant){'unauthorized-assignment'=>'recordTripAssignment','unauthorized-cancellation'=>'recordTripCancellation',default=>'recordDelivery'};
        $event=match($variant){'unauthorized-assignment'=>'assignment','unauthorized-cancellation'=>'cancellation',default=>'delivery'};
        $payload=['expected_version'=>$o['current_version'],'event_reference'=>'qa-denied-'.bin2hex(random_bytes(8)),
            'trip_id'=>'1','lines'=>array_map(static fn($line)=>['line_id'=>$line['line_id'],'trip_line_id'=>'1'],$o['lines'])];
        $snapshot=function()use($c,$o):array{
            $history=[];
            foreach($c->db->query('SELECT EVENT_TYPE, ACTION_REFERENCE, DETAILS_JSON FROM ME_AUDIT WHERE COMPANY_ID = :company_id ORDER BY ID',['company_id'=>$c->actor->companyId])as$row){
                $details=json_decode($row['DETAILS_JSON']??'{}',true);
                if(($details['order_number']??null)===$o['order_number'])$history[]=$row;
            }
            return [...$c->state($o),'history'=>$history,'reservations'=>$c->reservations($c->documentId($o['order_number']))];
        };
        $before=$snapshot();
        $response=$c->call('fulfillment.'.$event.'.unauthorized',fn()=>$c->transaction(function(TransactionContext $tx)use($fulfillment,$actor,$o,$method,$payload){return $fulfillment->$method($tx,$actor,$o['order_number'],$payload);}));
        return ['before'=>$before,'response'=>$response,'after'=>$snapshot(),
            'authorization_scope'=>'Real Sales permission guard with a no-grant Actor. No Trip owner data is synthesized; HTTP token authentication is not exercised.'];
    }
    private function quoteWithoutStock(string $variant):array {
        $c=$this->c;$c->stock($variant==='insufficient-stock'?0:25);$customer=$c->customer();
        $holdSnapshot=fn()=>$c->db->query('SELECT RESERVATION_ID, SALES_ORDER_ID, SALES_LINE_ID, RESERVATION_STATUS FROM ME_INV_RESERVATION WHERE COMPANY_ID = :company_id AND PRODUCT_ID = :product_id ORDER BY RESERVATION_ID',
            ['company_id'=>$c->actor->companyId,'product_id'=>$c->config['productId']]);
        $reservationsBefore=$holdSnapshot();$trace=count($c->db->trace);
        $c->db->arm($variant==='inventory-availability-unavailable'?'availability-unavailable':'');
        try{
            $q=$c->quote($customer);$create=$c->evidence[array_key_last($c->evidence)];
            $response=$c->call('quote.submit',fn()=>$c->quotes()->action($c->actor,$q['quote_number'],'submit',['expected_version'=>$q['current_version']]));
        }finally{$c->db->fault='';}
        $calls=array_slice($c->db->trace,$trace);
        return ['create_response'=>['status'=>$create['status']],'response'=>$response,'after'=>['quote'=>$c->quotes()->get($c->actor,$q['quote_number'])],
            'inventory'=>['availability_calls'=>array_values(array_filter($calls,fn($e)=>$e['kind']==='query'&&$e['stock'])),
                'reservation_calls'=>array_values(array_filter($calls,fn($e)=>$e['kind']==='execute'&&$e['reservation'])),
                'reservations_before'=>$reservationsBefore, 'reservations_after'=>$holdSnapshot()]];
    }
    private function externalCommit():array {
        $c=$this->c;$o=$c->draftOrder();$c->stock(25);$id=$c->documentId($o['order_number']);
        $other=OciConnection::connect($c->appConfig);Context::guardSchema($other,$c->config['expectedSchema']);
        $reservations=new ReservationService($other,static fn():int=>0);
        (new TransactionManager($other))->run(function(TransactionContext $tx)use($c,$o,$id,$reservations){
            foreach($o['lines'] as $line)$reservations->reserveStock($c->actor,$tx,(int)$id,(int)$line['line_id'],(int)$line['product_id'],(int)$line['quantity']);
        });
        $committed=$c->reservations($id);$before=$c->state($o);$c->db->arm('oe-persistence-failed');$start=microtime(true);
        try{$response=$c->action($o);}finally{$c->db->fault='';}
        if($c->db->faultsTriggered!==1)throw new FixtureError(422,'FAULT_NOT_REACHED','OE persistence fault was not reached after the external reservation commit.');
        return ['before'=>$before,'response'=>$response,'after'=>$c->state($o),
            'inventory'=>[...$c->inventoryEvidence($id),'commit_confirmed'=>$committed!==[]],
            'recovery'=>$c->recovery($o,$start),
            'scope_note'=>'No compensation is performed to manufacture recovery. If the application leaves Draft plus an active hold, recovery.completed is false.'];
    }
    private function fractional():array {
        // Let the actual application decide whether fractional quantities are supported.
        // No direct SQL changes bypass its whole-number validation.
        $c=$this->c;$o=$c->draftOrder(['0.100','0.200']);
        throw new FixtureError(424,'FRACTIONAL_INVENTORY_CONTRACT_REQUIRED','Fractional setup was accepted, but the current Inventory interface accepts integer quantities. Its owner must provide a decimal-capable reservation implementation before this integration variant can run.');
    }
    private function calendar(string $variant):array {
        $c=$this->c;
        if(in_array($variant,['before-business-midnight','after-business-midnight'],true)){
            $local=$variant==='before-business-midnight'?'2026-11-25T23:59:59':'2026-11-26T00:00:00';
            $instant=new \DateTimeImmutable($local,new \DateTimeZone($c->config['businessTimezone']));$c->clock->setInstant($instant->format(DATE_ATOM));
            $customer=$c->customer();$q=$c->quote($customer,['1']);return ['default_date'=>$q['quote_date'],'controlled_business_date'=>$c->clock->today(),'frozen_instant'=>$instant->format(DATE_ATOM)];
        }
        if($variant==='leap-year-due-dates'){
            $c->clock->setDate('2028-02-28');$dates=[];foreach(['DUE_ON_RECEIPT','NET_15','NET_30']as$terms)$dates[]=$c->draftInvoice('2028-02-28',$terms)['due_date'];
            return ['due_dates'=>$dates];
        }
        if($variant==='year-end-due-date'){$c->clock->setDate('2026-12-31');return ['due_date'=>$c->draftInvoice('2026-12-31','NET_15')['due_date']];}
        if($variant==='invalid-leap-day'){
            $c->clock->setDate('2027-02-28');$customer=$c->customer();$c->setup['customer']=$customer;
            $snapshot=fn()=>['documents'=>$c->db->query('SELECT DOCUMENT_NUMBER FROM ME_OE_DOCUMENTS WHERE CNY# = :company_id AND CUSTOMER_RECORD# = :id ORDER BY RECORD#',['company_id'=>$c->actor->companyId,'id'=>$customer['id']]),'customer_balance'=>$c->balance()];
            $before=$snapshot();$response=$c->call('quote.create',fn()=>$c->quotes()->create($c->actor,['customer_code'=>$customer['customer_code'],'warehouse_id'=>$c->config['warehouseId'],'quote_date'=>'2027-02-29',
                'lines'=>[['product_id'=>$c->config['productId'],'quantity'=>'1','unit_price'=>'1.00','description'=>'QA invalid leap fixture']]]));
            return ['before'=>$before,'response'=>$response,'after'=>$snapshot()];
        }
        $c->clock->setDate('2026-11-25');$i=$c->draftInvoice('2026-11-25');$i=$c->requireResult($c->call('invoice.submit',fn()=>$c->invoices()->action($c->actor,$i['invoice_number'],'submit',['expected_version'=>$i['current_version']])),'Submit payment date fixture');
        $before=$c->invoiceSnapshot($i);$response=$c->call('payment.create',fn()=>$c->payments()->record($c->actor,$i['invoice_number'],['expected_version'=>$i['current_version'],'payment_amount'=>'1.00','payment_date'=>'2026-11-26','payment_reference'=>$c->request['run_marker'],'action_reference'=>'qa-'.bin2hex(random_bytes(12))]));
        return ['before'=>$before,'response'=>$response,'after'=>$c->invoiceSnapshot($i)];
    }
}
