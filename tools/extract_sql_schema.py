#!/usr/bin/env python3
"""Extract MySQL CREATE TABLE and ALTER TABLE schema metadata to JSON and Markdown."""
from __future__ import annotations
import argparse, json, re
from pathlib import Path

def split_items(body: str):
    out=[]; start=0; depth=0; quote=None; i=0
    while i<len(body):
        c=body[i]
        if quote:
            if c=='\\': i+=2; continue
            if c==quote:
                if i+1<len(body) and body[i+1]==quote: i+=2; continue
                quote=None
        elif c in "'\"`": quote=c
        elif c=='(': depth+=1
        elif c==')': depth-=1
        elif c==',' and depth==0: out.append(body[start:i].strip()); start=i+1
        i+=1
    tail=body[start:].strip()
    if tail: out.append(tail)
    return out

def balanced_paren(s, pos):
    depth=0; quote=None; i=pos
    while i<len(s):
        c=s[i]
        if quote:
            if c=='\\': i+=2; continue
            if c==quote:
                if i+1<len(s) and s[i+1]==quote: i+=2; continue
                quote=None
        elif c in "'\"`": quote=c
        elif c=='(': depth+=1
        elif c==')':
            depth-=1
            if depth==0: return s[pos+1:i],i+1
        i+=1
    return '',len(s)

def parse_cols(expr): return re.findall(r'`([^`]+)`',expr)
def norm_constraint(item):
    m=re.match(r'(?is)^(?:CONSTRAINT\s+`?([^`\s]+)`?\s+)?(PRIMARY\s+KEY|UNIQUE(?:\s+KEY|\s+INDEX)?|KEY|INDEX|FULLTEXT\s+KEY|SPATIAL\s+KEY|FOREIGN\s+KEY)\b(.*)$',item)
    if not m: return None
    name,kind,rest=m.groups(); kind=' '.join(kind.upper().split())
    ix=rest.find('(')
    if ix<0: return {'kind':kind,'name':name,'columns':[],'references':None,'raw':item}
    cols,end=balanced_paren(rest,ix); columns=parse_cols(cols)
    ref=None; rm=re.search(r'(?is)\bREFERENCES\s+`?([^`\s(]+)`?\s*\(([^)]*)\)',rest[end:])
    if rm: ref={'table':rm.group(1),'columns':parse_cols(rm.group(2))}
    nm=re.match(r'\s*`?([^`\s(]+)`?',rest)
    if name is None and kind not in ('PRIMARY KEY',) and nm: name=nm.group(1)
    return {'kind':kind,'name':name,'columns':columns,'references':ref,'raw':item}

def create_blocks(sql):
    pat=re.compile(r'(?is)\bCREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`([^`]+)`\s*\(')
    for m in pat.finditer(sql):
        body,end=balanced_paren(sql,m.end()-1)
        yield m.group(1),body,sql[end:end+240]

def alter_blocks(sql):
    pat=re.compile(r'(?is)\bALTER\s+TABLE\s+`([^`]+)`\s*(.*?);')
    return [(m.group(1),m.group(2)) for m in pat.finditer(sql)]

def main():
    ap=argparse.ArgumentParser(); ap.add_argument('sql',type=Path); ap.add_argument('--json',type=Path,default=Path('docs/database-schema.json')); ap.add_argument('--markdown',type=Path,default=Path('docs/DATABASE_SCHEMA.md')); a=ap.parse_args()
    sql=a.sql.read_text(encoding='utf-8',errors='replace'); tables={}; alterations=[]
    for name,body,tail in create_blocks(sql):
        t={'name':name,'columns':[],'primary_key':[],'foreign_keys':[],'unique_constraints':[],'indexes':[],'engine':None,'charset':None,'collation':None,'parse_warnings':[]}
        for item in split_items(body):
            c=norm_constraint(item)
            if c:
                if c['kind']=='PRIMARY KEY': t['primary_key']=c['columns']
                elif c['kind'].startswith('FOREIGN KEY'): t['foreign_keys'].append(c)
                elif c['kind'].startswith('UNIQUE'): t['unique_constraints'].append(c)
                else: t['indexes'].append(c)
                continue
            cm=re.match(r'(?is)^`([^`]+)`\s+(.+)$',item)
            if not cm:
                t['parse_warnings'].append(item[:120]); continue
            cn,definition=cm.groups(); tm=re.match(r'(?is)^([A-Z]+(?:\s*\([^)]*\))?(?:\s+UNSIGNED)?(?:\s+ZEROFILL)?)',definition.strip())
            datatype=tm.group(1).strip() if tm else None
            nul=re.search(r'(?i)\bNOT\s+NULL\b',definition); default=re.search(r'(?is)\bDEFAULT\s+((?:\'[^\']*(?:\'\'[^\']*)*\')|(?:"[^"]*(?:""[^"]*)*")|[^\s,]+)',definition)
            extra=[]
            for word in ('AUTO_INCREMENT','ON UPDATE CURRENT_TIMESTAMP','UNSIGNED','ZEROFILL','COMMENT'):
                if re.search(r'(?i)\b'+word+r'\b',definition): extra.append(word)
            t['columns'].append({'name':cn,'type':datatype,'nullable':not bool(nul),'default':default.group(1) if default else None,'auto_increment':bool(re.search(r'(?i)\bAUTO_INCREMENT\b',definition)),'definition':definition.strip()})
        em=re.search(r'(?i)\bENGINE\s*=\s*(\w+)',tail); cm=re.search(r'(?i)\b(?:DEFAULT\s+)?CHARSET\s*=\s*(\w+)',tail); col=re.search(r'(?i)\bCOLLATE\s*=\s*([\w_]+)',tail)
        t['engine']=em.group(1) if em else None; t['charset']=cm.group(1) if cm else None; t['collation']=col.group(1) if col else None
        tables[name]=t
    for table,body in alter_blocks(sql):
        for item in split_items(body):
            item=re.sub(r'(?is)^ADD\s+(?:CONSTRAINT\s+`?[^`\s]+`?\s+)?','',item.strip())
            c=norm_constraint(item)
            if not c: continue
            if table not in tables: alterations.append({'table':table,'constraint':c}); continue
            t=tables[table]
            if c['kind']=='PRIMARY KEY': t['primary_key']=c['columns']
            elif c['kind'].startswith('FOREIGN KEY'): t['foreign_keys'].append(c)
            elif c['kind'].startswith('UNIQUE'): t['unique_constraints'].append(c)
            else: t['indexes'].append(c)
    result={'source':str(a.sql),'table_count':len(tables),'tables':list(tables.values()),'unmatched_alter_constraints':alterations,'summary':{'columns':sum(len(t['columns']) for t in tables.values()),'primary_keys':sum(bool(t['primary_key']) for t in tables.values()),'foreign_keys':sum(len(t['foreign_keys']) for t in tables.values()),'unique_constraints':sum(len(t['unique_constraints']) for t in tables.values()),'indexes':sum(len(t['indexes']) for t in tables.values()),'warnings':sum(len(t['parse_warnings']) for t in tables.values())}}
    a.json.parent.mkdir(parents=True,exist_ok=True); a.json.write_text(json.dumps(result,indent=2,ensure_ascii=False)+'\n',encoding='utf-8')
    lines=['# Legacy Database Schema','',f"Source: `{a.sql.as_posix()}`",'','## Extraction summary','',f"- Table definitions: {result['table_count']}",f"- Columns: {result['summary']['columns']}",f"- Tables with primary keys: {result['summary']['primary_keys']}",f"- Foreign key constraints: {result['summary']['foreign_keys']}",f"- Unique constraints: {result['summary']['unique_constraints']}",f"- Secondary indexes: {result['summary']['indexes']}",f"- Parsing warnings: {result['summary']['warnings']}",'','Column definitions retain the full SQL column clause in the JSON inventory; nullable/default/type fields are parsed separately. Constraints added by `ALTER TABLE` are merged into the corresponding table.','']
    for t in result['tables']:
        lines += [f"## `{t['name']}`",'',f"Engine: {t['engine'] or 'unspecified'}; charset: {t['charset'] or 'unspecified'}; collation: {t['collation'] or 'unspecified'}",'', '| Column | Type | Nullable | Default | Auto increment |','|---|---|---:|---|---:|']
        for c in t['columns']: lines.append(f"| `{c['name']}` | `{c['type'] or 'unparsed'}` | {'yes' if c['nullable'] else 'no'} | {c['default'] or '—'} | {'yes' if c['auto_increment'] else 'no'} |")
        lines += ['',f"Primary key: {', '.join('`'+x+'`' for x in t['primary_key']) or 'none declared'}",'']
        for label,key in [('Foreign keys','foreign_keys'),('Unique constraints','unique_constraints'),('Indexes','indexes')]:
            lines.append(f"{label}:")
            if not t[key]: lines.append('- None declared')
            for c in t[key]:
                s=f"- `{c.get('name') or c['kind']}` ({', '.join('`'+x+'`' for x in c['columns'])})"
                if c['references']: s+=f" → `{c['references']['table']}` ({', '.join('`'+x+'`' for x in c['references']['columns'])})"
                lines.append(s)
            lines.append('')
        if t['parse_warnings']: lines += ['Parser warnings:',*['- '+x for x in t['parse_warnings']],'']
    if alterations: lines += ['## Unmatched ALTER constraints','',*['- '+x['table'] for x in alterations],'']
    a.markdown.write_text('\n'.join(lines),encoding='utf-8')
    print(json.dumps({'table_count':result['table_count'],**result['summary'],'unmatched_alter_constraints':len(alterations),'markdown_bytes':a.markdown.stat().st_size,'json_bytes':a.json.stat().st_size}))
if __name__=='__main__': main()
