<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LinArt Labs, Vladimir Linartas <vladimir@linart.club>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
require __DIR__ . '/../av1compress/lib/Service/JobService.php';

use OCA\Av1Compress\Service\JobService;

$cases = [
	[['/films/a/b.mkv'], '/films_AV1/a/b.AV1.mkv'],
	[['/clip.mp4'], '/AV1/clip.AV1.mkv'],
	[['/films/x.avi', true], '/films_AV1/x.avi.AV1.mkv'],
	[['/films/no.dots.here.mov'], '/films_AV1/no.dots.here.AV1.mkv'],
];
foreach ($cases as [$in, $want]) {
	$got = JobService::outPath(...$in);
	if ($got !== $want) {
		fwrite(STDERR, "$in[0]: $got, expected $want\n");
		exit(1);
	}
}
echo count($cases), " paths ok\n";

$hours = [[0, 0, 13, true], [22, 6, 23, true], [22, 6, 5, true], [22, 6, 6, false], [22, 6, 12, false], [8, 17, 8, true], [8, 17, 17, false]];
foreach ($hours as [$from, $to, $hour, $want]) {
	if (JobService::inWindow($from, $to, $hour) !== $want) {
		fwrite(STDERR, "Hours $from-$to at $hour: expected " . var_export($want, true) . "\n");
		exit(1);
	}
}
$list = JobService::watchList("anna:/Videos/\nno colon\n ben : Films \nanna:/Videos");
if ($list !== [['anna', '/Videos'], ['ben', '/Films']]) {
	fwrite(STDERR, 'Watch list: ' . json_encode($list) . "\n");
	exit(1);
}
echo count($hours), " hours and the watch list ok\n";
