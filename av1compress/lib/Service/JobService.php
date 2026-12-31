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
		];
	}

	public function saveSettings(bool $replace, bool $paused, int $quality, int $minSaving, string $watch, bool $browserSound = false): void {
		$a = Application::APP_ID;
		if ($browserSound && !$this->settings()['browserSound']) {
			foreach ($this->jobs->bySound(['addfail'], 10000) as $job) { // switching it on again is the retry
				$job->setSound('browser');
				$this->jobs->update($job);
			}
		}
		$this->config->setValueBool($a, 'browser_sound', $browserSound);
		$this->config->setValueBool($a, 'replace', $replace);
		$this->config->setValueBool($a, 'paused', $paused);
		$this->config->setValueInt($a, 'quality', max(18, min(40, $quality)));
		$this->config->setValueInt($a, 'min_saving', max(0, min(90, $minSaving)));
		$this->config->setValueString($a, 'watch', trim($watch));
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

	/** Watched folders, one "user:/path" per line */
	public function scanWatched(): int {
		$n = 0;
		foreach (preg_split('/\R/', $this->settings()['watch']) ?: [] as $line) {
			if (!str_contains($line, ':')) {
				continue;
			}
			[$uid, $path] = array_map('trim', explode(':', $line, 2));
			try {
				$n += $this->enqueueNode($uid, $this->home($uid)->get($path), 0, 50_000_000, 600, false);
			} catch (\Throwable) {
				continue; // folder or user is gone
			}
		}
		return $n;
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
		foreach ($this->jobs->byStatus(['queued'], 500) as $job) {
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
		$this->finish($job, 'done');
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

	public function state(): array {
		return ['settings' => $this->settings(), 'worker' => $this->worker(), 'totals' => $this->jobs->totals(),
			'running' => $this->jobs->byStatus(['running'], 5), 'queued' => $this->jobs->byStatus(['queued'], 15),
			'problems' => $this->jobs->byStatus(['failed'], 30, true),
			'sound' => $this->jobs->soundTotals(),
			'soundList' => $this->jobs->bySound(['silent', 'broken', 'addfail', 'none', 'browser'], 500),
			'recent' => $this->jobs->byStatus(['done', 'replaced', 'skipped', 'cancelled'], 15, true)];
	}
}
