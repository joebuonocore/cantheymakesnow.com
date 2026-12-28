"""Facts whose page bars Claude, with their new sources (out/barred/proposed.json, 2026-12-28), into the data files. Safe to run again."""
import json
A='~/ctms-alps/alps/out/barred/'; P='plugins/albrightlabs/cantheymakesnow/data/'
D={}; R={}
for f in json.load(open(A+'proposed.json'))['facts']:
    n=f['file']
    if n not in D: R[n]=open(P+n+'.json',encoding='utf-8').read(); D[n]=json.loads(R[n])
    part=D[n][f['part']]
    if f['action']=='drop': part.pop(f['slug'],None); continue
    e=f['entry']
    if (n,f['slug'])==('snowmaking','skeetawk'): e.pop('guns',None); e['sources']=[s for s in e['sources'] if 'technoalpin' not in s]
    part[f['slug']]=e
e=D['lift-hours']['resorts'].get('peekn-peak')
if e: e['note']=e['note'].replace(' Opening day Dec 28 from noon (local news).','')
for n,d in D.items():
    l=R[n].split('\n')[1]; new=json.dumps(d,indent=len(l)-len(l.lstrip()),ensure_ascii=False)+('\n' if R[n].endswith('\n') else '')
    open(P+n+'.json','w',encoding='utf-8').write(new)
print('barred facts replaced')
