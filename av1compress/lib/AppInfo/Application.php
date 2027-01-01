<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LinArt Labs, Vladimir Linartas <vladimir@linart.club>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Av1Compress\AppInfo;

use OCA\Av1Compress\Listener\LoadScripts;
use OCA\Av1Compress\Notification\Notifier;
use OCA\Files\Event\LoadAdditionalScriptsEvent;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

class Application extends App implements IBootstrap {
	public const APP_ID = 'av1compress';
	public function __construct() { parent::__construct(self::APP_ID); }
	public function register(IRegistrationContext $context): void {
		$context->registerEventListener(LoadAdditionalScriptsEvent::class, LoadScripts::class);
		$context->registerNotifierService(Notifier::class);
	}
	public function boot(IBootContext $context): void {}
}
