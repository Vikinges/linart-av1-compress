<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LinArt Labs, Vladimir Linartas <vladimir@linart.club>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Av1Compress\Notification;

use OCA\Av1Compress\AppInfo\Application;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;
use OCP\Util;

class Notifier implements INotifier {
	public function __construct(private IFactory $l10n, private IURLGenerator $url) {}

	public function getID(): string { return Application::APP_ID; }
	public function getName(): string { return 'LinArt AV1 Compress'; }

	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID || $notification->getSubject() !== 'finished') {
			throw new UnknownNotificationException();
		}
		$l = $this->l10n->get(Application::APP_ID, $languageCode);
		$p = $notification->getSubjectParameters();
		$text = $l->t('Videos compressed: %1$s, saved: %2$s', [(string)$p['count'], (string)Util::humanFileSize(max(0, (int)$p['saved']))]);
		if ($p['failed'] > 0) {
			$text .= '. ' . $l->t('Failed: %s', [(string)$p['failed']]);
		}
		return $notification->setParsedSubject($l->t('AV1: all videos are done'))->setParsedMessage($text)
			->setLink($this->url->linkToRouteAbsolute('settings.AdminSettings.index', ['section' => Application::APP_ID]))
			->setIcon($this->url->getAbsoluteURL($this->url->imagePath(Application::APP_ID, 'app-dark.svg')));
	}
}
