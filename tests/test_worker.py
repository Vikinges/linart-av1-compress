# SPDX-FileCopyrightText: 2026 LinArt Labs, Vladimir Linartas <vladimir@linart.club>
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Needs ffmpeg with libx264 and libsvtav1. Runs the real worker against a stand-in for occ."""
import json, os, shutil, subprocess, sys, tempfile, unittest

BASE = tempfile.mkdtemp()
os.environ['AV1_CONFIG'] = BASE + '/c.json'
os.makedirs(BASE + '/data/.av1work')
json.dump({'occ': ['true'], 'data_host': BASE + '/data', 'data_container': '/nc', 'encoder': 'cpu', 'min_free_gb': 0}, open(BASE + '/c.json', 'w'))
sys.path.insert(0, os.path.join(os.path.dirname(__file__), '../worker'))
import av1worker as w

calls = []


def occ(action, **kw):
    calls.append((action, kw))
    if action == 'complete': shutil.copy(BASE + '/data/.av1work/7.mkv', BASE + '/out.mkv')
    return {'ok': True, 'continue': True}


w.occ = occ


def ff(*a): subprocess.run(['ffmpeg', '-v', 'error', '-y', *a], check=True)


class WorkerTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        assert w.find_encoder()[0]
        open(BASE + '/s.srt', 'w').write('1\n00:00:01,000 --> 00:00:02,000\nHello\n')
        src = ['-f', 'lavfi', '-i', 'mandelbrot=s=320x180:r=25', '-f', 'lavfi', '-i', 'sine', '-i', BASE + '/s.srt', '-t', '40',
               '-map', '0:v', '-map', '1:a', '-map', '2:s', '-c:v', 'libx264', '-preset', 'veryfast']
        ff(*src, '-crf', '8', '-c:a', 'aac', '-c:s', 'srt', BASE + '/data/big.mkv')
        ff(*src, '-crf', '48', '-c:a', 'aac', '-c:s', 'srt', BASE + '/data/small.mkv')
        ff(*src, '-crf', '8', '-c:a', 'aac', '-c:s', 'mov_text', BASE + '/data/phone.mp4')

        ff('-i', BASE + '/data/big.mkv', '-c', 'copy', '-c:a', 'ac3', BASE + '/data/ac3.mkv')
        ff('-i', BASE + '/data/big.mkv', '-c', 'copy', '-c:a', 'ac3', '-af', 'volume=0', BASE + '/data/silent.mkv')
        ff('-i', BASE + '/data/big.mkv', '-c', 'copy', '-an', BASE + '/data/mute.mkv')

    @classmethod
    def tearDownClass(cls): shutil.rmtree(BASE)

    def job(self, name):
        calls.clear()
        w.do({'id': 7, 'file': '/nc/' + name, 'quality': 24, 'minSaving': 10})
        return [c for c in calls if c[0] != 'progress']

    def test_compresses_and_keeps_all_tracks(self):
        self.assertEqual(['complete'], [c[0] for c in self.job('big.mkv')])
        kinds = [s['codec_name'] for s in w.probe(BASE + '/out.mkv')['streams']]
        self.assertEqual(['av1', 'aac', 'subrip'], kinds)
        self.assertLess(os.path.getsize(BASE + '/out.mkv'), os.path.getsize(BASE + '/data/big.mkv'))

    def test_mp4_with_text_subtitles(self):
        self.assertEqual(['complete'], [c[0] for c in self.job('phone.mp4')])

    def test_skips_when_nothing_is_saved(self):
        self.assertEqual(['skip'], [c[0] for c in self.job('small.mkv')])

    def test_skips_av1(self):
        ff('-i', BASE + '/data/big.mkv', '-t', '3', '-c:v', 'libsvtav1', '-preset', '10', BASE + '/data/a.mkv')
        self.assertIn('Already AV1', self.job('a.mkv')[0][1]['message'])

    def test_refuses_files_outside_the_data_folder(self):
        with self.assertRaises(RuntimeError): w.do({'id': 7, 'file': '/etc/passwd', 'quality': 24, 'minSaving': 10})

    def test_picture_check_finds_a_shift(self):
        a, b = BASE + '/data/big.mkv', BASE + '/data/small.mkv'
        self.assertGreater(w.similar(a, a, 40, '', 0, 25)[0], 0.99)
        self.assertLess(w.similar(a, b, 40, '', 3, 25)[0], 0.95)

    def test_notices_an_incomplete_download(self):
        data = open(BASE + '/data/big.mkv', 'rb').read()
        open(BASE + '/cut.mkv', 'wb').write(data[:len(data) // 2])
        self.assertLess(w.real_end(BASE + '/cut.mkv', 40), 30)


    def test_sound_check(self):
        for name, want in (('big', ('ok', 'aac')), ('ac3', ('browser', 'ac3')), ('silent', ('silent', 'ac3')), ('mute', ('none', ''))):
            self.assertEqual(want, w.diagnose(f'{BASE}/data/{name}.mkv'), name)

    def test_sound_result_is_reported(self):
        self.assertEqual('browser', self.job('ac3.mkv')[-1][1]['sound'])

    def test_adds_a_track_for_browsers_and_keeps_the_original_first(self):
        calls.clear()
        shutil.copy(BASE + '/data/ac3.mkv', BASE + '/data/done.mkv')
        w.add_browser_sound({'id': 7, 'file': '/nc/done.mkv'})
        self.assertEqual('repaired', calls[-1][0])
        s = w.probe(BASE + '/data/.av1work/7.sound.mkv')['streams']
        self.assertEqual(['h264', 'ac3', 'aac', 'subrip'], [x['codec_name'] for x in s])
        self.assertEqual((2, 0), (s[2]['channels'], s[2]['disposition']['default']))
        self.assertEqual(('ok', 'ac3 aac'), w.diagnose(BASE + '/data/.av1work/7.sound.mkv'))


if __name__ == '__main__': unittest.main()
