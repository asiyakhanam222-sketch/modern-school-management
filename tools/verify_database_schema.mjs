import fs from 'node:fs'
import {isDeepStrictEqual as equal} from 'node:util'
import {fileURLToPath} from 'node:url'
process.chdir(fileURLToPath(new URL('../',import.meta.url)))
const read=p=>fs.readFileSync(p,'utf8')
const json=JSON.parse(read('docs/database-schema.json'))
const sql=read('smart_school_src/application/controllers/install/database.sql')
const tables=new Map(), errors=[], additions=[],changes=[], names=new Set()
const check=(ok,msg)=>{if(!ok) errors.push(msg)}
const ids=s=>[...s.matchAll(/`([^`]+)`/g)].map(m=>m[1])
// Installer format only. Require one clause per line and reject unknown DDL.
let t, mode
for(const [i,line] of sql.split(/\r?\n/).entries()){
 let raw=line.trim().replace(/[,;]$/,'')
 if(!mode){
  if(!/^(CREATE|ALTER) TABLE/i.test(raw))continue
  const n=ids(raw)[0]
  mode=raw.startsWith('CREATE')?'create':'alter'
  if(mode==='create'){
   check(!tables.has(n),'duplicate '+n)
   tables.set(n,{name:n,columns:[],primary_key:[],foreign_keys:[],indexes:[],unique_constraints:[],parse_warnings:[]})
  }
  t=tables.get(n)
  const extra=raw.indexOf(' ADD ')
  if(extra>0){ raw=raw.slice(extra+1) }
  else if(!t || !/^CREATE TABLE `\w+` \($|^ALTER TABLE `\w+`$/.test(raw))throw Error('header '+(i+1))
  if(extra<0)continue
 }
 if(raw.startsWith(')')){
  t.engine=raw.match(/ENGINE=(\w+)/)?.[1]??null
  t.charset=raw.match(/CHARSET=(\w+)/)?.[1]??null
  t.collation=raw.match(/COLLATE=(\w+)/)?.[1]??null
 }else if(raw.startsWith('`')){
  const [,name,definition]=raw.match(/^`(\w+)`\s+(.+)$/)
  const type=definition.match(/^\w+(?:\([^)]*\))?(?: UNSIGNED)?(?: ZEROFILL)?/i)[0]
  check(!t.columns.some(c=>c.name===name),'duplicate '+t.name+'.'+name)
  t.columns.push({name,definition,type,nullable:! /NOT NULL/i.test(definition),default:definition.match(/DEFAULT ('(?:''|[^'])*'|\S+)/i)?.[1]??null,auto_increment:definition.includes('AUTO_INCREMENT')})
 }else if(raw==='ADD `affiliation_no` VARCHAR(255) NULL DEFAULT NULL AFTER `tc_no_start`' && t.name==='transfer_certificate_settings'){
  check(t.columns.some(c=>c.name==='tc_no_start') && !t.columns.some(c=>c.name==='affiliation_no'),'column overlay')
  additions.push(t.name+' '+raw)
 }else if(raw.startsWith('MODIFY')){
  const [,col,def,seed]=raw.match(/^MODIFY `(\w+)` (.+) AUTO_INCREMENT(?:, AUTO_INCREMENT=(\d+))?$/)
  check(t.columns.find(c=>c.name===col)?.definition===def,'modify '+t.name)
  changes.push([t.name,col,seed])
 }else{
  const clause=raw.replace(/^ADD /,'')
  const m=clause.match(/^(?:CONSTRAINT `(\w+)` )?(PRIMARY KEY|FOREIGN KEY|UNIQUE KEY|FULLTEXT KEY|KEY|INDEX)(?: `([^`]+)`)?\s*\((.+?)\)(?: REFERENCES `(\w+)` \(([^)]+)\).*)?$/i)
  if(!m)throw Error('unsupported line '+(i+1)+' '+raw.slice(0,65))
  const [,fk,kind,index,list,target,refs]=m,columns=ids(list)
  if(kind==='PRIMARY KEY'){check(!t.primary_key.length,t.name+' duplicate PK');t.primary_key=columns}
  else{
   const key=fk?'foreign_keys':kind.startsWith('UNIQUE')?'unique_constraints':'indexes'
   t[key].push({kind,name:fk||index,columns,references:target?{table:target,columns:ids(refs)}:null,raw:clause})
  }
 }
 if(line.trimEnd().endsWith(';'))mode=null
}
check(!mode && tables.size===196 && json.table_count===196 && json.tables.length===196,'table coverage')
const all=[...tables.values()], deps=new Map()
for(const a of all){
 const b=json.tables.find(x=>x.name===a.name)
 for(const k of Object.keys(a))if(!equal(a[k],b?.[k]))errors.push(a.name+' '+k+' '+(Array.isArray(a[k])?a[k].findIndex((x,i)=>!equal(x,b?.[k]?.[i])):''))
 const col=(obj,n)=>obj?.columns.find(c=>c.name===n)
 const keys=obj=>[obj.primary_key,...obj.unique_constraints.map(x=>x.columns)]
 const indexes=[...a.indexes,...a.unique_constraints]
 check(new Set(indexes.map(x=>x.name)).size===indexes.length,a.name+' index names')
 for(const n of [...a.primary_key,...indexes.flatMap(x=>x.columns)])check(col(a,n),a.name+'.'+n)
 deps.set(a.name,new Set())
 for(const f of a.foreign_keys){
  const r=f.references,parent=tables.get(r?.table)
  check(!names.has(f.name),'duplicate '+f.name);names.add(f.name)
  if(!parent){errors.push(f.name+' missing target');continue}
  deps.get(a.name).add(parent.name)
  check(keys(parent).some(k=>equal(k,r.columns)) && f.columns.length===r.columns.length,f.name+' target key')
  check([...keys(a),...a.indexes.map(x=>x.columns)].some(k=>equal(k.slice(0,f.columns.length),f.columns)),f.name+' child index')
  f.columns.forEach((n,i)=>check(col(a,n)&&col(a,n).type===col(parent,r.columns[i])?.type,f.name+' column/type'))
 }
}
const reaches=(x,seen=new Set())=>{
 if(!seen.has(x)){seen.add(x);for(const y of deps.get(x))reaches(y,seen)}
 return seen
}
const left=new Set(tables.keys()),groups=[],cycles=[]
while(left.size){
 const x=left.values().next().value,g=[...reaches(x)].filter(y=>reaches(y).has(x)).sort()
 groups.push(g);g.forEach(y=>left.delete(y))
 if(g.length>1||deps.get(x).has(x))cycles.push(g)
}
const waves=[],done=new Set()
while(done.size<tables.size){
 const wave=groups.filter(g=>!done.has(g[0])&&g.every(x=>[...deps.get(x)].every(y=>done.has(y)||g.includes(y)))).flat().sort()
 if(!wave.length)throw Error('ordering')
 waves.push(wave);wave.forEach(x=>done.add(x))
}
const dir='backend/database/migrations/'
const defaults=fs.readdirSync(dir).filter(p=>p.endsWith('.php')).flatMap(p=>[...read(dir+p).matchAll(/Schema::create\(['"]([^'"]+)/g)].map(m=>m[1]))
defaults.push(read('backend/config/database.php').match(/'migrations' => \[\s*'table' => '([^']+)/)[1])
const count=k=>all.reduce((s,a)=>s+a[k].length,0)
const summary={columns:count('columns'),primary_keys:all.filter(a=>a.primary_key.length).length,foreign_keys:count('foreign_keys'),unique_constraints:count('unique_constraints'),indexes:count('indexes'),warnings:0}
check(equal(summary,json.summary)&&!json.unmatched_alter_constraints.length,'summary')
check(additions.length===1 && changes.length===194 && new Set(changes.map(x=>x[0])).size===194,'installer overlay coverage')
check(equal(summary,{columns:2254,primary_keys:195,foreign_keys:232,unique_constraints:2,indexes:258,warnings:0}),'installer baseline')
const result={finalColumns:summary.columns+additions.length,tables:all.length,...summary,keyless:all.filter(a=>!a.primary_key.length).map(a=>a.name),additions,modifies:changes.length,cycles,conflicts:defaults.filter(n=>tables.has(n)),errors:errors.length}
console.log(result,errors.slice(0,10))
if(errors.length)process.exitCode=1
else fs.writeFileSync('docs/DATABASE_VERIFICATION.md',[
 '# Installer verification','','Run `node tools/verify_database_schema.mjs` from the workspace. Static installer DDL only. No records or live schema inspected. A failed run exits nonzero and leaves this last successful snapshot unchanged.','','~~~json',JSON.stringify(result,null,2),'~~~','',
 'Compared ordered columns, definitions, parsed attributes, engine, charset, collation, primary columns and complete secondary, unique and foreign clauses including actions. Checked local columns, FK names, child index prefixes, referenced candidate keys, arity and matching types. Cycles include self references and mutually reachable groups. Laravel names checked against installed migrations and repository config.','',
 '## Creation waves','','Apply in order. Defer internal cycle constraints until every member exists. Names are original, before conflict resolution.','',...waves.map((w,i)=>(i+1)+'. '+w.map(x=>'`'+x+'`').join(', ')),'',
 '## Final DDL overlay','','JSON matches CREATE columns plus ADD constraints. Apply AUTO_INCREMENT to each column below for final installer semantics. Explicit installer counters are metadata only. Recalculate after import.','','| Table | Column | Counter |','|---|---|---|',...changes.map(([n,c,s])=>'| '+n+' | '+c+' | '+(s??'default')+' |'),''
].join('\n'))


