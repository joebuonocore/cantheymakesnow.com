"""Resorts whose two nearest towns are both in another country: probably filed in the wrong one (states.json corrects it)."""
import json,csv,os
S='~/ctms-alps/alps/'; T=[]; OK={'chamonix-balme','porte-puymorens','abries'}
for c in csv.reader(open(os.path.expanduser('~/osrm-drive-times/japan/origins/cities500.txt'),encoding='utf-8'),delimiter='\t',quoting=csv.QUOTE_NONE):
    if c[8] in ('AT','CH','FR','IT','DE','SI','AD','ES','LI') and c[6]=='P': T.append((float(c[4]),float(c[5]),c[8],c[1]))
for r in json.load(open(S+'seeds-draft.json')):
    n=sorted(T,key=lambda t:(t[0]-r['lat'])**2+((t[1]-r['lon'])*.7)**2)[:2]
    if r['slug'] not in OK and all(x[2]!=r['state'][:2] for x in n): print('near a border:',r['slug'],r['state'],[(x[3],x[2]) for x in n])
