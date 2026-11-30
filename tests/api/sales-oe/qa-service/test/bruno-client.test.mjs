import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
const source=fs.readFileSync(new URL('../bruno-harness.js',import.meta.url),'utf8');
const AsyncFunction=Object.getPrototypeOf(async function(){}).constructor;
const run=new AsyncFunction('bru','env','need','eq','ok','CASE_ID','marker','today','assertEvidence',source+'\nawait runHarness(["availability-equals-request"],assertEvidence);');
const evidence=()=>({protocol:'sales-oe-qa-v1',case_id:10,variant:'availability-equals-request',run_marker:'unit-only',execution_scope:'application-services-oracle-test',http_transport_acceptance:false,request_evidence:[{method:'CALL',transport:'php-service-call',path:'unit-only',status:200}],record_ids:['unit-only'],observed_at:'2026-11-26T00:00:00Z'});
async function exercise(response){let callbacks=0;await run({sendRequest:async()=>response},()=>'',()=> 'unit-only',assert.deepStrictEqual,assert.ok,10,'unit-only','2026-11-26',async()=>{callbacks++;});return callbacks;}
test('Bruno bridge rejects missing dependencies, unreached faults, stale or falsely labeled evidence',async()=>{
  assert.equal(await exercise({status:200,data:evidence()}),1);
  for(const [status,code]of [[503,'OCI8_REQUIRED'],[424,'LOGISTICS_OWNER_REQUIRED']])await assert.rejects(exercise({status,data:{error:{code,message:'unit-only'}}}),/BLOCKED:/);
  await assert.rejects(exercise({status:422,data:{error:{code:'FAULT_NOT_REACHED',message:'unit-only'}}}),/^Error: FAULT_NOT_REACHED:/);
  await assert.rejects(exercise({status:503,data:{error:{code:'FIXTURE_EXECUTION_FAILED',message:'unit-only'}}}),/^Error: FIXTURE_EXECUTION_FAILED:/);
  for(const patch of [{protocol:'wrong'},{run_marker:'previous-run'},{http_transport_acceptance:true},{request_evidence:[{method:'POST',transport:'http',path:'unit-only',status:200}]}])await assert.rejects(exercise({status:200,data:{...evidence(),...patch}}));
});
