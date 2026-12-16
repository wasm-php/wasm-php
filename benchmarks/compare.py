import json, subprocess, statistics, sys, pathlib
worker=pathlib.Path(__file__).with_name('compare-worker.php')
roots=sys.argv[1:3]
if len(roots)!=2: raise SystemExit('Usage: compare.py BASELINE CANDIDATE')
for mode in (sys.argv[3:] or ['QuickJS','SQLite','emitter','cache','lookup']):
    samples=[[],[]]
    for i in range(3):
        for j in ([0,1] if i%2==0 else [1,0]):
            args=[str(worker),roots[j],mode] if mode not in ['cache','lookup'] else [str(worker.with_name(mode+'.php')),roots[j]]
            x=json.loads(subprocess.check_output(['php','-n','-d','memory_limit=2G',*args], timeout=30))
            if mode=='cache': x={'cold_ms':x['samples'][0]['load_init_ms'],'warm_ms':statistics.median(s['load_init_ms'] for s in x['samples'][1:])}
            if mode=='lookup': x={'lookup_ms':statistics.median(x)}
            samples[j].append(x)
    print(mode, json.dumps([{k:[round(statistics.median(s[k] for s in group),3),round(min(s[k] for s in group),3),round(max(s[k] for s in group),3)] for k in group[0]} for group in samples]),flush=True)
