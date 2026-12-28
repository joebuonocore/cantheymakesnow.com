"""Alpine ski areas at the size rule, and which are umbrellas over others (they share lifts)."""
import json,collections
S='~/ctms-alps/'
d=json.load(open(S+'osm/ski_areas.geojson')); C={'AT','CH','FR','IT'}; A={}
for f in d['features']:
    p=f['properties']; pl=p.get('places') or []; cc=[x.get('iso3166_1Alpha2') for x in pl]
    if not set(cc)&C or 'downhill' not in (p.get('activities') or []) or p.get('status')!='operating': continue
    st=p.get('statistics') or {}; n=sum(v.get('count',0) for v in ((st.get('lifts') or {}).get('byType') or {}).values())
    A[p['id']]={'id':p['id'],'name':p.get('name'),'lifts':n,'vert':round((st.get('maxElevation') or 0)-(st.get('minElevation') or 0)),
      'places':sorted({x.get('iso3166_2') for x in pl if x.get('iso3166_2')}),'cc':sorted(set(cc)),'web':p.get('websites') or [],'wd':p.get('wikidataID'),'own':set()}
L=json.load(open(S+'osm/lifts.geojson')); meta={}
for f in L['features']:
    p=f['properties']
    for a in p.get('skiAreas') or []:
        i=(a.get('properties') or a).get('id')
        if i in A: A[i]['own'].add(p['id'])
bar={k:a for k,a in A.items() if a['lifts']>=2 and a['vert']>=100}
by=collections.defaultdict(set)
for k,a in A.items():
    for l in a['own']: by[l].add(k)
for k,a in A.items():
    share=collections.Counter(o for l in a['own'] for o in by[l] if o!=k)
    a['subs']=[o for o,c in share.items() if c>=.6*len(A[o]['own']) and len(A[o]['own'])<len(a['own'])]
    a['parents']=[o for o,c in share.items() if c>=.6*len(a['own']) and len(A[o]['own'])>len(a['own'])]
    a['covered']=len({l for o in a['subs'] for l in A[o]['own']}&a['own'])/max(1,len(a['own']))
if __name__=='__main__':
    print('operating',len(A),'at the bar',len(bar),'unnamed',sum(1 for a in bar.values() if not a['name']))
    um=[a for a in bar.values() if a['subs']]; print('umbrellas at the bar',len(um),'inside an umbrella',sum(1 for a in bar.values() if a['parents']))
    for a in sorted(um,key=lambda a:-len(a['own']))[:40]: print(len(a['own']),round(a['covered'],2),a['name'],'<-',[A[o]['name'] for o in a['subs']][:9])
    big=[a for a in bar.values() if not a['subs'] and len(a['own'])>=35]; print('big with no parts',len(big))
    for a in sorted(big,key=lambda a:-len(a['own'])): print('  ',len(a['own']),a['name'],a['places'],len(a['web']))
