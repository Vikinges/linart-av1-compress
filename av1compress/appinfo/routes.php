<?php

/**
 * SPDX-FileCopyrightText: 2026 LinArt Labs, Vladimir Linartas <vladimir@linart.club>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
return ['routes' => [
	['name' => 'job#enqueue', 'url' => '/api/enqueue', 'verb' => 'POST'],
	['name' => 'admin#state', 'url' => '/api/state', 'verb' => 'GET'],
	['name' => 'admin#save', 'url' => '/api/settings', 'verb' => 'POST'],
	['name' => 'admin#job', 'url' => '/api/job/{id}/{action}', 'verb' => 'POST'],
]];
