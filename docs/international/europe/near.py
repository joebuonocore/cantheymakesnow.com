"""Pairs of resorts whose bases or tops are close enough to be one hill entered twice."""
import json,math
R=json.load(open('~/ctms-alps/alps/seeds-draft.json')); OK={('chamonix-balme','torgon')}
km=lambda a,b:111.2*math.hypot(a[0]-b[0],(a[1]-b[1])*math.cos(math.radians(a[0])))
k=[x for x in R[0] if 'lat' in x or 'lon' in x]; 
for i,a in enumerate(R):
    for b in R[i+1:]:
        d=km((a['lat'],a['lon']),(b['lat'],b['lon'])); t=km((a['summit_lat'],a['summit_lon']),(b['summit_lat'],b['summit_lon'])) if a.get('summit_lat') and b.get('summit_lat') else 9
        if d<.6 or t<.4: print(f"{a['slug']} and {b['slug']}: bases {d:.1f} km, tops {t:.1f} km")
