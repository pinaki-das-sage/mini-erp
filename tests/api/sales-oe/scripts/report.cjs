const fs=require('node:fs'),path=require('node:path'),crypto=require('node:crypto');
const root=path.resolve(__dirname,'..');
function parseReport(input){const h=fs.readFileSync(input,'utf8');if(input.endsWith('.json'))return JSON.parse(h);const m=h.match(/JSON.parse\(decodeBase64\('([^']+)'\)\)/);if(!m)throw Error('Unsupported Bruno report format');return JSON.parse(Buffer.from(m[1],'base64'));}
const SECRET_KEY=/pass(?:word|wd)|token|secret|authorization|api[_-]?key|credential/i;
function sanitizeText(v){return String(v)
 .replace(/\bBearer\s+(?=[A-Za-z0-9\-._~+\/]*\d)[A-Za-z0-9\-._~+\/]{8,}=*/gi,'******')
 .replace(/\beyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]*/g,'[REDACTED]')
 .replace(/(["']?[\w-]*(?:pass(?:word|wd)|token|secret|api[_-]?key|authorization)[\w-]*["']?\s*[:=]\s*)(?:"[^"]*"|'[^']*'|[^\s,;&}\]]+)/gi,(m,k)=>k+'[REDACTED]');}
function sanitize(v,key){
 if(v===null||v===undefined)return v;
 if(key&&SECRET_KEY.test(key)&&typeof v!=='boolean'&&typeof v!=='number')return '[REDACTED]';
 if(typeof v==='string')return sanitizeText(v);
 if(Array.isArray(v))return v.map(x=>sanitize(x));
 if(typeof v==='object')return Object.fromEntries(Object.entries(v).map(([k,x])=>[k,sanitize(x,k)]));
 return v;
}
function normalize(data){
 if(data.schema==='sales-oe-sanitized-run-v1')return sanitize(data);
 const rows=data.results.flatMap(iter=>iter.results).map(r=>{
  const tests=[...r.testResults||[],...r.assertionResults||[],...r.preRequestTestResults||[],...r.postResponseTestResults||[]].map(t=>({description:t.description||t.name||'',status:t.status,error:t.error||null}));
  const state=r.status==='skipped'?'SKIPPED':r.error||tests.some(t=>['fail','failed'].includes(t.status))?'FAILED':'PASSED';
  const ids=[...new Set([...((r.path||'')+' '+tests.map(t=>t.description).join(' ')).matchAll(/\bTC0*(\d+)\b/g)].map(m=>+m[1]))];
  return {path:r.path,state,http_status:r.response?.status??null,case_ids:ids,tests,api_error:r.response?.data?.error||null};
 });
 return sanitize({schema:'sales-oe-sanitized-run-v1',completed_at:data.runCompletionTime,bruno_version:data.version,environment:data.environment,requests:rows});
}
function loadMetadata(run){
 const native=run.requests.some(r=>/(^|[\\/])N\d{4}-/.test(r.path||''));
 if(!native)return JSON.parse(fs.readFileSync(path.join(root,'collection/ADDITIONAL-TEST-CASES.json')));
 const coverage=JSON.parse(fs.readFileSync(path.join(root,'executed-native-collection/reference/case-coverage.json')));
 return {entries:coverage.map(c=>({case_id:c.case_id,entry_id:null,implementation:c.coverage,coverage_limitation:c.limitations}))};
}
function matrix(source,run,metadata){return source.cases.map(c=>{
 const id=+c['Test Case Identifier'],rows=run.requests.filter(r=>r.case_ids.includes(id)),entries=metadata.entries.filter(e=>e.case_id===id);
 const passed=rows.filter(r=>r.state==='PASSED').length,failed=rows.filter(r=>r.state==='FAILED').length,skipped=rows.filter(r=>r.state==='SKIPPED').length;
 const state=!rows.length?'NOT_RUN':failed?'FAILED':skipped===rows.length?'SKIPPED':skipped?'PARTIAL_EXECUTION':'CHECKS_PASSED';
 const reasons=[];
 if(!rows.length)reasons.push('No explicitly case-tagged execution evidence in the supplied report. A definition is not a recorded execution.');
 for(const e of entries)if(e.intentional_skip&&rows.some(r=>r.state==='SKIPPED'&&r.path.includes(e.entry_id)))reasons.push(e.intentional_skip.reason);
 if(skipped&&!reasons.length)reasons.push('Required account, fixture, policy, clock or QA service configuration was unavailable. See the matching collection pre-request configuration.');
 for(const r of rows)for(const t of r.tests.filter(t=>['fail','failed'].includes(t.status)))reasons.push(t.error);
 for(const e of entries)if(e.coverage_limitation)reasons.push(e.coverage_limitation);
 return {case_id:id,title:c.Summary,functionality:c.Functionality,priority:c.Priority,execution_result:state,scope:!rows.length?'UNEXECUTED':entries.some(e=>/PARTIAL/.test(e.implementation)||e.coverage_limitation)?'PARTIAL_WORKBOOK_SCOPE':'AUTHORED_CHECKS_ONLY',requests:rows.length,passed_requests:passed,failed_requests:failed,skipped_requests:skipped,reason:[...new Set(reasons)].join(' | '),evidence:rows.map(r=>r.path).join(' | '),expected_result:c['Expected Result'],fully_verified:false};
 });}
function generate(input,output){
 const source=JSON.parse(fs.readFileSync(path.join(root,'requirements/cases.json')));
 const run=normalize(parseReport(input)),rows=matrix(source,run,loadMetadata(run));
 if(rows.length!==118||new Set(rows.map(r=>r.case_id)).size!==118)throw Error('Expected all 118 unique cases');
 fs.mkdirSync(output,{recursive:true});
 fs.rmSync(path.join(output,'Sales-OE-118-Execution-Results.xlsx'),{force:true});
 const count=(items,key)=>items.reduce((o,r)=>(o[r[key]]=(o[r[key]]||0)+1,o),{});
 const summary={completed_at:run.completed_at,source_workbook:source.source_file,source_workbook_sha256:source.source_sha256,source_report_sha256:crypto.createHash('sha256').update(fs.readFileSync(input)).digest('hex'),request_counts:count(run.requests,'state'),case_counts:count(rows,'execution_result'),total_cases:118,all_spreadsheet_cases_fully_verified:false,unmapped_failures:run.requests.filter(r=>r.state==='FAILED'&&!r.case_ids.length).map(r=>({path:r.path,http_status:r.http_status,error:r.api_error})),note:'Request passes, skipped cases, partial checks and full spreadsheet coverage are distinct. No raw authorization headers, Login response tokens or passwords are retained.'};
 fs.writeFileSync(path.join(output,'run.json'),JSON.stringify(run,null,2)+'\n');fs.writeFileSync(path.join(output,'cases.json'),JSON.stringify(rows,null,2)+'\n');fs.writeFileSync(path.join(output,'summary.json'),JSON.stringify(summary,null,2)+'\n');
 const columns=['case_id','title','functionality','priority','execution_result','scope','requests','passed_requests','failed_requests','skipped_requests','reason','evidence','expected_result'];
 const csv=v=>'"'+String(v??'').replaceAll('"','""')+'"';
 fs.writeFileSync(path.join(output,'cases.csv'),[columns,...rows.map(r=>columns.map(k=>r[k]))].map(r=>r.map(csv).join(',')).join('\n')+'\n');
 return summary;
}
module.exports={parseReport,normalize,sanitize,loadMetadata,matrix,generate};
if(require.main===module){if(!process.argv[2]){console.error('Usage: npm run report -- <Bruno-report.html|json> [output-directory]');process.exitCode=2;}else console.log(JSON.stringify(generate(path.resolve(process.argv[2]),path.resolve(process.argv[3]||path.join(root,'results/latest'))),null,2));}
