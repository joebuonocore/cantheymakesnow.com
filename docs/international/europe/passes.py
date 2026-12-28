"""Put Europe's resorts into the season's pass file: the big four's European partners (big-four.json)
and the Alpine passes (regional.json), for every resort the project has so far. Safe to run again as
more resorts arrive: it replaces what it wrote before. Run from the project root after load.py:
python3 -I passes.py [-v]"""
import json,glob,re,sys,collections,unicodedata
A='~/ctms-alps/alps/'; F='plugins/albrightlabs/cantheymakesnow/data/passes/2026-27.json'
R={r['slug']:r for r in json.load(open('plugins/albrightlabs/cantheymakesnow/updates/seeds/resorts-europe.json'))}
EU=('AT-','CH-','FR-','IT-'); RENAME=json.load(open(A+'rename.json')); big=json.load(open(A+'passes/big-four.json')); regional=json.load(open(A+'passes/regional.json'))
fold=lambda s: re.sub(r'[^a-z0-9]+',' ',unicodedata.normalize('NFKD',(s or '').lower()).encode('ascii','ignore').decode()).strip()
# A name from the map's list, to our resort (or its parts, when the map has several as one).
BY=collections.defaultdict(set)
ALL={p['id']:p for f in glob.glob(A+'out/*/places.json') for p in json.load(open(f)) if p['keep']} # a piece can belong to a place in another batch
for f in glob.glob(A+'out/*/places.json'):
    b=f.split('/')[-2]; names={r['id']:r.get('name') for r in json.load(open(A+f'batches/{b}.json'))}; pl=json.load(open(f)); ids={p['id']:p for p in pl}
    for p in pl:
        t=ids.get(p.get('partOf')) or ALL.get(p.get('partOf')) or p
        for x in (t.get('split') or [t]):
            s=RENAME.get(x['slug'],[x['slug']])[0]
            if s in R:
                for n in (names.get(p['id']),p['name'],x['name']): BY[(R[s]['state'][:2],fold(n))].add(s)
HAND=json.load(open(A+'passes/names.json')) if glob.glob(A+'passes/names.json') else {}
def slugs(e):
    if e.get('slug'):
        s=RENAME.get(e['slug'],[e['slug']])[0]; return [s] if s in R else []
    k=e['name']
    if k in HAND: return [s for s in ([HAND[k]] if isinstance(HAND[k],str) else HAND[k]) if s in R]
    return sorted(BY.get((e['country'],fold(k)),[]))
second=[]
def clean(a,who):
    n=a.get('note') or ''
    if re.search(r'Read from (a )?search result|search results? quoting',n): second.append(who)
    n=re.sub(r'\s*Read from (a )?search results? quoting .*?(automated reading|without a browser)\.','',n); n=re.sub(r"\s*(Also stated by|Dates:|Area list:|Vail's 2025 release).*?(?=\s[A-Z][a-z]+ |$)",'',n)
    if 'Ikon help answer' in n: n="5 days in total across nine areas around St. Moritz, night skiing not included. Ikon's own pages disagree on whether the Base Pass has blackout dates here, so check before you go."
    n=n.replace(' The access data and St. Moritz\'s own page show no blackout dates.',' No blackout dates.')
    out={'days':a['days'],'reservations':bool(a.get('reservations')),'blackouts':a.get('blackouts') or [],'restrictions':a.get('restrictions'),'note':n.strip() or None}
    for k in ('blackoutsUnstated','pool','offDays','partDay','usable','minDays','daysText'):
        if a.get(k): out[k]=a[k]
    if "Ikon's own pages disagree" in n: out['blackoutsUnstated']=True
    return out
USABLE={('ikon','Dolomiti Superski'):['2026-11-15','2027-04-15'],('ikon',"Valle d'Aosta"):['2026-11-01','2027-05-31'],('epic','Alpin Card'):['2026-10-10','2027-05-02'],('epic','Zillertal'):['2026-10-01','2027-05-15']}
def entry(e,s,pid):
    acc={}
    for k,a in e['access'].items():
        c=clean(a,(pid,s))
        for (p,area),u in USABLE.items():
            if p==pid and (e.get('area') or '').startswith(area): c['usable']=u
        if pid=='ikon' and s=='zermatt': c['usable']=['2026-11-01','2027-04-30']
        if pid=='epic' and k=='epic-day': c['daysText']='1 to 7 days'
        acc[k]=c
    return {'slug':s,'name':R[s]['name'],'state':R[s]['state'],'source':e['source'],'access':acc}
raw=open(F,encoding='utf-8').read(); d=json.loads(raw); missing=collections.Counter()
def rows(es,pid):
    got={}; un=[]
    for e in es:
        ss=slugs(e)
        if not ss: un.append(e['name']); missing[(e['country'],e['name'])]+=1
        for s in ss: got.setdefault(s,entry(e,s,pid))
    return sorted(got.values(),key=lambda r:(r['state'],r['slug'])),un
new={p['id'] for p in regional}; d['passes']=[p for p in d['passes'] if p['id'] not in new]
for p in d['passes']:
    if p['id'] in big:
        got,un=rows(big[p['id']],p['id']); p['resorts']=[r for r in p['resorts'] if not r['state'].startswith(EU)]+got
for p in regional:
    got,un=rows(p['resorts'],p['id'])
    if not got: continue
    q={k:v for k,v in p.items() if k not in('resorts','untracked')}; u=sorted(set((p.get('untracked') or [])+un))
    u=[x for x in u if x not in ('Braunwald','Alpe Devero','Nesselwängle')] # no skiing there this winter
    if u: q['untracked']=u
    for x in q['products']:
        x['notes']=re.sub(r"\s*Price as quoted by .*?automated reading\.",'',x.get('notes') or '') or None
    q['resorts']=got; d['passes'].append(q)
open(F,'w',encoding='utf-8').write(json.dumps(d,indent=1,ensure_ascii=False)+'\n')
print({p['id']:sum(1 for r in p['resorts'] if r['state'].startswith(EU)) for p in d['passes'] if any(r['state'].startswith(EU) for r in p['resorts'])})
on={r['slug'] for p in d['passes'] for r in p['resorts']}; print(len([s for s in R if s in on]),'of',len(R),'on a pass;',len(missing),'names not here yet;',len(set(second)),'entries from search results:',dict(collections.Counter(w for w,_ in set(second))))
done=set(open(A+'done.txt').read().split()); have={fold(r.get('name')) for b in done for r in json.load(open(A+f'batches/{b}.json'))}
odd=[n for n in missing if fold(n[1]) in have]; print('names in finished batches without a resort:',odd)
if '-v' in sys.argv: print('on no pass:',sorted(s for s in R if s not in on))
