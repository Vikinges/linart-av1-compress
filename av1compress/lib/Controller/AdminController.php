<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LinArt Labs, Vladimir Linartas <vladimir@linart.club>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Av1Compress\Controller;

use OCA\Av1Compress\AppInfo\Application;
use OCA\Av1Compress\Service\JobService;
use OCP\App\IAppManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IRequest;

/** Without NoAdminRequired every method here is for administrators only */
class AdminController extends Controller {
	public function __construct(
		IRequest $request,
		private JobService $jobs,
		private IRootFolder $root,
		private IAppManager $apps,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	public function state(): JSONResponse {
		return new JSONResponse($this->jobs->state() + ['me' => $this->userId, 'version' => $this->apps->getAppVersion(Application::APP_ID)]);
	}

	public function stats(): JSONResponse {
		return new JSONResponse($this->jobs->stats());
	}

	public function save(array $settings = []): JSONResponse {
		$this->jobs->saveSettings($settings, (string)$this->userId);
		return $this->state();
	}

	public function job(int $id, string $action): JSONResponse {
		$this->jobs->jobAction($id, $action);
		return $this->state();
	}

	public function scan(): JSONResponse {
		$this->jobs->requestScan();
		return new JSONResponse([]);
	}

	/** Folders to choose from: only the administrator's own, never those of other people */
	public function folders(string $path = '/'): JSONResponse {
		try {
			$dir = $this->root->getUserFolder((string)$this->userId)->get($path);
		} catch (NotFoundException) {
			return new JSONResponse([], Http::STATUS_NOT_FOUND);
		}
		if (!$dir instanceof Folder) {
			return new JSONResponse([], Http::STATUS_BAD_REQUEST);
		}
		$out = [];
		foreach ($dir->getDirectoryListing() as $n) {
			if ($n instanceof Folder && $n->getOwner()?->getUID() === $this->userId) {
				$out[] = ['name' => $n->getName(), 'size' => (int)$n->getSize()];
			}
		}
		usort($out, static fn (array $a, array $b) => strnatcasecmp($a['name'], $b['name']));
		return new JSONResponse(['folders' => $out]);
	}

	/** How much there is to do in a folder */
	public function folder(string $path): JSONResponse {
		try {
			$dir = $this->root->getUserFolder((string)$this->userId)->get($path);
		} catch (NotFoundException) {
			return new JSONResponse([], Http::STATUS_NOT_FOUND);
		}
		$n = $size = 0;
		foreach ($dir instanceof Folder ? $dir->searchByMime('video') : [] as $f) {
			if (!str_ends_with($f->getName(), '.AV1.mkv')) {
				$n++;
				$size += (int)$f->getSize();
			}
		}
		return new JSONResponse(['videos' => $n, 'size' => $size]);
	}
}
