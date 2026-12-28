"""Turn the finished research batches into resort seeds: name, slug, region, base and summit points
from the mapped lifts. For a split place, each lift goes to the part whose village is nearest its
bottom station (VILLAGES below, looked up once from GeoNames' towns).
Run: python3 -I seeds.py AT-7-1 FR-73 ...   Writes seeds-draft.json and prints what needs a look."""
import json,math,re,sys,collections,unicodedata,os,csv
S='~/ctms-alps/'; A=S+'alps/'
sys.path.insert(0,A)
def miles(a,b,c,d):
    p=math.pi/180; x=math.sin((c-a)*p/2)**2+math.cos(a*p)*math.cos(c*p)*math.sin((d-b)*p/2)**2; return 3958.8*2*math.atan2(math.sqrt(x),math.sqrt(1-x))
fold=lambda s: re.sub(r'[^a-z0-9]+',' ',unicodedata.normalize('NFKD',(s or '').lower()).encode('ascii','ignore').decode()).strip()
batches=sys.argv[1:]; places=[]
for b in batches:
    src={r['id']:r for r in json.load(open(A+f'batches/{b}.json'))}
    for p in json.load(open(A+f'out/{b}/places.json')): places.append((b,p,src.get(p['id'],{})))
SAME=json.load(open(A+'same-as.json')); RENAME=json.load(open(A+'rename.json'))
for _,p,_ in places:
    p['id']=SAME.get(p['id'],p['id'])
    for x in [p]+(p.get('split') or []):
        if x.get('slug') in RENAME: x['slug'],x['name']=RENAME[x['slug']]
DROPS=json.load(open(A+'drops.json')); DUP=set(DROPS.get('duplicateAreas',[]))
part={p['id']:p['partOf'] for _,p,_ in places if p.get('partOf') and p['id'] not in DUP}
ALSO=collections.defaultdict(list)
for _,p,_ in places:
    if p['id'] in part: ALSO[DROPS.get('alsoPart',{}).get(p['slug']) or p['partOf']].append(p['id'])
want={p['id'] for _,p,_ in places if (p['keep'] or p.get('partOf')) and p['id'] not in DUP}; ends=collections.defaultdict(list)
for f in json.load(open(S+'osm/lifts.geojson'))['features']:
    p=f['properties']; g=f['geometry']
    if (p.get('status') or 'operating')!='operating' or p.get('access')=='private': continue # planned and half-built ones are on the map too
    if g['type']!='LineString' or len(g['coordinates'][0])<3: continue
    iso=next((x.get('iso3166_2') for x in p.get('places') or [] if x.get('iso3166_2')),None)
    loc={fold(v.get('locality')) for x in p.get('places') or [] for v in (x.get('localized') or {}).values() if v.get('locality')}
    seen=set()
    for a in p.get('skiAreas') or []:
        i=(a.get('properties') or a).get('id')
        if i in want and part.get(i,i) not in seen:
            seen.add(part.get(i,i)); c=g['coordinates']; lo,hi=(c[0],c[-1]) if c[0][2]<=c[-1][2] else (c[-1],c[0])
            ends[part.get(i,i)].append((lo,hi,p.get('liftType'),p.get('name'),iso,loc,i in part))
towns=collections.defaultdict(list); f=os.path.expanduser('~/osrm-drive-times/japan/origins/cities500.txt')
for c in csv.reader(open(f,encoding='utf-8'),delimiter='\t',quoting=csv.QUOTE_NONE):
    if c[8] in ('AT','CH','FR','IT'):
        for n in {c[1],c[2],*c[3].split(',')}: towns[fold(n)].append((float(c[4]),float(c[5]),c[8]))
try: VILLAGES=json.load(open(A+'villages.json'))
except FileNotFoundError: VILLAGES={}
def village(x,near):
    if x['slug'] in VILLAGES: return VILLAGES[x['slug']]
    for n in (x.get('village'),x['name']):
        for w in [n]+re.split(r'\s*[(,/]\s*',n or ''):
            c=[t for t in towns.get(fold(w),[]) if miles(t[0],t[1],near[0],near[1])<25]
            if c: return min(c,key=lambda t:miles(t[0],t[1],near[0],near[1]))[:2]
_php=open('plugins/albrightlabs/cantheymakesnow/classes/Europe.php',encoding='utf-8').read(); _php=_php[_php.index('const ITALIAN_PROVINCES'):]; _php=_php[:_php.index('];')]
PROVINCE={'IT-'+p:r for r,ps in re.findall(r"'(IT-\d+)' => \[([^\]]*)\]",_php) for p in re.findall(r'\w+',ps)}
BASES=json.load(open(A+'bases.json')); PEAKS=json.load(open(A+'tops.json')) # the top lift by name, where a shared area's went to a neighbour
RUNS=collections.defaultdict(list)
TOPS=collections.defaultdict(list)
for lon,lat,m,ids,tlon,tlat,tm in json.load(open(A+'run-ends.json')):
    for i in ids:
        if i in want: RUNS[part.get(i,i)].append((lon,lat,m)); TOPS[part.get(i,i)].append((tlon,tlat,tm))
def skied(l,osm):
    "Does a run start at this lift's top station (within 500 m, and not more than 80 m below it)?"
    x,y,z=l[1][:3]; return any(r[2]>z-80 and miles(r[1],r[0],y,x)<.32 for r in TOPS[osm])
def skiable(l,osm):
    "Does a run come down to this lift's bottom station (within 300 m and 60 m of height)?"
    x,y,z=l[0][:3]; return any(abs(r[2]-z)<60 and miles(r[1],r[0],y,x)<.19 for r in RUNS[osm])
TZ={'AT':'Europe/Vienna','CH':'Europe/Zurich','FR':'Europe/Paris','IT':'Europe/Rome'}; out=[]; look=[]; moved=[]; lowered=[]
def add(b,x,lifts,osm,shared=False):
    real=[l for l in lifts if l[2] not in ('magic_carpet','rope_tow')] or lifts
    if not real: look.append((b,x['slug'],'no lifts on the map')); return
    # A practice hill folded into a resort never sets its base. bases.json names the lift to start from where the lowest one is a town's gondola.
    own=[l for l in real if not l[6]] or real; first=BASES.get(x['slug']); point=first if isinstance(first,list) else None; first=None if point else first; chosen=[l for l in real if first and (first[1:]==l[3] if first[0]=='=' else first in (l[3] or ''))]
    if first and not chosen: look.append((b,x['slug'],'base lift not found: '+first))
    low=sorted(own,key=lambda l:l[0][2])
    # The base is the lowest lift a run comes down to: a gondola up from a valley town isn't where the snow has to be.
    reached=[l for l in own if skiable(l,osm)]
    if not reached and RUNS[osm]: look.append((b,x['slug'],'no run ends at a lift: lowest lift used'))
    if not first and reached and low and min(l[0][2] for l in reached)-low[0][0][2]>150: moved.append((x['slug'],round(low[0][0][2]),low[0][3],round(min(l[0][2] for l in reached))))
    lo=min((l[0] for l in chosen or reached or own),key=lambda c:c[2]); used=[l for l in real if skied(l,osm)]; hi=max((l[1] for l in used or real),key=lambda c:c[2]); top=max((l for l in real),key=lambda l:l[1][2])
    if isinstance(PEAKS.get(x['slug']),list): y,z,m=PEAKS[x['slug']]; hi=(z,y,m)
    elif x['slug'] in PEAKS:
        named=[l for l in ends[osm] if PEAKS[x['slug']] in (l[3] or '')]
        if named: hi=max((l[1] for l in named),key=lambda c:c[2])
        else: look.append((b,x['slug'],'top lift not found: '+PEAKS[x['slug']]))
    if used and top[1][2]-hi[2]>60: lowered.append((x['slug'],round(top[1][2]),top[3],round(hi[2])))
    if point: lo=(point[1],point[0],point[2]) # [lat, lon, metres]: a lift mapped as a loop, over a ridge, or only in a bigger area
    code=json.load(open(A+'states.json')).get(x['slug']) or collections.Counter(l[4] for l in real if l[4]).most_common(1)[0][0]
    code=PROVINCE.get(code,code)
    if len(real)<2: look.append((b,x['slug'],f'{len(real)} lift'))
    if hi[2]-lo[2]<100: look.append((b,x['slug'],f'only {hi[2]-lo[2]:.0f} m high'))
    out.append({'name':x['name'],'slug':x['slug'],'state':code,'lat':round(lo[1],5),'lon':round(lo[0],5),'base_elev_ft':round(lo[2]*3.28084),'summit_elev_ft':round(hi[2]*3.28084),
      'summit_lat':round(hi[1],5),'summit_lon':round(hi[0],5),'time_zone':TZ[code[:2]],'_osm':osm,'_also':ALSO.get(x['slug']) or ([] if shared else ALSO.get(osm,[])),'_lifts':len(real),'_website':x['website'],'_webcams':x.get('webcams'),'_batch':b,**({'_village':VILLAGES.get(x['slug']) or [round(sum(l[0][1] for l in lifts)/len(lifts),4),round(sum(l[0][0] for l in lifts)/len(lifts),4)]} if shared else {})})
for b,p,src in places:
    if not p['keep'] or p.get('partOf') or p['slug'] in json.load(open(A+'drops.json')).get('places',[]): continue
    L=ends[p['id']]
    if not p.get('split'): add(b,p,L,p['id']); continue
    names={x['slug']:{fold(w) for n in (x.get('village'),x['name']) for w in [n]+re.split(r'\s*(?:[(),/]| and | et )\s*',n or '') if w and len(fold(w))>3} for x in p['split']}
    mine=collections.defaultdict(list); rest=[]
    byhand=all(x['slug'] in VILLAGES for x in p['split']) # parts in one commune: nearest village only
    for l in L:
        s=[] if byhand else [k for k,v in names.items() if v&l[5]]
        (mine[s[0]] if len(s)==1 else rest).append(l)
    mid=(sum(l[0][1] for l in L)/len(L),sum(l[0][0] for l in L)/len(L)) if L else (0,0); at={}
    for x in p['split']:
        m=mine[x['slug']]; at[x['slug']]=(sum(l[0][1] for l in m)/len(m),sum(l[0][0] for l in m)/len(m)) if m else village(x,mid)
        if not at[x['slug']]: look.append((b,x['slug'],f"village not found: {x.get('village')}"))
    known={s:v for s,v in at.items() if v}
    for l in rest:
        if known: mine[min(known,key=lambda s:miles(known[s][0],known[s][1],l[0][1],l[0][0]))].append(l)
    for x in p['split']:
        if x['slug'] in DROPS.get('places',[]): continue
        add(b,{**x,'webcams':x.get('webcams')},mine[x['slug']],p['id'],True)
json.dump(out,open(A+'seeds-draft.json','w'),ensure_ascii=False,indent=1)
print(len(out),'resorts',collections.Counter(r['state'] for r in out)); print('bases above a valley lift:'); [print('  ',*m) for m in moved]; [look.append(('merged','into a split place',s)) for k,s in ALSO.items() if k not in {r['_osm'] for r in out if '_village' not in r}|{r['slug'] for r in out}]; print('summits below a sightseeing lift:'); [print('  ',*m) for m in lowered]; print('to look at:'); [print('  ',*l) for l in look]
if '-v' in os.environ.get('V',''): [print(r['slug'],r['state'],r['_lifts'],round(r['base_elev_ft']/3.28084),round(r['summit_elev_ft']/3.28084)) for r in out]
