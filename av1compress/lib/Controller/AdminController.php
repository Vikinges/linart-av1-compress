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
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/** Without NoAdminRequired every method here is for administrators only */
class AdminController extends Controller {
	public function __construct(IRequest $request, private JobService $jobs) {
		parent::__construct(Application::APP_ID, $request);
	}
	public function state(): JSONResponse {
		return new JSONResponse($this->jobs->state());
	}
	public function save(bool $replace = false, bool $paused = false, int $quality = 24, int $minSaving = 10, string $watch = '', bool $browserSound = false): JSONResponse {
		$this->jobs->saveSettings($replace, $paused, $quality, $minSaving, $watch, $browserSound);
		return new JSONResponse($this->jobs->state());
	}
	public function job(int $id, string $action): JSONResponse {
		$this->jobs->jobAction($id, $action);
		return new JSONResponse($this->jobs->state());
	}
}
