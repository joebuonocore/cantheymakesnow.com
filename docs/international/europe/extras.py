"""Put the extra facts (extras/out/*/extras.json) into snowmaking.json, histories.json and
getting-there.json. Keeps what the files have; replaces European entries. Run from the project root:
python3 -I extras.py <list> ...   Prints what it left out and why."""
import json,re,sys
A='~/ctms-alps/alps/extras/'; P='plugins/albrightlabs/cantheymakesnow/'
R={r['slug']:r['name'] for r in json.load(open(P+'updates/seeds/resorts-europe.json'))}; out={'snowmaking':{},'histories':{},'getting-there':{}}; skip=[]; second=[]
DROP=json.load(open(A+'drops.json')); http=lambda u: isinstance(u,str) and u.startswith(('https://','http://'))
def clean(t): return re.sub(r'\s+',' ',t.replace('—',', ').replace(' , ',', ')).strip()
for b in sys.argv[1:]:
    d=json.load(open(A+f'out/{b}/extras.json'))
    for s,e in (d.get('snowmaking') or {}).items():
        src=[u for u in e.get('sources') or ([e['source']] if e.get('source') else []) if http(u)]; why=None
        if s not in R: why='not a resort of ours'
        elif s in DROP.get('snowmaking',[]): why='weak source'
        elif not src: why='no source'
        elif not e.get('none') and not any(e.get(k) for k in('coveragePct','guns','water','acres')): why='no figure'
        elif e.get('coveragePct') is not None and not (isinstance(e['coveragePct'],(int,float)) and 0<e['coveragePct']<=100): why=f"coverage {e['coveragePct']}"
        if why: skip.append((b,'snowmaking',s,why)); continue
        x={k:e[k] for k in('none','coveragePct','coverageOf','guns','water') if e.get(k)}
        if 'coveragePct' in x: x['coveragePct']=round(x['coveragePct'])
        if x.get('coverageOf') not in(None,'trails','terrain'): x.pop('coverageOf')
        if e.get('note'): x['note']=clean(e['note']).rstrip('.')
        if e.get('asOf'): x['asOf']=str(e['asOf'])
        out['snowmaking'][s]={**x,'sources':src}; second+=[(b,s,'snowmaking')] if e.get('secondHand') else []
    for kind,key,limit in (('histories','histories',420),('gettingThere','getting-there',330)):
        for s,e in (d.get(kind) or {}).items():
            t=clean(e.get('text') or ''); why='not a resort of ours' if s not in R else 'no source' if not http(e.get('source')) else 'no text' if len(t)<20 else f'{len(t)} characters' if len(t)>limit*1.4 else None
            if why: skip.append((b,kind,s,why)); continue
            out[key][s]={'text':t,'source':e['source']}; second+=[(b,s,kind)] if e.get('secondHand') else []
for f,new in out.items():
    p=P+f'data/{f}.json'; raw=open(p,encoding='utf-8').read(); d=json.loads(raw); d['resorts'].update(new); d['resorts']=dict(sorted(d['resorts'].items())) if list(d['resorts'])[:50]==sorted(list(d['resorts'])[:50]) else d['resorts']
    l=raw.split('\n')[1]; open(p,'w',encoding='utf-8').write(json.dumps(d,indent=len(l)-len(l.lstrip()),ensure_ascii=False)+('\n' if raw.endswith('\n') else '')); print(f,len(new),'added or replaced,',len(d['resorts']),'in all')
print('left out:',skip); print('second hand:',len(second),second[:20])
