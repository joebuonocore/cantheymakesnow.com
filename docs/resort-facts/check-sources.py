"""Every page the site's facts cite, in every country and pass: does its host's robots.txt keep Claude out of it?
Such pages are never read or cited (RUN.md). Reads every host's robots.txt (about 1,800, under a minute).
Run from the project root: python3 -I docs/resort-facts/check-sources.py [host...]"""
import json,re,sys,glob,urllib.request,urllib.error,collections,ssl
from urllib.parse import urlparse
from concurrent.futures import ThreadPoolExecutor
P='plugins/albrightlabs/cantheymakesnow/data/'
NAMES=('claudebot','claude-user','claude-web','claude-searchbot','anthropic-ai','anthropic')
LINKS=('webcams','resort-ids','map-hostels') # only links for visitors, nothing read from them for the page
# Seen to bar Claude (RUN.md lists them too): barred whatever their robots.txt answers today, or if it doesn't.
KNOWN=re.compile(r'(^|\.)(skiresort\.(com|info|de|at|ch|fr|it)|bergfex\.[a-z.]+|remontees-mecaniques\.net|threeriversparks\.org|echomtn\.com|springmountainadventures\.com|tourisme-en-aubrac\.com|hunthollow\.com|kanasuta\.com|skisunburst\.com|snoway\.jp|niigata-nippo\.co\.jp|france3-regions\.franceinfo\.fr|familienschiberg\.at|skilift-degersheim\.ch|valthorens\.com|mountaineers\.org|aubergedesbalcons\.com|sepaq\.com|cascadeskiclub\.org)$')
cites=collections.defaultdict(lambda: collections.defaultdict(set))
def walk(o,f,who):
    if isinstance(o,dict):
        me=o.get('slug') or o.get('id') or who
        for k,v in o.items(): walk(v,f,k if f not in('passes',) and me in('resorts','none') else me)
    elif isinstance(o,list):
        for v in o: walk(v,f,who)
    elif isinstance(o,str):
        for u in re.findall(r'https?://[^\s"<>)\]]+',o): cites[urlparse(u).netloc.lower()][u.rstrip('.,;')].add((f,who))
for f in sorted(glob.glob(P+'*.json')+glob.glob(P+'passes/*.json')):
    n='passes' if '/passes/' in f else f.split('/')[-1][:-5]
    if n in LINKS or 'drive' in n: continue
    walk(json.load(open(f,encoding='utf-8')),n,'resorts')
hosts=sys.argv[1:] or sorted(cites); ctx=ssl.create_default_context(); ctx.check_hostname=False; ctx.verify_mode=ssl.CERT_NONE
def rules(txt):
    g=[]; ag=[]; rl=None
    for l in txt.splitlines():
        l=l.split('#')[0].strip()
        if ':' not in l: continue
        k,v=[x.strip() for x in l.split(':',1)]; k=k.lower()
        if k=='user-agent':
            if rl is not None: ag=[]; rl=None
            ag.append(v.lower())
            if len(ag)==1: g.append((ag,[]))
        elif k in('allow','disallow') and g: rl=1; g[-1][1].append((k,v))
    return g
def blocked(rs,path):
    best=(-1,False)
    for k,v in rs:
        if not v: continue
        if re.match(re.escape(v).replace(r'\*','.*').replace(r'\$','$'),path) and (len(v),k=='allow')>(best[0],not best[1]): best=(len(v),k=='disallow')
    return best[1]
def get(h):
    try:
        with urllib.request.urlopen(urllib.request.Request(f'https://{h}/robots.txt',headers={'User-Agent':'Mozilla/5.0'}),timeout=9,context=ctx) as r: t=r.read(400000).decode('utf-8','replace'); return h,('html' if re.match(r'\s*(<!doctype|<html|<!--)',t,re.I) else 'ok'),t
    except urllib.error.HTTPError as e: return h,str(e.code),''
    except Exception as e: return h,'no answer',''
out={}; state=collections.Counter()
with ThreadPoolExecutor(40) as ex:
    for h,s,t in ex.map(get,hosts):
        state[s if s in('ok','html','404','403','no answer') else 'other']+=1
        if KNOWN.search(h):
            out[h]={'why':'BARS CLAUDE (never read or cite):','urls':{u:sorted(map(list,w)) for u,w in (cites.get(h) or {f'https://{h}/':set()}).items()}}; continue
        if s!='ok': continue
        G=rules(t)
        for u,w in (cites.get(h) or {f'https://{h}/':set()}).items():
            q=urlparse(u); path=(q.path or '/')+('?'+q.query if q.query else ''); why=None
            mine=[r for a,r in G if any(n in a for n in NAMES)]; star=[x for a,r in G if '*' in a for x in r]
            if any(blocked(r,path) for r in mine): why='BARS CLAUDE (never read or cite):'
            elif not mine and blocked(star,path): why='all robots'
            if why: out.setdefault(h,{'why':why,'urls':{}})['urls'][u]=sorted(map(list,w))
print(len(hosts),'hosts',dict(state)); c=collections.Counter()
for h,o in sorted(out.items(),key=lambda x:(x[1]['why'],x[0])):
    w=[tuple(x) for v in o['urls'].values() for x in v]; print(f"{o['why']:12} {h:38} {len(w):3} "+', '.join(f'{a}:{b}' for a,b in sorted(set(w))[:6])[:170])
