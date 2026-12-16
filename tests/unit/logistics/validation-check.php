<?php
declare(strict_types=1);
spl_autoload_register(static function(string $name): void {
    $prefix='MiniErp\\';
    if (str_starts_with($name,$prefix)) { require dirname(__DIR__, 3).'/src/'.str_replace('\\','/',substr($name,strlen($prefix))).'.php'; }
});
use MiniErp\shared\AppError;
use MiniErp\sales\BusinessDate;
use MiniErp\logistics\vehicle\VehicleValidator;
use MiniErp\logistics\vehicle\VehicleRepository;
use MiniErp\logistics\vehicle\VehicleService;
use MiniErp\logistics\driver\DriverValidator;
use MiniErp\logistics\driver\DriverRepository;
use MiniErp\logistics\trip\TripRepository;
use MiniErp\logistics\trip\TripService;
use MiniErp\shared\security\Actor;
use MiniErp\shared\database\Connection;
use MiniErp\shared\database\TransactionContext;
$checks=0;
function check(bool $ok,string $label): void {global $checks; if(!$ok)throw new RuntimeException($label);$checks++;}
function rejects(callable $call,string $code): void {try{$call();}catch(AppError $e){check($e->errorCode===$code,'Expected '.$code.', got '.$e->errorCode);return;}throw new RuntimeException('Expected rejection '.$code);}
$v=new VehicleValidator();$vehicle=['vehicle_code'=>100,'registration_number'=>'KA01AB1234','capacity'=>'300'];
// Exact format and length apply to both write operations; lowercase is normalized.
foreach (['KA01AB1234', 'ka01ab1234', 'kA01aB1234', 'AA00AA0000', 'ZZ99ZZ9999'] as $registration) {
    check($v->validateCreate([...$vehicle, 'registration_number' => $registration])['registration_number'] === strtoupper($registration), 'Create accepts exact registration format and uppercases it');
    check($v->validateUpdate(['registration_number' => $registration])['REGISTRATION_NUMBER'] === strtoupper($registration), 'Update accepts exact registration format and uppercases it');
}
foreach (['', 'KA01AB123', 'KA01AB12345', str_repeat('A', 40), str_repeat('A', 41),
    'KA-01-AB-1234', 'KA01 AB1234', ' KA01AB1234', 'KA01AB1234 ',
    '1A01AB1234', 'K101AB1234', 'KAA1AB1234', 'KA0AAB1234',
    'KA011B1234', 'KA01A11234', 'KA01AB123X', 'KA01AB@234',
    'KA01AB12.4', 'KA01AB12_4', "KA01AB1234\n", "KA01AB1234\r\n",
    "\tKA01AB1234", 1234567890, null] as $registration) {
    rejects(fn() => $v->validateCreate([...$vehicle, 'registration_number' => $registration]), 'VALIDATION_ERROR');
    rejects(fn() => $v->validateUpdate(['registration_number' => $registration]), 'VALIDATION_ERROR');
}
$today=BusinessDate::today();$date=new DateTimeImmutable($today);$yesterday=$date->modify('-1 day')->format('Y-m-d');$tomorrow=$date->modify('+1 day')->format('Y-m-d');$future=$date->modify('+10 days')->format('Y-m-d');
$driver=['driver_code'=>'D01','first_name'=>'A','last_name'=>'B','licence_number'=>'LIC01','licence_expiry'=>$tomorrow];$dv=new DriverValidator();
// Phone remains optional; when supplied, both create and update require exactly ten ASCII digits.
foreach (['validateCreate', 'validateUpdate'] as $method) {
    rejects(fn() => $dv->$method([...$driver, 'licence_expiry' => $yesterday]), 'VALIDATION_ERROR');
    rejects(fn() => $dv->$method([...$driver, 'licence_expiry' => '2026-02-30']), 'VALIDATION_ERROR');
    foreach (['123456789', '12345678901', '+919876543210', '+91 98765 43210',
        '98765 43210', '98765-43210', 'abcdefghij', '12345abc67890',
        ' 9876543210', '9876543210 ', "9876543210\n", '??????????',
        '---', '          ', 9876543210] as $phone) {
        rejects(fn() => $dv->$method([...$driver, 'phone' => $phone]), 'VALIDATION_ERROR');
    }
    foreach ([null, '', '9876543210', '0123456789'] as $phone) {
        $result = $dv->$method([...$driver, 'phone' => $phone]);
        check($result['phone'] === ($phone === '' ? null : $phone), 'Optional or exact ten-digit phone');
    }
    check($dv->$method([...$driver, 'licence_expiry' => $today])['licence_expiry'] === $today, 'Expiry today accepted');
    check($dv->$method([...$driver, 'licence_expiry' => $tomorrow])['licence_expiry'] === $tomorrow, 'Future expiry accepted');
}
// Storage remains VARCHAR2(40); the registration business format is now exactly ten characters.
$vehicleSchema = file_get_contents(dirname(__DIR__, 3) . '/database/migrations/005-logistics/001_log_vehicles.php');
check(preg_match('/REGISTRATION_NUMBER\s+VARCHAR2\(40\)/', $vehicleSchema) === 1, 'Registration schema limit is 40');

final class Memory implements Connection {
 public array $queries=[];public array $events=[];public string $expiry='';public bool $active=false;public bool $locked=false;public int $writes=0;
 public array $vehicles=[['COMPANY_ID'=>7,'ID'=>1,'VEHICLE_CODE'=>1,'REGISTRATION_NUMBER'=>'KA-01-AB-1008','DESCRIPTION'=>null,'CAPACITY'=>'300','ISACTIVE'=>'T'],['COMPANY_ID'=>7,'ID'=>2,'VEHICLE_CODE'=>2,'REGISTRATION_NUMBER'=>'KA02AB1008','DESCRIPTION'=>null,'CAPACITY'=>'300','ISACTIVE'=>'T']];
 public function query(string $sql,array $parameters=[]): array {
  $this->queries[]=[$sql,$parameters];
  if(str_contains($sql,'FROM ME_OBJECTS'))return [['ACTIVE'=>1,'ALLOW_CREATE'=>1,'ALLOW_UPDATE'=>1,'ALLOW_READ'=>1,'ALLOW_DELETE'=>1]];
  if(str_contains($sql,'FROM ME_COMPANY')){check($this->active,'Company lock inside transaction');$this->locked=true;$this->events[]='company';return [['ID'=>7]];}
  if(str_starts_with($sql,'SELECT ID FROM ME_USERS'))return [['ID'=>9]];
  if(str_starts_with($sql,'SELECT STATUS FROM ME_LOG_TRIPS') || str_starts_with($sql,'SELECT ID FROM ME_LOG_TRIPS') || str_starts_with($sql,'SELECT COUNT(*) AS COUNT FROM ME_LOG_TRIPS'))return str_contains($sql,'COUNT')?[['COUNT'=>0]]:[];
  if(str_contains($sql,':registration')){
   check(str_contains($sql,"REPLACE(REPLACE(UPPER(TRIM(REGISTRATION_NUMBER)), '-', ''), ' ', '')"),'Canonical Oracle comparison');
   return array_values(array_filter($this->vehicles,static fn($v)=>$v['COMPANY_ID']===$parameters['company_id']&&$v['ID']!==($parameters['id']??null)&&($v['VEHICLE_CODE']===$parameters['vehicle_code']||str_replace(['-',' '],'',strtoupper(trim($v['REGISTRATION_NUMBER'])))===$parameters['registration'])));
  }
  if(str_contains($sql,'FROM ME_LOG_VEHICLES')){if(str_contains($sql,':vehicleId'))return [['ID'=>1]];if(str_contains($sql,'FOR UPDATE')){$this->events[]='vehicle';check($this->locked,'Company lock before identity row lock');}return array_values(array_filter($this->vehicles,static fn($v)=>$v['ID']===($parameters['id']??0)));}
  if(str_contains($sql,'ME_LOG_DRIVERS')){
   if(str_contains($sql,'LICENCE_EXPIRY) >=')){
    $bound=$parameters['departureDate']??$parameters['departure_date'];
    if($this->expiry<$bound)return [];
    return [['ID'=>1,'DRIVER_CODE'=>'D01','USER_ID'=>null,'FIRST_NAME'=>'A','LAST_NAME'=>'B','PHONE'=>null,'LICENCE_NUMBER'=>'LIC01','LICENCE_EXPIRY'=>$this->expiry,'ISACTIVE'=>'T','ASSIGNMENT_STATUS'=>'AVAILABLE']];
   }
   return str_contains($sql,'COUNT')?[['COUNT'=>1]]:[['ID'=>1]];
  }
  throw new RuntimeException('Unhandled query '.$sql);
 }
 public function execute(string $sql,array $parameters=[]):int{$this->writes++;return 1;}
 public function executeSchema(string $sql):void{throw new RuntimeException('No DDL allowed');}
 public function begin():void{$this->active=true;$this->events[]='begin';}
 public function commit():void{$this->active=false;$this->locked=false;$this->events[]='commit';}
 public function rollback():void{$this->active=false;$this->locked=false;$this->events[]='rollback';}
}
$c=new Memory();$vr=new VehicleRepository($c);
foreach(['KA01AB1008','ka-01-ab-1008','KA 01 AB 1008','KA01-AB1008'] as $plate)check($vr->duplicateExists(7,99,$plate),'Registration formatting duplicate');
check(!$vr->duplicateExists(8,99,'KA01AB1008'),'Company scoped duplicate');check(!$vr->duplicateExists(7,99,'KA01AB1008',1),'Exclude edited vehicle');
$actor=new Actor('user','qa',[],7,true);$vs=new VehicleService($c);
rejects(fn()=>$vs->createVehicle($actor,[...$vehicle,'registration_number'=>'KA01AB1008']),'DUPLICATE_VEHICLE');check(end($c->events)==='rollback'&&$c->writes===0,'Create duplicate rolled back');
rejects(fn()=>$vs->updateVehicle($actor,2,['registration_number'=>'KA01AB1008']),'DUPLICATE_VEHICLE');check(end($c->events)==='rollback'&&$c->writes===0,'Update duplicate rolled back');
$tr=new TripRepository($c);$dr=new DriverRepository($c);
foreach([[$yesterday,$yesterday,false],[$yesterday,$tomorrow,false],[$today,$today,true],[$today,$tomorrow,false],[$tomorrow,$tomorrow,true],[$tomorrow,$future,false],[$future,$tomorrow,true]] as [$expiry,$departure,$expected]){$c->expiry=$expiry;check($tr->driverLicenceValidForDate(7,1,$departure)===$expected,'Trip licence date boundary');check(($dr->findEligible(7,0,100,$departure)!==[])===$expected,'Eligible picker matches trip');}
$service=new TripService($c);$method=new ReflectionMethod($service,'assertResourcesAvailable');$method->setAccessible(true);$tx=new TransactionContext($c);
$c->expiry=$yesterday;rejects(fn()=>$method->invoke($service,$tx,7,1,1,$yesterday),'INVALID_STATE');$c->expiry=$tomorrow;$method->invoke($service,$tx,7,1,1,$tomorrow);check(true,'Equal departure/expiry accepted by resource validation');rejects(fn()=>$method->invoke($service,$tx,7,1,1,$future),'INVALID_STATE');
$validator=new MiniErp\logistics\trip\TripValidator();check($validator->departureDate($tomorrow.'T23:59:59-11:00')===$tomorrow,'Departure date retains supplied timezone');
// Midnight and end-of-day departures use their supplied calendar date, not a UTC-converted date.
foreach ([$tomorrow . 'T00:00:00+14:00', $tomorrow . 'T23:59:59.999999-12:00', $tomorrow . 'T00:00:00Z'] as $departure) {
    $data = $validator->validateCreate(['order_number' => 'SO-1', 'trip_code' => 1,
        'vehicle_id' => 1, 'driver_id' => 1, 'planned_departure_at' => $departure]);
    $calendarDate = $validator->normalizedDepartureDate($data['planned_departure_at']);
    check($calendarDate === $tomorrow, 'Create/update retain departure calendar date');
    check($validator->departureDate($departure) === $tomorrow, 'Dispatch retains departure calendar date');
    $c->expiry = $tomorrow;
    check($tr->driverLicenceValidForDate(7, 1, $calendarDate), 'Expiry equal to departure calendar date accepted');
    check($dr->findEligible(7, 0, 100, $calendarDate) !== [], 'Picker accepts same-day licence');
    $c->expiry = $today;
    check(!$tr->driverLicenceValidForDate(7, 1, $calendarDate), 'Expiry one day before departure rejected');
}
$serverZone = date_default_timezone_get();
try {
    date_default_timezone_set('Pacific/Honolulu');
    check($dv->validateUpdate([...$driver, 'licence_expiry' => BusinessDate::today()])['licence_expiry'] === BusinessDate::today(), 'Expiry validation uses business date independently of server timezone');
} finally {
    date_default_timezone_set($serverZone);
}

echo "Passed $checks focused checks. No live database writes.\n";
