const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const path = require('node:path');
const { createRequire } = require('node:module');
const root = path.resolve(__dirname, '..');
process.chdir(path.join(root, 'frontend'));
const ts = createRequire(path.join(root, 'frontend', 'package.json'))('typescript');
function load(file, extra = '', mocks = {}) {
  const code = ts.transpileModule(fs.readFileSync(file, 'utf8') + extra, {
    compilerOptions: {module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022, jsx: ts.JsxEmit.ReactJSX}
  }).outputText;
  const module = {exports: {}};
  vm.runInNewContext(code, {module, exports: module.exports, require: (name) => mocks[name] || {}});
  return module.exports;
}
const legacy = load('src/components/legacy-navigation.ts');
const academic = load('src/components/academics/catalog.ts');
const office = load('src/components/office/catalog.ts');
const nav = load('src/components/shell.tsx', '\nexport { navigationFor };', {
  './legacy-navigation': legacy, './academics/catalog': academic, './office/catalog': office,
  'lucide-react': new Proxy({}, { get: (_, key) => key })
});
const identity = (portal, permissions) => ({portal,permissions});
const superAdmin = nav.navigationFor(identity('staff',['*']));
const menus = superAdmin.filter(g => !g.supplemental);
const items = menus.flatMap(g => g.items);
assert.equal(menus.length, 25);
assert.equal(items.length, 161);
assert.equal(new Set(items.map(i=>i.id)).size, 161);
const mappedCount = legacy.legacyNavigation.flatMap(g=>g.items).filter(i=>i.workspace).length;
assert.equal(items.filter(i=>i.pending).length, items.length - mappedCount);
assert.equal(items.filter(i=>!i.pending).length, mappedCount);
assert.ok(items.filter(i=>i.pending).every(i=>!i.url && !i.target));
// Verify IDs and order against the actual legacy SQL installer.
const sql = fs.readFileSync(path.join(root,'smart_school_src','application','controllers','install','database.sql'), 'utf8');
function rows(table) {
  const begin = sql.indexOf('INSERT INTO `' + table + '`');
  assert.ok(begin >= 0, 'Missing legacy insert for ' + table);
  const body = sql.slice(sql.indexOf('\n', begin) + 1, sql.indexOf(';', begin));
  return body.split(/\r?\n/).filter(line => /^\(\d+,/.test(line))
    .map(line => [...line.matchAll(/'(?:\\.|[^'\\])*'|NULL|-?\d+/g)]
      .map(([v]) => v.startsWith("'") ? v.slice(1,-1).replace(/\\'/g,"'") : v === 'NULL' ? null : Number(v)));
}
const originalGroups = rows('sidebar_menus').filter(r=>r[9]===1&&r[11]===1).sort((a,b)=>a[8]-b[8]||a[0]-b[0]);
const originalItems = rows('sidebar_sub_menus').filter(r=>r[12]===1).sort((a,b)=>a[6]-b[6]||a[0]-b[0]);
const languageFile = fs.readFileSync(path.join(root,'smart_school_src','application','language','English','app_files','system_lang.php'),'utf8');
const labels = Object.fromEntries([...languageFile.matchAll(/\$lang\['([^']+)'\]\s*=\s*"([^"]*)"/g)].map(m=>[m[1], m[2]]));
const projectInventory = originalGroups.map(group=>({
  id: group[0],
  name: labels[group[6]],
  children: originalItems.filter(item=>item[1]===group[0]).map(item=>({id:item[0],label:labels[item[4]],path:item[5]}))
}));
const currentInventory = legacy.legacyNavigation.map(group=>({id:group.id,name:group.label,children:group.items.map(item=>({id:item.id,label:item.label,path:item.legacyPath}))}));
assert.equal(JSON.stringify(currentInventory), JSON.stringify(projectInventory), 'Original IDs, labels, hierarchy and ordering must match');
const allVisible = superAdmin.flatMap(g=>g.items).filter(i=>!i.pending);
const expected = [...academic.catalog ? Object.keys(academic.catalog).map(x=>'/academics/'+x) : [], ...office.screens.map(x=>'/office/'+x[1]), '/students','/students/admissions','/students/attendance'];
assert.ok(expected.every(url=>allVisible.some(i=>i.url===url)), 'existing working routes must stay in nav');
assert.equal(allVisible.filter(i => i.target === 'Permissions').length, 1);
const limited=nav.navigationFor(identity('staff',['student.view']));
assert.ok(limited.flatMap(g=>g.items).some(i=>i.url==='/students'));
assert.ok(limited.flatMap(g=>g.items).every(i=>!i.pending && i.url==='/students'));
const parent=nav.navigationFor(identity('parent',['student.view','collect_fees.view']));
assert.ok(parent.flatMap(g=>g.items).every(i=>!i.url.startsWith('/students')&&!i.url.startsWith('/office')));
console.log(JSON.stringify({originalModules:menus.length,originalActiveEntries:items.length,mapped:items.filter(i=>!i.pending).length,pending:items.filter(i=>i.pending).length,extra:superAdmin.filter(g=>g.supplemental).flatMap(g=>g.items).length,existingRoutesVerified:expected.length,authorizationChecks:'passed',mappedRoutes:items.filter(i=>!i.pending).map(i=>({id:Number(i.id.replace('legacy-','')),target:i.target,url:i.url}))}));
