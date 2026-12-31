<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LinArt Labs, Vladimir Linartas <vladimir@linart.club>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Av1Compress\Settings;

use OCP\IURLGenerator;
use OCP\Settings\IIconSection;

class Section implements IIconSection {
	public function __construct(private IURLGenerator $url) {}
	public function getID(): string { return 'av1compress'; }
	public function getName(): string { return 'AV1 Compress'; }
	public function getPriority(): int { return 80; }
	public function getIcon(): string { return $this->url->imagePath('av1compress', 'app-dark.svg'); }
}
