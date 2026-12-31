#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 LinArt Labs, Vladimir Linartas <vladimir@linart.club>
# SPDX-License-Identifier: AGPL-3.0-or-later
"""LinArt AV1 worker: takes jobs from the Nextcloud app av1compress and encodes them on a graphics card."""
import json, os, re, shutil, signal, subprocess, sys, threading, time

C = json.load(open(sys.argv[1] if len(sys.argv) > 1 and __name__ == '__main__' else os.environ.get('AV1_CONFIG', '/etc/av1worker.json')))
DIR = C.get('ffmpeg_dir', '')
FF, FP = os.path.join(DIR, 'ffmpeg'), os.path.join(DIR, 'ffprobe')
HOST, CONT = C['data_host'].rstrip('/'), C['data_container'].rstrip('/')
WORK = HOST + '/.av1work'
DEV = C.get('device', '/dev/dri/renderD128')
ENV = dict(os.environ, LIBVA_MESSAGING_LEVEL='1')
if DIR and os.path.isdir(DIR + '/lib'):
    ENV.update(LD_LIBRARY_PATH=DIR + '/lib', ONEVPL_SEARCH_PATH=DIR + '/lib')

# name: (options before the input, filter that hands frames to the encoder, encoder options for quality q)
ENCODERS = {
    'qsv': (['-init_hw_device', 'qsv=q:hw,child_device=' + DEV], 'format=p010',
            lambda q: ['-c:v', 'av1_qsv', '-preset', 'veryslow', '-global_quality', str(q)]),
    'nvenc': ([], 'format=p010',
              lambda q: ['-c:v', 'av1_nvenc', '-preset', 'p7', '-tune', 'hq', '-rc', 'vbr', '-cq', str(q + 4), '-b:v', '0']),
    'vaapi': (['-init_hw_device', 'vaapi=v:' + DEV, '-filter_hw_device', 'v'], 'format=p010,hwupload',
              lambda q: ['-c:v', 'av1_vaapi', '-rc_mode', 'CQP', '-global_quality', str(70 + (q - 24) * 5)]),
    'cpu': ([], 'format=yuv420p10le', lambda q: ['-c:v', 'libsvtav1', '-preset', '6', '-crf', str(q + 4)]),
}
NAMES = {'qsv': 'Intel Quick Sync', 'nvenc': 'NVIDIA NVENC', 'vaapi': 'VA-API', 'cpu': 'Processor (SVT-AV1, slow)'}
ENC = None          # chosen by find_encoder()
STALL = 900
BROWSER = {'aac', 'mp3', 'opus', 'vorbis', 'flac'}      # sound that web browsers can play
child = None


def log(*a): print(*a, flush=True)


def stop(*_):
    if child and child.poll() is None: child.kill()
    log('stopping'); os._exit(0)


def occ(action, **kw):
    cmd = C['occ'] + ['av1compress:worker', action]
    for k, v in kw.items():
        if v is True: cmd.append('--' + k)
        elif v is not False: cmd.append(f'--{k}={v}')
    p = subprocess.run(cmd, capture_output=True, text=True, timeout=1800, stdin=subprocess.DEVNULL)
    for line in reversed(p.stdout.splitlines()):
        if line.startswith('{'): return json.loads(line)
    raise RuntimeError('occ: ' + (p.stderr or p.stdout or 'no answer').strip()[-300:])


def run(cmd, timeout=None):
    return subprocess.run(cmd, capture_output=True, text=True, errors='replace', env=ENV, stdin=subprocess.DEVNULL, timeout=timeout)


def clean(err): return ' '.join(x for x in err.splitlines() if x.strip() and not x.startswith('libva'))


def probe(f):
    p = run([FP, '-v', 'error', '-show_streams', '-show_format', '-of', 'json', f], 300)
    j = json.loads(p.stdout or '{}')
    if not j.get('streams'): raise RuntimeError('Cannot read the file: ' + p.stderr[-200:])
    return j


def find_encoder():
    """Tries the encoders for real: a listed encoder says nothing about the card or its driver"""
    global ENC
    want = C.get('encoder', 'auto')
    names = [n for n in ENCODERS if n != 'cpu' or C.get('allow_cpu')] if want == 'auto' else [want]
    why = ''
    for n in names:
        pre, hand, opts = ENCODERS[n]
        p = run([FF, '-v', 'error', *pre, '-f', 'lavfi', '-i', 'testsrc2=s=640x360:d=1', '-vf', hand, *opts(24), '-f', 'null', '-'], 120)
        if p.returncode == 0:
            ENC = n
            return True, C.get('gpu_name') or NAMES[n]
        why += f'{n}: {clean(p.stderr)[-120:]} '
    ENC = None
    return False, why.strip()[-400:] or 'No encoder'


def encode(job, src, tmp, vf, dur, q, extra, fps):
    """returns None when done, 'cancel' when stopped by the app, or an error text"""
    global child
    pre, hand, opts = ENCODERS[ENC]
    cmd = [FF, '-y', '-v', 'error', '-nostats', '-progress', 'pipe:1', '-fflags', '+genpts', *pre, '-i', src, '-map', '0:V:0', '-map', '0:a?', *extra,
           '-map_metadata', '0', '-map_chapters', '0', '-vf', vf + hand, *opts(q), '-g', '240',
           '-c:a', 'copy', '-max_muxing_queue_size', '4096', '-f', 'matroska', tmp]
    errf = open(tmp + '.log', 'w+')
    child = subprocess.Popen(cmd, stdout=subprocess.PIPE, stderr=errf, stdin=subprocess.DEVNULL, env=ENV, text=True)
    st = {'t': 0.0, 'frame': 0, 'move': time.time()}
    def reader():
        # out_time follows the slowest track: a subtitle track with three lines holds it back for an hour.
        # The frame counter shows what the encoder really does.
        for line in child.stdout:
            m = re.match(r'frame=\s*(\d+)', line)
            if m and int(m[1]) > st['frame']:
                st['frame'] = int(m[1]); st['move'] = time.time(); st['t'] = max(st['t'], st['frame'] / fps)
    threading.Thread(target=reader, daemon=True).start()
    told, res = 0, None
    while child.poll() is None:
        time.sleep(1)
        if time.time() - told > 30:
            told = time.time()
            try:
                if not occ('progress', id=job['id'], percent=int(min(95, st['t'] * 95 / dur))).get('continue', True): res = 'cancel'
            except Exception as e: log('progress:', e)      # Nextcloud restarting: keep encoding
        if time.time() - st['move'] > STALL: res = 'Encoder stalled'
        if res: child.kill(); child.wait(); break
    rc = child.wait(); child = None
    errf.seek(0); err = clean(errf.read())[-600:]
    errf.close(); os.unlink(tmp + '.log')
    return res or (None if rc == 0 else 'ffmpeg: ' + (err or f'code {rc}')[-400:])


def start(f, which):
    """first time stamp of a track; for audio the packets, because priming samples start below zero"""
    if which == 'v':
        x = run([FP, '-v', 'error', '-select_streams', 'V:0', '-show_entries', 'stream=start_time', '-of', 'csv=p=0', f], 300).stdout
    else:
        x = run([FP, '-v', 'error', '-select_streams', 'a:0', '-read_intervals', '%+#30', '-show_entries', 'packet=pts_time', '-of', 'csv=p=0', f], 300).stdout
    t = [float(n) for n in re.findall(r'-?\d+\.\d+', x)]
    return min(t) if t else None


def similar(src, tmp, dur, vf, shift, fps):
    """Compares the picture at three places. Seeking can land one frame off, so the neighbours count too."""
    got = []
    small = 'scale=320:180,format=yuv420p,setpts=N/25/TB'
    for part in (0.2, 0.5, 0.8):
        best = 0.0
        for off in (0, 1 / fps, -1 / fps):
            s, o = dur * part, dur * part + shift + off
            p = run([FF, '-hide_banner', '-ss', f'{s:.3f}', '-t', '4', '-i', src, '-ss', f'{o:.3f}', '-t', '4', '-i', tmp,
                     '-filter_complex', f'[0:v]{vf}{small}[a];[1:v]{small}[b];[a][b]ssim', '-an', '-sn', '-f', 'null', '-'], 600)
            m = re.search(r'All:([0-9.]+)', p.stderr)
            best = max(best, float(m[1]) if m else 0.0)
            if best > 0.97: break
        got.append(round(best, 4))
    return sorted(got)[1], got


def real_end(src, dur):
    """last time stamp that is really in the file; an incomplete download ends long before its stated duration"""
    x = run([FP, '-v', 'error', '-read_intervals', f'{max(0, dur - 40):.0f}', '-show_entries', 'packet=pts_time', '-of', 'csv=p=0', src], 1200).stdout
    t = [float(n) for n in re.findall(r'-?\d+\.\d+', x)]
    return max(t) if t else None


def loudest(f, dur):
    """peak of the first sound track in dB at a few places; None when nothing can be decoded"""
    best = None
    for part in (0.3, 0.6, 0.45, 0.8, 0.1):
        p = run([FF, '-hide_banner', '-nostats', '-ss', f'{dur * part:.2f}', '-i', f, '-t', '20', '-map', '0:a:0', '-af', 'volumedetect', '-f', 'null', '-'], 300)
        m = re.search(r'max_volume: (-?[0-9.]+|-inf) dB', p.stderr)
        if m: best = max(float(m[1]), -999.0 if best is None else best)
        if best is not None and best > -60: break
    return best


def diagnose(f, info=None):
    """(result of the sound check, codecs): is there sound, can it be heard, can a web browser play it?"""
    info = info or probe(f)
    codecs = [s.get('codec_name', '?') for s in info['streams'] if s['codec_type'] == 'audio']
    names = ' '.join(dict.fromkeys(codecs))[:64]
    if not codecs: return 'none', ''
    peak = loudest(f, float(info['format'].get('duration') or 0))
    if peak is None: return 'broken', names
    if peak < -60: return 'silent', names
    return ('ok' if BROWSER & set(codecs) else 'browser'), names


def local(path):
    if not path.startswith(CONT + '/'): raise RuntimeError('File is outside the data folder')
    return HOST + path[len(CONT):]


def packets(f):
    return run([FP, '-v', 'error', '-count_packets', '-select_streams', 'V:0', '-show_entries', 'stream=nb_read_packets', '-of', 'csv=p=0', f], 1800).stdout.strip()


def add_browser_sound(job):
    """Copies everything and adds the first sound track once more as AAC stereo. The picture is not encoded again."""
    src = local(job['file']); tmp = f'{WORK}/{job["id"]}.sound.mkv'
    i = probe(src); n = sum(s['codec_type'] == 'audio' for s in i['streams'])
    if shutil.disk_usage(WORK).free < os.path.getsize(src) * 1.2 + C.get('min_free_gb', 20) * 1e9: raise RuntimeError('Not enough free disk space')
    p = run([FF, '-y', '-v', 'error', '-i', src, '-map', '0:V:0', '-map', '0:a', '-map', '0:a:0', '-map', '0:s?', '-map', '0:t?', '-map_metadata', '0', '-map_chapters', '0',
             '-c', 'copy', f'-c:a:{n}', 'aac', f'-ac:a:{n}', '2', f'-b:a:{n}', '160k', f'-disposition:a:{n}', '0', f'-metadata:s:a:{n}', 'title=AAC stereo (browser)',
             '-max_muxing_queue_size', '4096', '-f', 'matroska', tmp], 3 * 3600)
    if p.returncode: raise RuntimeError('ffmpeg: ' + clean(p.stderr)[-300:])
    o = probe(tmp)
    if len(o['streams']) != len(i['streams']) + 1 or abs(float(o['format']['duration']) - float(i['format']['duration'])) > 2: raise RuntimeError('Tracks or length differ')
    if packets(src) != packets(tmp): raise RuntimeError('Picture differs')
    state, names = diagnose(tmp, o)
    if state != 'ok': raise RuntimeError('No sound for browsers: ' + state)
    st = os.stat(src); os.utime(tmp, (st.st_atime, st.st_mtime)); own(tmp)
    r = occ('repaired', id=job['id'], tmp=CONT + '/.av1work/' + os.path.basename(tmp), codecs=names)
    if not r['ok']: raise RuntimeError(r['error'])
    log('browser sound added', job['id'], os.path.basename(src))


def sound_work():
    """One step of the sound check while no video is waiting. False when there is nothing to do."""
    job = occ('check').get('job')
    if job:
        try: state, names = diagnose(local(job['file']))
        except Exception as e: state, names = 'broken', ''; log('sound', job['id'], e)
        occ('sound', id=job['id'], sound=state, codecs=names)
        if state not in ('ok', 'browser'): log('sound', state, job['id'], os.path.basename(job['file']))
        return True
    job = occ('repair').get('job')
    if not job: return False
    try: add_browser_sound(job)
    except Exception as e:
        log('sound', job['id'], e); occ('sound', id=job['id'], sound='addfail', codecs='')
    return True


def estimate(src, tmp, dur, vf, q, vindex):
    """Expected saving in percent from six short samples; None when it cannot be measured"""
    n, part = 6, 15
    pre, hand, opts = ENCODERS[ENC]
    before_v = before_all = after = 0.0
    for k in range(n):
        t = dur * (k + 0.5) / n
        r = run([FP, '-v', 'error', '-read_intervals', f'{t:.2f}%+{part}', '-show_entries', 'packet=stream_index,pts_time,size', '-of', 'csv=p=0', src], 300)
        size, lo, hi = {}, {}, {}
        for line in r.stdout.splitlines():
            m = re.match(r'(\d+),(-?[0-9.]+),(\d+)', line)
            if not m: continue
            i, pts, b = int(m[1]), float(m[2]), int(m[3])
            size[i] = size.get(i, 0) + b; lo[i] = min(lo.get(i, pts), pts); hi[i] = max(hi.get(i, pts), pts)
        if vindex not in size or hi[vindex] - lo[vindex] < 3: return None
        span = hi[vindex] - lo[vindex]
        e = run([FF, '-y', '-v', 'error', *pre, '-ss', f'{t:.2f}', '-i', src, '-t', str(part), '-map', '0:V:0', '-an', '-sn', '-dn', '-vf', vf + hand,
                 *opts(q), '-g', '240', '-f', 'matroska', tmp], 600)
        if e.returncode: return None
        before_v += size[vindex] / span; before_all += sum(size.values()) / span; after += os.path.getsize(tmp) / part
        os.unlink(tmp)
    return 100 * (before_v - after) / before_all if before_all else None


def do(job):
    src = local(job['file'])
    i = probe(src); vs = [s for s in i['streams'] if s['codec_type'] == 'video' and not s.get('disposition', {}).get('attached_pic')]
    if not vs: return occ('skip', id=job['id'], message='No video stream')
    v = vs[0]
    if v['codec_name'] == 'av1': return occ('skip', id=job['id'], message='Already AV1')
    if any(d.get('dv_profile') == 5 for d in v.get('side_data_list', [])): return occ('skip', id=job['id'], message='Dolby Vision profile 5 would lose its colours')
    dur = float(i['format'].get('duration') or 0); size = os.path.getsize(src)
    if dur < 1: return occ('skip', id=job['id'], message='Unknown or too short duration')
    if shutil.disk_usage(WORK).free < size + C.get('min_free_gb', 20) * 1e9: raise RuntimeError('Not enough free disk space')
    tmp = f'{WORK}/{job["id"]}.mkv'
    vf = 'bwdif=mode=send_frame:deint=interlaced,' if v.get('field_order') in ('tt', 'bb', 'tb', 'bt') else ''
    text = [s for s in i['streams'] if s['codec_type'] == 'subtitle']
    num, den = (float(x) for x in (v.get('avg_frame_rate') or '25/1').split('/'))
    fps = num / den if num and den else 25
    subc = 'srt' if any(s.get('codec_name') == 'mov_text' for s in text) else 'copy'
    if dur > 300:
        end = real_end(src, dur)
        if end is not None and end < dur - 60:
            return occ('fail', id=job['id'], message=f'The original is incomplete: it ends at {end / 60:.0f} of {dur / 60:.0f} minutes', final=True)
        try: est = estimate(src, tmp, dur, vf, job['quality'], v['index'])
        except subprocess.TimeoutExpired: est = None
        if est is not None:
            log(f'estimate {est:.0f} %', job['id'], os.path.basename(src))
            if est < job['minSaving']:
                return occ('skip', id=job['id'], message=f'Not worth it: about {est:.0f} % smaller (sample test)' if est > 0 else 'Not worth it: AV1 would be larger (sample test)')
    log('encode', job['id'], os.path.basename(src))
    note = encode(job, src, tmp, vf, dur, job['quality'], ['-map', '0:s?', '-c:s', subc, '-map', '0:t?', '-c:t', 'copy'], fps)
    if note == 'cancel': log('cancelled'); return
    if note: raise RuntimeError(note)
    new = os.path.getsize(tmp); o = probe(tmp)
    if abs(float(o['format']['duration']) - dur) > max(3, dur * 0.002): raise RuntimeError(f'Duration differs: {dur:.0f} s / {float(o["format"]["duration"]):.0f} s')
    for kind in ('audio', 'subtitle'):
        a, b = (sum(s['codec_type'] == kind for s in x['streams']) for x in (i, o))
        if a != b: raise RuntimeError(f'{kind} tracks differ: {a} / {b}')
    if new > size * (100 - job['minSaving']) / 100: return occ('skip', id=job['id'], message=f'Saves too little: {100 - new * 100 // size} %' if new < size else 'AV1 would be larger than the original')
    occ('progress', id=job['id'], percent=96)
    p = run([FF, '-v', 'error', '-i', tmp, '-map', '0:v:0', '-f', 'null', '-'], 6 * 3600)
    # Equal time stamps only bother the null muxer, the picture itself is decoded fine
    bad = [x for x in p.stderr.splitlines() if not x.startswith('libva') and 'non monotonically increasing dts' not in x and x.strip()]
    if p.returncode or bad: raise RuntimeError('Result does not decode cleanly: ' + ' '.join(bad)[-200:])
    v0, v1 = start(src, 'v'), start(tmp, 'v')
    if v0 is None or v1 is None: raise RuntimeError('Cannot check the time stamps')
    if any(x['codec_type'] == 'audio' for x in i['streams']):
        a0, a1 = start(src, 'a'), start(tmp, 'a')
        if a0 is None or a1 is None: raise RuntimeError('Cannot check the audio time stamps')
        off = (v1 - a1) - (v0 - a0)
        log(f'sync offset {off * 1000:.0f} ms')
        if abs(off) > 0.06: raise RuntimeError(f'Sound and picture shifted by {off * 1000:.0f} ms')
    if dur >= 30:
        mid, allv = similar(src, tmp, dur, vf, v1 - v0, fps)
        log('picture check', allv)
        if mid < 0.95: raise RuntimeError(f'Picture differs from the original (SSIM {mid:.2f})')
    sound, codecs = diagnose(tmp, o)
    if sound in ('silent', 'broken') and diagnose(src, i)[0] != sound: raise RuntimeError(f'The sound of the result is {sound}, the original is fine')
    st = os.stat(src); os.utime(tmp, (st.st_atime, st.st_mtime)); own(tmp)
    r = occ('complete', id=job['id'], tmp=CONT + '/.av1work/' + os.path.basename(tmp), sound=sound, codecs=codecs)
    log('done' if r['ok'] else 'refused: ' + r['error'], f'{size / 1e9:.2f} -> {new / 1e9:.2f} GB')
    if not r['ok']: occ('fail', id=job['id'], message=r['error'])


def own(path):
    st = os.stat(HOST)
    os.chown(path, C.get('owner', st.st_uid), C.get('group', C.get('owner', st.st_gid)))


def main():
    signal.signal(signal.SIGTERM, stop); signal.signal(signal.SIGINT, stop)
    os.makedirs(WORK, exist_ok=True); own(WORK); os.chmod(WORK, 0o750)
    hello = scan = 0
    ready = False
    while True:
        try:
            if not hello or time.time() - hello > 3600 or not ready:
                for f in os.listdir(WORK): os.unlink(f'{WORK}/{f}')
                ready, name = find_encoder()
                r = occ('hello', message=name, ok=ready)
                if not r['ok']: raise RuntimeError(r['error'])
                if not hello: log('ready:' if ready else 'no encoder:', name, r)
                hello = time.time()
            if time.time() - scan > 900:
                r = occ('scan'); scan = time.time()
                if r.get('added'): log('new videos:', r['added'])
            r = occ('replace')
            if r.get('replaced'): log('replaced:', r['replaced'])
            job = occ('claim').get('job') if ready else None
            if not job:
                if not sound_work(): time.sleep(30)
                for f in os.listdir(WORK): os.unlink(f'{WORK}/{f}')
                continue
            try: do(job)
            except Exception as e:
                log('error', job['id'], e); occ('fail', id=job['id'], message=str(e)[:500])
            for f in os.listdir(WORK): os.unlink(f'{WORK}/{f}')
        except Exception as e:
            log('waiting:', e); time.sleep(60)               # e.g. Nextcloud is restarting


if __name__ == '__main__': main()
