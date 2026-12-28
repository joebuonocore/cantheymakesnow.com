"""List a resort's working lifts from the bottom up. python3 -I lifts.py <slug> ..."""
import json,sys
S='~/ctms-alps/'; R={r['slug']:r for r in json.load(open(S+'alps/seeds-draft.json'))}; want={}
for s in sys.argv[1:]: want.setdefault(R[s]['_osm'],s)
rows=[]
for f in json.load(open(S+'osm/lifts.geojson'))['features']:
    p=f['properties']; g=f['geometry']
    if (p.get('status') or 'operating')!='operating' or p.get('liftType') in('magic_carpet','rope_tow') or g['type']!='LineString': continue
    for a in p.get('skiAreas') or []:
        i=(a.get('properties') or a).get('id')
        if i in want:
            lo,hi=sorted((g['coordinates'][0],g['coordinates'][-1]),key=lambda x:x[2]); pl=(p.get('places') or [{}])[0]
            rows.append((want[i],round(lo[2]),round(hi[2]),p.get('name'),p.get('liftType'),round(lo[1],4),round(lo[0],4),((pl.get('localized') or {}).get('en') or {}).get('locality')))
for r in sorted(rows): print(*r)
