# SPDX-FileCopyrightText: 2026 LinArt Labs, Vladimir Linartas <vladimir@linart.club>
# SPDX-License-Identifier: AGPL-3.0-or-later
"""python3 check_estimate.py FILE...  - what the sample test says about files; changes nothing"""
import sys, os
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import av1worker as w
ok, name = w.find_encoder()
print(name)
if not ok: sys.exit(1)
for f in sys.argv[1:]:
    i = w.probe(f); v = [s for s in i['streams'] if s['codec_type'] == 'video'][0]; d = float(i['format']['duration'])
    e = w.real_end(f, d)
    r = w.estimate(f, '/tmp/av1est.mkv', d, '', 24, v['index'])
    print(f'{os.path.basename(f)[:45]:46} estimate {r if r is None else round(r)} %  ends {e and e / 60:.0f}/{d / 60:.0f} min', flush=True)
