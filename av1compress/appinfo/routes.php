<?php

/**
 * SPDX-FileCopyrightText: 2026 LinArt Labs, Vladimir Linartas <vladimir@linart.club>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
return ['routes' => [
	['name' => 'job#enqueue', 'url' => '/api/enqueue', 'verb' => 'POST'],
	['name' => 'admin#state', 'url' => '/api/state', 'verb' => 'GET'],
	['name' => 'admin#save', 'url' => '/api/settings', 'verb' => 'POST'],
	['name' => 'admin#stats', 'url' => '/api/stats', 'verb' => 'GET'],
	['name' => 'admin#scan', 'url' => '/api/scan', 'verb' => 'POST'],
	['name' => 'admin#folders', 'url' => '/api/folders', 'verb' => 'GET'],
	['name' => 'admin#folder', 'url' => '/api/folder', 'verb' => 'GET'],
	['name' => 'admin#job', 'url' => '/api/job/{id}/{action}', 'verb' => 'POST'],
]];
