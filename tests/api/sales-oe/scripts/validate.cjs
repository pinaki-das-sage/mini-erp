const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
const yaml=require('yaml'),lang=require('@usebruno/lang');
const root=path.resolve(__dirname,'..');
const AsyncFunction=Object.getPrototypeOf(async function(){}).constructor;
function walk(dir){return fs.readdirSync(dir,{withFileTypes:true}).flatMap(e=>['node_modules','.git','state'].includes(e.name)?[]:e.isDirectory()?walk(path.join(dir,e.name)):[path.join(dir,e.name)]);}
function validate(){
 const cases=JSON.parse(fs.readFileSync(path.join(root,'requirements/cases.json'))).cases;
 assert.deepEqual(cases.map(c=>+c['Test Case Identifier']).sort((a,b)=>a-b),Array.from({length:118},(_,i)=>i+1));
 const counts={yamlRequests:0,fullCollectionRequests:0,nativeCollectionRequests:0,scripts:0};
 for(const file of walk(root))for(const part of path.relative(root,path.dirname(file)).split(path.sep).filter(Boolean))assert.equal(part,part.toLowerCase(),'Repository lint requires lowercase directory: '+part);
 for(const file of walk(path.join(root,'collection')).filter(f=>f.endsWith('.yml'))){const d=yaml.parse(fs.readFileSync(file,'utf8'));if(d.info?.type==='http'){counts.yamlRequests++;for(const s of d.runtime?.scripts||[]){new AsyncFunction('bru','req','res','test','expect','console',s.code);counts.scripts++;}}}
 for(const [dir,key]of[['spreadsheet-collection','fullCollectionRequests'],['executed-native-collection','nativeCollectionRequests']])for(const file of walk(path.join(root,dir)).filter(f=>f.endsWith('.bru')&&!f.includes(path.sep+'environments'+path.sep))){
  const d=lang.bruToJsonV2(fs.readFileSync(file,'utf8'));if(!d.http?.method)continue;counts[key]++;
  for(const code of [d.script?.req,d.script?.res,d.tests].filter(Boolean)){new AsyncFunction('bru','req','res','test','expect','console',code);counts.scripts++;}
 }
 assert.equal(counts.yamlRequests,116);assert.equal(counts.fullCollectionRequests,335);assert.equal(counts.nativeCollectionRequests,432);
 const coverage=JSON.parse(fs.readFileSync(path.join(root,'spreadsheet-collection/reference/coverage.json')));
 assert.equal(coverage.length,333);assert.equal(new Set(coverage.map(c=>c.case_id)).size,118);
 for(const entry of coverage)assert(fs.existsSync(path.join(root,'spreadsheet-collection',entry.file)));
 const matrix=JSON.parse(fs.readFileSync(path.join(root,'results/latest/cases.json')));assert.equal(matrix.length,118);assert.equal(new Set(matrix.map(r=>r.case_id)).size,118);assert(matrix.every(r=>r.fully_verified===false));
 for(const file of walk(root).filter(f=>/\.(json|ya?ml|bru|cjs|mjs|txt|md|csv)$/.test(f))){const text=fs.readFileSync(file,'utf8');
  assert(!/"access_token"\s*:\s*"[a-f0-9]{32,}"/i.test(text),'Literal Login token in '+path.relative(root,file));
  assert(!/Bearer [a-f0-9]{32,}/i.test(text),'Literal bearer token in '+path.relative(root,file));
 }
 return counts;
}
module.exports={validate,walk};if(require.main===module)console.log(JSON.stringify(validate()));
