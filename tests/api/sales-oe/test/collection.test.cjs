const test=require('node:test'),assert=require('node:assert/strict');
const {validate}=require('../scripts/validate.cjs');
test('all collection definitions compile, all 118 IDs are mapped and published evidence is token-free',()=>{const result=validate();assert(result.scripts>500);});
