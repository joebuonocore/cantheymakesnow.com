"""Put finished batches into the project: seeds/resorts-europe.json, resort-ids.json, webcams.json and
one facts folder. Run from the project root after seeds.py: python3 -I load.py AT-7-1 ...; then
docs/resort-facts/apply.py <folder> --write."""
import json,sys,os
S='~/ctms-alps/alps/'; P='plugins/albrightlabs/cantheymakesnow/'
d=json.load(open(S+'seeds-draft.json')); rows=[{k:v for k,v in r.items() if not k.startswith('_')} for r in d]
rows.sort(key=lambda r:(r['state'],r['slug'])); json.dump(rows,open(P+'updates/seeds/resorts-europe.json','w'),ensure_ascii=False,indent=1)
def save(f,d,raw): l=raw.split('\n')[1]; open(f,'w',encoding='utf-8').write(json.dumps(d,indent=len(l)-len(l.lstrip()),ensure_ascii=False)+('\n' if raw.endswith('\n') else ''))
f=P+'data/resort-ids.json'; raw=open(f,encoding='utf-8').read(); ids=json.loads(raw)
for r in d: ids[r['slug']]={**{k:v for k,v in ids.get(r['slug'],{}).items() if k!='openskimapAlso'},'openskimap':r['_osm'],**({'openskimapAlso':r['_also']} if r['_also'] else {}),'website':r['_website'],**({'village':r['_village']} if '_village' in r else {})}
save(f,ids,raw)
f=P+'data/webcams.json'; raw=open(f,encoding='utf-8').read(); w=json.loads(raw); t=w.get('resorts',w); n=0
for r in d:
    if r.get('_webcams'): t[r['slug']]=r['_webcams'] if isinstance(next(iter(t.values())),str) else {**next(iter(t.values())),'url':r['_webcams']}; n+=1
save(f,w,raw)
slugs={r['slug'] for r in d}; R='docs/resort-facts/2026-12-28-europe'; os.makedirs(R,exist_ok=True); out={'made':'2026-12-28','hours':[],'night':[],'noNight':[],'seasons':[],'unknown':[]}
DROPS=json.load(open(S+'drops.json')); RENAME=json.load(open(S+'rename.json'))
for b in sys.argv[1:]:
    p=json.load(open(S+f'out/{b}/proposed.json'))
    for k in ('hours','night','noNight','seasons','unknown'):
        for e in p.get(k) or []:
            e['slug']=RENAME.get(e['slug'],[e['slug']])[0]
            if e['slug'] in DROPS.get(k,[]): e={'slug':e['slug'],'why':'only a daytime timetable, which proves nothing'}; out['unknown'].append(e); continue
            # Open every day, with no times: nothing to show.
            if k=='hours' and not any(e.get(x) for x in ('weekday','weekend','byDay')) and not any(p.get(x) for p in e.get('periods') or [] for x in ('weekday','weekend','byDay','days')) and len(e.get('days') or [])in(0,7): continue
            if e['slug'] in slugs: out[k].append(e)
for b in ('resource','resource2','resource3','review1'): # new sources for facts from sites that bar AI crawlers
    if os.path.exists(S+f'out/{b}/proposed.json'):
        p=json.load(open(S+f'out/{b}/proposed.json'))
        for k in ('hours','night','seasons'):
            new={e['slug']:e for e in p.get(k) or [] if e['slug'] in slugs}; out[k]=[e for e in out[k] if e['slug'] not in new]+list(new.values())
for k in ('hours','night','noNight','seasons'): out[k]=[e for e in out[k] if e['slug'] not in DROPS.get(k,[])]
# Open all year: the winter timetable's end isn't the end of the season.
for e in out['hours']:
    if e['slug'] in ('zermatt',): e['note']=f"Winter timetable {e['season']['from']} to {e['season']['to']}. "+(e.get('note') or '') if e.get('season') else e.get('note'); e['season']=None
json.dump(out,open(R+'/proposed.json','w'),ensure_ascii=False,indent=1); print(len(rows),'resorts',n,'webcams',{k:len(v) for k,v in out.items() if isinstance(v,list)})
