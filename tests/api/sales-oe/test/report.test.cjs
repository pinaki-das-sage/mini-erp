const test=require('node:test'),assert=require('node:assert/strict');
const {normalize,matrix}=require('../scripts/report.cjs');
test('standalone QA helpers are excluded from Composer class discovery without disabling PHP tests',()=>{
 const fs=require('node:fs'),path=require('node:path');const composer=JSON.parse(fs.readFileSync(path.resolve(__dirname,'../../../../composer.json')));
 assert.equal(composer['autoload-dev']['psr-4']['MiniErp\\Tests\\'],'tests/');
 assert.deepEqual(composer['autoload-dev']['exclude-from-classmap'],['/tests/api/sales-oe/qa-service/']);
 assert(composer.scripts.test.includes('--testsuite unit'));
});
test('report sanitizer excludes Login credentials, token responses and authorization headers',()=>{
 const result=normalize({runCompletionTime:'2026-11-30T08:05:32Z',results:[{results:[{path:'Setup/Login',status:'completed',request:{headers:{Authorization:'Bearer private'},data:{password:'private'}},response:{status:200,data:{result:{access_token:'private'}}},testResults:[]}]}]});
 assert(!JSON.stringify(result).includes('private'));assert.equal(result.requests[0].state,'PASSED');
});
test('failed assertions remain failures even when the outer probe returned HTTP 200',()=>{
 const r=normalize({results:[{results:[{path:'TC019-scenario',status:'completed',response:{status:200},testResults:[{description:'TC019 rejection',status:'fail',error:'wrong business result'}]}]}]});assert.equal(r.requests[0].state,'FAILED');assert.deepEqual(r.requests[0].case_ids,[19]);
});
test('all cases receive results and missing evidence never becomes a pass',()=>{
 const source={cases:[{'Test Case Identifier':'1',Summary:'One'},{'Test Case Identifier':'2',Summary:'Two'},{'Test Case Identifier':'3',Summary:'Three'}]};
 const rows=matrix(source,{requests:[{case_ids:[1],state:'PASSED',path:'TC001',tests:[]},{case_ids:[2],state:'SKIPPED',path:'TC002',tests:[]}]},{entries:[]});
 assert.deepEqual(rows.map(r=>r.execution_result),['CHECKS_PASSED','SKIPPED','NOT_RUN']);assert(rows.every(r=>!r.fully_verified));
});
test('one failed step fails its case while mixed skipped/passed variants stay partial',()=>{
 const source={cases:[{'Test Case Identifier':'48',Summary:'Return'},{'Test Case Identifier':'53',Summary:'Dates'}]};
 const make=(id,state)=>({case_ids:[id],state,path:'TC'+id,tests:[]});
 const rows=matrix(source,{requests:[make(48,'PASSED'),make(48,'FAILED'),make(53,'PASSED'),make(53,'SKIPPED')]},{entries:[]});assert.deepEqual(rows.map(r=>r.execution_result),['FAILED','PARTIAL_EXECUTION']);
});
test('failure text and nested API errors are redacted, including pre-sanitized input',()=>{
 const {sanitize}=require('../scripts/report.cjs');
 const raw={results:[{results:[{path:'TC019-scenario',status:'completed',response:{status:401,data:{error:{message:'Bad ****** Authorization: ******',detail:{password:'hunter2',token:'abc123'}}}},testResults:[{description:'TC019 ******',status:'fail',error:'got ******'}]}]}]};
 for(const run of [normalize(raw),normalize({schema:'sales-oe-sanitized-run-v1',requests:JSON.parse(JSON.stringify(normalize(raw).requests).replace('[REDACTED]','hunter2'))})]){
  const text=JSON.stringify(run);assert(!text.includes('hunter2'));assert(!text.includes('abc123'));
 }
 assert.equal(sanitize({message:'Supply an API bearer token.'}).message,'Supply an API bearer token.');
});
test('native runs keep native coverage limitations',()=>{
 const {loadMetadata}=require('../scripts/report.cjs');
 const meta=loadMetadata({requests:[{path:'04 Validation variants\\N0119-BLOCKED-TC118-x'}]});
 const e=meta.entries.find(x=>x.case_id===118);assert(/PARTIAL/.test(e.implementation));assert(e.coverage_limitation);
});
