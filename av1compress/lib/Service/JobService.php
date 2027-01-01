<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LinArt Labs, Vladimir Linartas <vladimir@linart.club>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Av1Compress\Service;

use OCA\Av1Compress\AppInfo\Application;
use OCA\Av1Compress\Db\Job;
use OCA\Av1Compress\Db\JobMapper;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\IAppConfig;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Notification\IManager as INotificationManager;

class JobService {
	public const MAX_ATTEMPTS = 3;
	/**
	 * Results of the sound check: ok; browser = no track that web browsers can play; added = browser track added;
	 * none = no sound track; silent; broken = sound cannot be decoded; addfail = adding a track failed; gone = file moved or deleted
	 */
	public const SOUND = ['ok', 'browser', 'added', 'none', 'silent', 'broken', 'addfail', 'gone'];

	public function __construct(
		private JobMapper $jobs,
		private IRootFolder $root,
		private IAppConfig $config,
		private IUserManager $users,
		private IUserSession $session,
		private INotificationManager $notifications,
	) {}

	public function settings(): array {
		$c = $this->config;
		$a = Application::APP_ID;
		return [
			'replace' => $c->getValueBool($a, 'replace', false),
			'paused' => $c->getValueBool($a, 'paused', false),
			'quality' => $c->getValueInt($a, 'quality', 24),
			'minSaving' => $c->getValueInt($a, 'min_saving', 10),
			'watch' => $c->getValueString($a, 'watch', ''),
			'browserSound' => $c->getValueBool($a, 'browser_sound', false),
			'minSizeMb' => $c->getValueInt($a, 'min_size_mb', 50),
			'waitHours' => $c->getValueInt($a, 'wait_hours', 0),
			'fromHour' => $c->getValueInt($a, 'from_hour', 0),
			'toHour' => $c->getValueInt($a, 'to_hour', 0),
			'timeZone' => $c->getValueString($a, 'time_zone', 'UTC'),
			'notify' => $c->getValueString($a, 'notify_user', '') !== '',
		];
	}

	/** Changes only the settings that are given */
	public function saveSettings(array $new, string $uid): void {
		$a = Application::APP_ID;
		$c = $this->config;
		$old = $this->settings();
		if (($new['browserSound'] ?? false) && !$old['browserSound']) {
			foreach ($this->jobs->bySound(['addfail'], 10000) as $job) { // switching it on again is the retry
				$job->setSound('browser');
				$this->jobs->update($job);
			}
		}
		foreach (['replace' => 'replace', 'paused' => 'paused', 'browserSound' => 'browser_sound'] as $k => $key) {
			if (isset($new[$k])) {
				$c->setValueBool($a, $key, (bool)$new[$k]);
			}
		}
		foreach (['quality' => ['quality', 18, 40], 'minSaving' => ['min_saving', 0, 90], 'minSizeMb' => ['min_size_mb', 0, 1000000],
			'waitHours' => ['wait_hours', 0, 8760], 'fromHour' => ['from_hour', 0, 23], 'toHour' => ['to_hour', 0, 23]] as $k => [$key, $min, $max]) {
			if (isset($new[$k])) {
				$c->setValueInt($a, $key, max($min, min($max, (int)$new[$k])));
			}
		}
		if (isset($new['timeZone']) && in_array($new['timeZone'], \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
			$c->setValueString($a, 'time_zone', $new['timeZone']);
		}
		if (isset($new['notify'])) {
			$c->setValueString($a, 'notify_user', $new['notify'] ? $uid : '');
		}
		if (isset($new['watch'])) {
			$c->setValueString($a, 'watch', implode("\n", array_map(static fn (array $w) => $w[0] . ':' . $w[1], self::watchList((string)$new['watch']))));
			$this->requestScan();
		}
	}

	/** "user:/path" per line @return list<array{string, string}> without duplicates */
	public static function watchList(string $text): array {
		$out = [];
		foreach (preg_split('/\R/', $text) ?: [] as $line) {
			if (!str_contains($line, ':')) {
				continue;
			}
			[$uid, $path] = array_map('trim', explode(':', $line, 2));
			$path = '/' . trim($path, '/');
			if ($uid !== '') {
				$out[$uid . ':' . $path] = [$uid, $path];
			}
		}
		return array_values($out);
	}

	/** The worker looks for new videos the next time it asks for work, at most half a minute later */
	public function requestScan(): void {
		$this->config->setValueBool(Application::APP_ID, 'scan_now', true);
	}

	/** From 22 to 6 goes over midnight; the same hour twice means always */
	public static function inWindow(int $from, int $to, int $hour): bool {
		return $from === $to || ($from < $to ? $hour >= $from && $hour < $to : $hour >= $from || $hour < $to);
	}

	private function mayStart(array $s): bool {
		return self::inWindow($s['fromHour'], $s['toHour'], (int)(new \DateTime('now', new \DateTimeZone($s['timeZone'])))->format('G'));
	}

	public function hello(string $gpu, bool $ok): void {
		$this->config->setValueString(Application::APP_ID, 'gpu', $gpu);
		$this->config->setValueBool(Application::APP_ID, 'gpu_ok', $ok);
		$this->seen();
	}

	public function seen(): void {
		$this->config->setValueInt(Application::APP_ID, 'seen', time());
	}

	public function worker(): array {
		$a = Application::APP_ID;
		$seen = $this->config->getValueInt($a, 'seen', 0);
		return ['seen' => $seen, 'online' => time() - $seen < 300, 'gpu' => $this->config->getValueString($a, 'gpu', ''),
			'gpuOk' => $this->config->getValueBool($a, 'gpu_ok', false)];
	}

	private function home(string $uid): Folder {
		$user = $this->users->get($uid);
		if ($user === null) {
			throw new \RuntimeException('User not found: ' . $uid);
		}
		// The trash bin needs a user session to know whose file is deleted
		if ($this->session->getUser()?->getUID() !== $uid) {
			$this->session->setUser($user);
		}
		return $this->root->getUserFolder($uid);
	}

	private function rel(Folder $home, Node $n): string {
		return (string)$home->getRelativePath($n->getPath());
	}

	/** /films/a/b.mkv -> /films_AV1/a/b.AV1.mkv; a file in the root goes to /AV1/ */
	public static function outPath(string $path, bool $keepExtension = false): string {
		$parts = explode('/', ltrim($path, '/'));
		$file = (string)array_pop($parts);
		$name = ($keepExtension ? $file : pathinfo($file, PATHINFO_FILENAME)) . '.AV1.mkv';
		$top = $parts ? array_shift($parts) . '_AV1' : 'AV1';
		return '/' . implode('/', [$top, ...$parts, $name]);
	}

	/** film.avi next to film.mkv: both would get the same result name */
	private function hasTwin(File $f): bool {
		$base = pathinfo($f->getName(), PATHINFO_FILENAME);
		foreach ($f->getParent()->getDirectoryListing() as $n) {
			if ($n->getId() !== $f->getId() && $n instanceof File && str_starts_with($n->getMimeType(), 'video/')
				&& pathinfo($n->getName(), PATHINFO_FILENAME) === $base) {
				return true;
			}
		}
		return false;
	}

	private static function isOutput(string $path): bool {
		return str_ends_with($path, '.AV1.mkv');
	}

	/** @return int number of jobs added */
	public function enqueueNode(string $uid, Node $node, int $priority, int $minSize = 0, int $minAge = 0, bool $retry = true): int {
		$files = $node instanceof Folder ? $node->searchByMime('video') : [$node];
		$home = $this->home($uid);
		$n = 0;
		foreach ($files as $f) {
			$rel = $this->rel($home, $f);
			if (!$f instanceof File || !str_starts_with($f->getMimeType(), 'video/') || $rel === '' || self::isOutput($rel)
				|| $f->getSize() < $minSize || time() - $f->getMTime() < $minAge) {
				continue;
			}
			$job = $this->jobs->byFile($f->getId());
			if ($job !== null) {
				$again = $retry && in_array($job->getStatus(), ['failed', 'cancelled', 'skipped'], true);
				if ($again) {
					$job->setStatus('queued');
					$job->setAttempts(0);
					$job->setMessage(null);
					$job->setPriority($priority);
					$this->touch($job);
					$n++;
				}
				continue;
			}
			$job = new Job();
			$job->setUserId($uid);
			$job->setFileId($f->getId());
			$job->setPath($rel);
			$job->setStatus('queued');
			$job->setProgress(0);
			$job->setPriority($priority);
			$job->setAttempts(0);
			$job->setSizeBefore((int)$f->getSize());
			$job->setSizeAfter(0);
			$job->setSourceMtime($f->getMTime());
			$job->setUpdated(time());
			$this->jobs->insert($job);
			$n++;
		}
		return $n;
	}

	public function enqueuePath(string $uid, string $path, int $priority): int {
		return $this->enqueueNode($uid, $this->home($uid)->get($path), $priority);
	}

	/** Looks for new videos in the watched folders and forgets failed videos that are gone */
	public function scanWatched(): int {
		$n = 0;
		$s = $this->settings();
		foreach (self::watchList($s['watch']) as [$uid, $path]) {
			try {
				$n += $this->enqueueNode($uid, $this->home($uid)->get($path), 0, $s['minSizeMb'] * 1_000_000, max(600, $s['waitHours'] * 3600), false);
			} catch (\Throwable) {
				continue; // folder or user is gone
			}
		}
		foreach ($this->jobs->byStatus(['failed'], 1000) as $job) {
			try {
				if ($this->source($job, $this->home($job->getUserId())) === null) {
					$this->jobs->delete($job);
				}
			} catch (\Throwable) {
				continue;
			}
		}
		return $n;
	}

	/** One message when a batch is through, to the administrator who asked for it */
	private function notifyFinished(): void {
		$a = Application::APP_ID;
		$n = $this->config->getValueInt($a, 'batch_count', 0);
		$failed = $this->config->getValueInt($a, 'batch_failed', 0);
		if ($n + $failed === 0) {
			return;
		}
		$saved = $this->config->getValueInt($a, 'batch_saved', 0);
		foreach (['batch_count', 'batch_failed', 'batch_saved'] as $k) {
			$this->config->setValueInt($a, $k, 0);
		}
		$uid = $this->config->getValueString($a, 'notify_user', '');
		if ($uid === '') {
			return;
		}
		$m = $this->notifications->createNotification();
		$m->setApp($a)->setUser($uid)->setDateTime(new \DateTime())->setObject('queue', (string)time())
			->setSubject('finished', ['count' => $n, 'failed' => $failed, 'saved' => $saved]);
		$this->notifications->notify($m);
	}

	private function batch(string $key, int $by): void {
		$this->config->setValueInt(Application::APP_ID, $key, $this->config->getValueInt(Application::APP_ID, $key, 0) + $by);
	}

	private function touch(Job $job): void {
		$job->setUpdated(time());
		$this->jobs->update($job);
	}

	private function finish(Job $job, string $status, ?string $message = null): void {
		$job->setStatus($status);
		$job->setMessage($message);
		$this->touch($job);
	}

	private function source(Job $job, Folder $home): ?File {
		$f = $home->getFirstNodeById($job->getFileId());
		return $f instanceof File ? $f : null;
	}

	/** After a restart nothing can be running any more */
	public function recover(): int {
		$list = $this->jobs->byStatus(['running'], 1000);
		foreach ($list as $job) {
			$job->setProgress(0);
			// A file that brings the worker down every time must not block the queue
			$bad = $job->getAttempts() >= self::MAX_ATTEMPTS;
			$this->finish($job, $bad ? 'failed' : 'queued', $bad ? 'The worker stopped three times on this file' : null);
		}
		return count($list);
	}

	public function claim(): ?array {
		$s = $this->settings();
		$this->seen();
		if ($s['paused']) {
			return null;
		}
		if ($this->config->getValueBool(Application::APP_ID, 'scan_now', false)) {
			$this->config->setValueBool(Application::APP_ID, 'scan_now', false);
			$this->scanWatched();
		}
		$may = $this->mayStart($s);
		$queued = $this->jobs->byStatus(['queued'], 500);
		if ($queued === []) {
			$this->notifyFinished();
		}
		foreach ($queued as $job) {
			if (!$may && $job->getPriority() < 100) {
				return null; // "Do first" also works outside the hours
			}
			try {
				$home = $this->home($job->getUserId());
				$f = $this->source($job, $home);
				if ($f === null) {
					$this->finish($job, 'skipped', 'File no longer exists');
					continue;
				}
				$rel = $this->rel($home, $f);
				$out = self::outPath($rel, $this->hasTwin($f));
				$job->setPath($rel);
				$job->setOutPath($out);
				$job->setSizeBefore((int)$f->getSize());
				$job->setSourceMtime($f->getMTime());
				if ($home->nodeExists($out)) {
					$job->setSizeAfter((int)$home->get($out)->getSize());
					$job->setProgress(100);
					$job->setFinished(time());
					$this->finish($job, 'done');
					continue;
				}
				$local = $f->getStorage()->isLocal() ? $f->getStorage()->getLocalFile($f->getInternalPath()) : false;
				if (!is_string($local) || $f->isEncrypted()) {
					$this->finish($job, 'skipped', 'External or encrypted storage is not supported');
					continue;
				}
				$job->setAttempts($job->getAttempts() + 1);
				$job->setProgress(0);
				$job->setStarted(time());
				$this->finish($job, 'running');
				return ['id' => $job->getId(), 'file' => $local, 'quality' => $s['quality'], 'minSaving' => $s['minSaving']];
			} catch (\Throwable $e) {
				$this->finish($job, 'failed', $e->getMessage());
			}
		}
		return null;
	}

	/** @return bool false when the worker has to stop this job */
	public function progress(int $id, int $percent): bool {
		$this->seen();
		$job = $this->jobs->get($id);
		if ($job->getStatus() !== 'running') {
			return false;
		}
		if ($this->settings()['paused']) {
			$job->setAttempts(max(0, $job->getAttempts() - 1));
			$job->setProgress(0);
			$this->finish($job, 'queued');
			return false;
		}
		$job->setProgress(max(0, min(99, $percent)));
		$this->touch($job);
		return true;
	}

	public function fail(int $id, string $message, bool $final): void {
		$job = $this->jobs->get($id);
		if ($job->getStatus() !== 'running') {
			return;
		}
		$again = !$final && $job->getAttempts() < self::MAX_ATTEMPTS;
		$this->finish($job, $again ? 'queued' : 'failed', $message);
		if (!$again) {
			$this->batch('batch_failed', 1);
		}
	}

	public function skip(int $id, string $message): void {
		$job = $this->jobs->get($id);
		if ($job->getStatus() === 'running') {
			$this->finish($job, 'skipped', $message);
		}
	}

	private function folder(Folder $home, string $path): Folder {
		$cur = $home;
		foreach (array_filter(explode('/', $path), static fn ($p) => $p !== '') as $p) {
			$next = $cur->nodeExists($p) ? $cur->get($p) : $cur->newFolder($p);
			if (!$next instanceof Folder) {
				throw new \RuntimeException($path . ' is not a folder');
			}
			$cur = $next;
		}
		return $cur;
	}

	/** Takes over the checked result: $tmp is a file on the same disk */
	public function complete(int $id, string $tmp, ?string $sound = null, string $codecs = ''): void {
		$job = $this->jobs->get($id);
		if ($job->getStatus() !== 'running') {
			throw new \RuntimeException('Job is not running');
		}
		$home = $this->home($job->getUserId());
		$f = $this->source($job, $home);
		clearstatcache();
		if ($f === null || (int)$f->getSize() !== $job->getSizeBefore() || $f->getMTime() !== $job->getSourceMtime()) {
			$this->finish($job, 'queued', 'The original changed while it was being encoded');
			throw new \RuntimeException('The original changed');
		}
		$out = (string)$job->getOutPath();
		$dir = $this->folder($home, dirname($out));
		$storage = $dir->getStorage();
		$dirLocal = $storage->getLocalFile($dir->getInternalPath());
		if (!is_string($dirLocal)) {
			throw new \RuntimeException('Target folder is not local');
		}
		$size = (int)filesize($tmp);
		$target = rtrim($dirLocal, '/') . '/' . basename($out);
		if ($size < 1 || file_exists($target) || !rename($tmp, $target)) {
			throw new \RuntimeException('Could not move the result to ' . $out);
		}
		$storage->getUpdater()->update(ltrim($dir->getInternalPath() . '/' . basename($out), '/'));
		$job->setSizeAfter($size);
		$job->setProgress(100);
		$job->setSound(in_array($sound, self::SOUND, true) ? $sound : null);
		$job->setCodecs(mb_substr($codecs, 0, 64));
		$job->setFinished(time());
		$job->setSeconds($job->getStarted() > 0 ? max(1, time() - $job->getStarted()) : 0);
		$this->finish($job, 'done');
		$this->batch('batch_count', 1);
		$this->batch('batch_saved', $job->getSizeBefore() - $size);
	}

	/** The compressed file of a finished job, only while it is still exactly what the worker made */
	private function result(Job $job): ?File {
		$home = $this->home($job->getUserId());
		$out = (string)$job->getOutPath();
		$f = $out !== '' && $home->nodeExists($out) ? $home->get($out) : null;
		return $f instanceof File && (int)$f->getSize() === $job->getSizeAfter() ? $f : null;
	}

	/** Next finished file whose sound has to be checked, or (repair) needs a track for web browsers */
	public function nextForSound(bool $repair): ?array {
		$s = $this->settings();
		$this->seen();
		if ($s['paused'] || ($repair && !$s['browserSound'])) {
			return null;
		}
		foreach ($this->jobs->bySound($repair ? ['browser'] : null, 100) as $job) {
			try {
				$f = $this->result($job);
				$local = $f?->getStorage()->isLocal() ? $f->getStorage()->getLocalFile($f->getInternalPath()) : null;
			} catch (\Throwable) {
				$local = null;
			}
			if (is_string($local)) {
				return ['id' => $job->getId(), 'file' => $local];
			}
			$this->saveSound($job->getId(), 'gone', (string)$job->getCodecs());
		}
		return null;
	}

	public function saveSound(int $id, string $sound, string $codecs): void {
		if (!in_array($sound, self::SOUND, true)) {
			throw new \InvalidArgumentException('Unknown sound result');
		}
		$job = $this->jobs->get($id);
		$job->setSound($sound);
		$job->setCodecs(mb_substr($codecs, 0, 64));
		$this->jobs->update($job);
	}

	/** Swaps the compressed file for the same file with one more sound track. Never touches an original. */
	public function repaired(int $id, string $tmp, string $codecs): void {
		$job = $this->jobs->get($id);
		clearstatcache();
		$f = in_array($job->getStatus(), ['done', 'replaced'], true) && $job->getSound() === 'browser' ? $this->result($job) : null;
		$local = $f?->getStorage()->getLocalFile($f->getInternalPath());
		$size = (int)filesize($tmp);
		if ($f === null || !is_string($local) || $size <= $job->getSizeAfter()) {
			throw new \RuntimeException('The compressed file changed');
		}
		if (!rename($tmp, $local)) {
			throw new \RuntimeException('Could not swap the file');
		}
		$f->getStorage()->getUpdater()->update($f->getInternalPath());
		$job->setSizeAfter($size);
		$job->setSound('added');
		$job->setCodecs(mb_substr($codecs, 0, 64));
		$this->jobs->update($job);
	}

	/** Replaces originals of finished jobs. The original goes to the trash bin, never away for good. */
	public function applyReplace(int $limit = 20): int {
		if (!$this->settings()['replace']) {
			return 0;
		}
		$n = 0;
		foreach ($this->jobs->byStatus(['done'], $limit) as $job) {
			try {
				$home = $this->home($job->getUserId());
				$f = $this->source($job, $home);
				$out = (string)$job->getOutPath();
				if ($f === null || !$home->nodeExists($out)) {
					$this->finish($job, 'skipped', $f === null ? 'Original no longer exists' : 'AV1 file no longer exists');
					continue;
				}
				$new = $home->get($out);
				if ((int)$f->getSize() !== $job->getSizeBefore() || $f->getMTime() !== $job->getSourceMtime()
					|| (int)$new->getSize() !== $job->getSizeAfter()) {
					$this->finish($job, 'skipped', 'Not replaced: a file changed after encoding');
					continue;
				}
				if (!$f->isDeletable() || !\OCP\Server::get(\OCP\App\IAppManager::class)->isEnabledForUser('files_trashbin')) {
					$this->finish($job, 'failed', 'Not replaced: the original cannot go to the trash bin');
					continue;
				}
				$dir = $f->getParent();
				$base = pathinfo($f->getName(), PATHINFO_FILENAME);
				$side = $dir->getNonExistingName($base . '.AV1.mkv');
				$final = $base . '.mkv';
				if ($f->getName() !== $final && $dir->nodeExists($final)) {
					$final = $side;
				}
				// New file first next to the original, then original to trash, then the final name
				$new = $new->move($dir->getPath() . '/' . $side);
				if ((int)$new->getSize() !== $job->getSizeAfter()) {
					throw new \RuntimeException('Size changed while moving');
				}
				$f->delete();
				if ($final !== $side) {
					$new = $new->move($dir->getPath() . '/' . $final);
				}
				$job->setOutPath($this->rel($home, $new));
				$this->finish($job, 'replaced');
				$n++;
			} catch (\Throwable $e) {
				$this->finish($job, 'failed', 'Not replaced: ' . $e->getMessage());
			}
		}
		return $n;
	}

	public function jobAction(int $id, string $action): void {
		$job = $this->jobs->get($id);
		if ($action === 'cancel' && in_array($job->getStatus(), ['queued', 'running'], true)) {
			$this->finish($job, 'cancelled');
		} elseif ($action === 'first' && $job->getStatus() === 'queued') {
			$job->setPriority(100);
			$this->touch($job);
		} elseif ($action === 'retry' && in_array($job->getStatus(), ['failed', 'cancelled', 'skipped'], true)) {
			$job->setAttempts(0);
			$job->setProgress(0);
			$this->finish($job, 'queued');
		}
	}

	private function folders(array $s): array {
		return array_map(fn (array $w) => ['user' => $w[0], 'path' => $w[1], 'totals' => $this->jobs->folderTotals($w[0], $w[1])], self::watchList($s['watch']));
	}

	/** Savings per day in the time zone of the settings, oldest first, days without videos included */
	public function stats(int $days = 30): array {
		$zone = new \DateTimeZone($this->settings()['timeZone']);
		$first = (new \DateTime('today', $zone))->modify('-' . ($days - 1) . ' days');
		$list = [];
		for ($d = clone $first, $i = 0; $i < $days; $i++, $d->modify('+1 day')) {
			$list[$d->format('Y-m-d')] = ['day' => $d->format('Y-m-d'), 'count' => 0, 'saved' => 0];
		}
		foreach ($this->jobs->finishedSince($first->getTimestamp()) as $x) {
			$k = (new \DateTime('@' . $x['finished']))->setTimezone($zone)->format('Y-m-d');
			if (isset($list[$k])) {
				$list[$k]['count']++;
				$list[$k]['saved'] += $x['before'] - $x['after'];
			}
		}
		return ['days' => array_values($list), 'speed' => $this->jobs->speed(), 'best' => $this->jobs->best(5)];
	}

	public function state(): array {
		$s = $this->settings();
		return ['settings' => $s, 'mayStart' => $this->mayStart($s), 'folders' => $this->folders($s), 'worker' => $this->worker(), 'totals' => $this->jobs->totals(),
			'running' => $this->jobs->byStatus(['running'], 5), 'queued' => $this->jobs->byStatus(['queued'], 15),
			'problems' => $this->jobs->byStatus(['failed'], 30, true),
			'sound' => $this->jobs->soundTotals(),
			'soundList' => $this->jobs->bySound(['silent', 'broken', 'addfail', 'none', 'browser'], 500),
			'recent' => $this->jobs->byStatus(['done', 'replaced', 'skipped', 'cancelled'], 15, true)];
	}
}
