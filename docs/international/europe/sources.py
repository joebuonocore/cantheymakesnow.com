"""Does any fact about a European resort cite a site that bars Claude? (barred.json; webcam and website links are only links)"""
import json,re
A='~/ctms-alps/alps/'; P='plugins/albrightlabs/cantheymakesnow/data/'; B=json.load(open(A+'barred.json')); R={r['slug'] for r in json.load(open('plugins/albrightlabs/cantheymakesnow/updates/seeds/resorts-europe.json'))}
from urllib.parse import urlparse
OK={'bulletin.digisnow.app'} # no robots.txt
def bad(u): h=urlparse(u).netloc.lower(); return h not in OK and any((b in ('bergfex','skiresort') and h.split('.')[-2]==b) or h==b or h.endswith('.'+b) for b in B)
n=0
for f in ('lift-hours','seasons','night-skiing','snowmaking','histories','getting-there'):
    d=json.load(open(P+f+'.json'))
    for part in ('resorts','none'):
        for s,e in (d.get(part) or {}).items():
            if s in R:
                t=json.dumps(e,ensure_ascii=False); u=[x for x in re.findall(r'https?://[^"\s]+',t) if bad(x)]
                if u or re.search(r'bergfex|(?<![a-z])skiresort\.(com|info|at|ch|fr|it|de)',t): n+=1; print(f,part,s,u or 'named in the note')
print(n,'facts cite a site that bars Claude')
