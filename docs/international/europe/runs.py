"""Stream OpenSkiMap's runs and keep only what the seed builder needs for the Alpine countries:
each working downhill run's lowest points and its ski areas. Writes run-ends.json (a few MB)."""
import sys,json,re
A='~/ctms-alps/alps/'; ours=re.compile(rb'"iso3166_1Alpha2":"(AT|CH|FR|IT)"'); out=[]; n=0
def pts(g):
    c=g['coordinates']; t=g['type']
    return c if t=='LineString' else [p for l in c for p in l] if t in('Polygon','MultiLineString') else [p for q in c for l in q for p in l]
for line in sys.stdin.buffer:
    if not line.startswith(b'{"geometry"') or not ours.search(line): continue
    f=json.loads(line.strip().rstrip(b',')); p=f['properties']; n+=1
    if 'downhill' not in (p.get('uses') or []) or (p.get('status') or 'operating')!='operating': continue
    c=[x for x in pts(f['geometry']) if len(x)>2]
    if not c: continue
    lo=min(c,key=lambda x:x[2]); hi=max(c,key=lambda x:x[2]); ids=[(a.get('properties') or a).get('id') for a in p.get('skiAreas') or []]
    if ids: out.append([round(lo[0],5),round(lo[1],5),round(lo[2]),ids,round(hi[0],5),round(hi[1],5),round(hi[2])])
json.dump(out,open(A+'run-ends.json','w')); print(n,'runs read,',len(out),'kept')
