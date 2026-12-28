"""Drop facts of European resorts that were renamed or left out: each data file keeps what main has, plus the current list."""
import json,subprocess
P='plugins/albrightlabs/cantheymakesnow/'; now={r['slug'] for r in json.load(open(P+'updates/seeds/resorts-europe.json'))}
old=lambda f: json.loads(subprocess.run(['git','show','main:'+P+'data/'+f],capture_output=True,text=True,check=True).stdout)
def part(d,key): return d if key is None else d.get(key,{})
for f,keys in (('resort-ids.json',[None]),('webcams.json',['resorts']),('lift-hours.json',['resorts']),('night-skiing.json',['resorts','none']),('seasons.json',['resorts'])):
    raw=open(P+'data/'+f,encoding='utf-8').read(); d=json.loads(raw); was=old(f); gone=[]
    for k in keys:
        if k is not None and k not in d: k=None
        t=part(d,k); keep=set(part(was,k if k in was else None))|now
        for s in [s for s in t if s not in keep and isinstance(t[s],(dict,str,list))]: gone.append(s); del t[s]
    if gone:
        l=raw.split('\n')[1]; open(P+'data/'+f,'w',encoding='utf-8').write(json.dumps(d,indent=len(l)-len(l.lstrip()),ensure_ascii=False)+('\n' if raw.endswith('\n') else '')); print(f,'dropped',len(gone),sorted(set(gone))[:12])
