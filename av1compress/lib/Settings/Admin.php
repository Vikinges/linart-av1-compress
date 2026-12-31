<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LinArt Labs, Vladimir Linartas <vladimir@linart.club>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Av1Compress\Settings;

use OCP\AppFramework\Http\TemplateResponse;
use OCP\Settings\ISettings;
use OCP\Util;

class Admin implements ISettings {
	public function getForm(): TemplateResponse {
		Util::addScript('av1compress', 'admin');
		Util::addStyle('av1compress', 'admin');
		return new TemplateResponse('av1compress', 'admin');
	}
	public function getSection(): string { return 'av1compress'; }
	public function getPriority(): int { return 10; }
}
