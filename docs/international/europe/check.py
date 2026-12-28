"""Check a finished batch: every id covered, shapes right, slugs unique and free. python3 -I check.py AT-7-1 [...]"""
import json,re,sys,glob,collections
S='~/ctms-alps/alps/'; P='plugins/albrightlabs/cantheymakesnow/'
ours={r['slug'] for f in (x for x in glob.glob(P+'updates/seeds/resorts*.json') if 'europe' not in x) for r in json.load(open(f))}; used=collections.Counter()
for b in sys.argv[1:]:
    want=[r['id'] for r in json.load(open(S+f'batches/{b}.json'))]; pl=json.load(open(S+f'out/{b}/places.json')); pr=json.load(open(S+f'out/{b}/proposed.json')); bad=[]
    got=[p['id'] for p in pl]
    if sorted(want)!=sorted(got): bad.append(('ids',len(set(want)-set(got)),'missing',len(set(got)-set(want)),'extra'))
    slugs={}
    for p in pl:
        if not p['keep']: 
            if not p.get('why'): bad.append(('no reason',p.get('name')))
            continue
        if p.get('partOf'): continue
        for x in p.get('split') or [p]:
            if not re.fullmatch(r'[a-z0-9]+(-[a-z0-9]+)*',x['slug']): bad.append(('slug',x['slug']))
            if not str(x.get('website') or '').startswith('http'): bad.append(('website',x['slug'],x.get('website')))
            if x['slug'] in ours: bad.append(('slug is one of ours',x['slug']))
            slugs[x['slug']]=x; used[x['slug']]+=1
    n={k:{e['slug'] for e in pr.get(k) or []} for k in ('hours','night','noNight','seasons')}
    for k,v in n.items():
        if v-set(slugs): bad.append((k,'for unknown slugs',sorted(v-set(slugs))[:5]))
    print(b,'places',len(pl),'resorts',len(slugs),{k:len(v) for k,v in n.items()},'problems',bad or 'none')
print('same slug twice',[s for s,c in used.items() if c>1])
