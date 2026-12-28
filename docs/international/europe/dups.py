"""Areas folded into another: are their lifts the same ones (a duplicate on the map) or more (openskimapAlso)?
Writes the duplicates into drops.json, so nobody has to notice them."""
import json,glob,collections
S='~/ctms-alps/'; A=S+'alps/'; d=json.load(open(A+'drops.json')); L=collections.defaultdict(set); pairs=[]
for f in glob.glob(A+'out/*/places.json'):
    for p in json.load(open(f)):
        if p.get('partOf'): pairs.append((p['slug'],p['id'],p['partOf']))
ids={x for _,a,b in pairs for x in (a,b)}
for f in json.load(open(S+'osm/lifts.geojson'))['features']:
    p=f['properties']
    for a in p.get('skiAreas') or []:
        i=(a.get('properties') or a).get('id')
        if i in ids: L[i].add(p.get('id'))
for slug,a,b in pairs:
    if a in d['duplicateAreas']: continue
    same=len(L[a]&L[b]); note='same place' if a==b else f'{len(L[a])} lifts, {same} of them already there'
    if a==b or not L[a] or same>=len(L[a])/2: d['duplicateAreas'].append(a); print('duplicate:',slug,note)
json.dump(d,open(A+'drops.json','w'),indent=1)
