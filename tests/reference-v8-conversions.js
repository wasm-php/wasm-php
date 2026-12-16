const fs = require('node:fs');
const cases = JSON.parse(fs.readFileSync(0,'utf8'));
const buf = Buffer.alloc(8);
function decode(x,t) { if(t===126)return BigInt(x); if(t===127)return Number(x); return Buffer.from(x,'hex').readDoubleLE(); }
function encode(x) { if(typeof x==='bigint')return x.toString(); if(Number.isNaN(x))return 'nan'; buf.writeDoubleLE(x);return buf.toString('hex'); }
const results = cases.map(c=>{
 const m = new WebAssembly.Instance(new WebAssembly.Module(fs.readFileSync(c.path)));
 return c.args.map(args=>{try {const v=m.exports.run(...args.map(x=>decode(x,c.type)));return ['ok',c.result===127?v:encode(v)];}catch(e){if(!(e instanceof WebAssembly.RuntimeError))throw e;return ['trap'];}});
});
process.stdout.write(JSON.stringify(results));
