<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LinArt Labs, Vladimir Linartas <vladimir@linart.club>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Av1Compress\Controller;

use OCA\Av1Compress\AppInfo\Application;
use OCA\Av1Compress\Service\JobService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Files\IRootFolder;
use OCP\IRequest;

class JobController extends Controller {
	public function __construct(IRequest $request, private JobService $jobs, private IRootFolder $root, private ?string $userId) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function enqueue(array $ids = []): JSONResponse {
		if ($this->userId === null) {
			return new JSONResponse([], 401);
		}
		$home = $this->root->getUserFolder($this->userId);
		$n = 0;
		foreach (array_slice($ids, 0, 500) as $id) {
			$node = $home->getFirstNodeById((int)$id);
			// Only the owner's own files: shared files are encoded by their owner
			if ($node !== null && $node->getOwner()?->getUID() === $this->userId) {
				$n += $this->jobs->enqueueNode($this->userId, $node, 10);
			}
		}
		return new JSONResponse(['added' => $n, 'worker' => $this->jobs->worker()]);
	}
}
