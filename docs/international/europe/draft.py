import json,collections,re,sys
sys.path.insert(0,'~/ctms-alps/alps'); from areas import A,L,S
EU=('AT','CH','FR','IT'); where=collections.defaultdict(collections.Counter); town=collections.defaultdict(collections.Counter)
for f in L['features']:
    p=f['properties']; pl=[x for x in p.get('places') or [] if x.get('iso3166_2')]
    for a in p.get('skiAreas') or []:
        i=(a.get('properties') or a).get('id')
        if i in A:
            for x in pl[:1]:
                where[i][x['iso3166_2']]+=1; t=((x.get('localized') or {}).get('en') or {}).get('locality')
                if t: town[i][t]+=1
SPLIT=0.6; out=[]; dropped=collections.Counter(); umb=[]
for k,a in A.items():
    if a['lifts']<2 or a['vert']<100: dropped['too small']+=1; continue
    code=where[k].most_common(1)[0][0] if where[k] else (a['places'] or [''])[0]
    if code[:2] not in EU: dropped['mostly '+code[:2]]+=1; continue
    if a['subs'] and a['covered']>=SPLIT:
        big=[o for o in a['subs'] if A[o]['lifts']>=2 and A[o]['vert']>=100]
        if len(big)>=2: umb.append((a['name'],len(big))); dropped['umbrella']+=1; continue
    out.append({'id':k,'name':a['name'],'state':code,'lifts':a['lifts'],'vert':a['vert'],'web':a['web'][:3],'wikidata':a['wd'],'towns':[t for t,_ in town[k].most_common(4)],
      'also':[c for c,_ in where[k].most_common(4)][1:],'parts':[A[o]['name'] for o in a['subs']],'in':[A[o]['name'] for o in a['parents']]})
out.sort(key=lambda r:(r['state'][:2],r['state'],-r['lifts']))
json.dump(out,open(S+'alps/draft.json','w'),ensure_ascii=False,indent=1)
print(len(out),collections.Counter(r['state'][:2] for r in out),dropped); print('umbrellas split',len(umb),umb)
print('no name',sum(1 for r in out if not r['name']),'no website',sum(1 for r in out if not r['web']),'still has parts',[(r['name'],r['parts']) for r in out if r['parts']][:12])
c=collections.Counter(r['state'] for r in out); print(len(c),'regions'); 
near=collections.defaultdict(list)
for r in out: near[re.sub(r'[^a-z]','',(r['name'] or '').lower())[:14]].append(r['name'])
print('same start',[v for v in near.values() if len(v)>1][:25])
