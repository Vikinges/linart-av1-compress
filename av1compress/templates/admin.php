<?php
/**
 * SPDX-FileCopyrightText: 2026 LinArt Labs, Vladimir Linartas <vladimir@linart.club>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
?>
<?php /** @var \OCP\IL10N $l */ ?>
<div id="av1c" class="section">
	<h2>LinArt AV1 Compress</h2>
	<p id="av1c-worker" class="av1c-badge"></p>
	<p id="av1c-help" hidden><?php p($l->t('The app needs a worker on a machine with a graphics card.')); ?>
		<a href="https://github.com/Vikinges/linart-av1-compress#installation" target="_blank" rel="noreferrer noopener"><?php p($l->t('How to set it up')); ?> ↗</a></p>
	<form id="av1c-form">
		<p><input type="checkbox" class="checkbox" id="av1c-replace"><label for="av1c-replace"><b><?php p($l->t('Replace the original with the AV1 file')); ?></b></label>
			<br><em><?php p($l->t('The original moves to the Nextcloud trash bin. This also applies to files that are already compressed. When off, results go to a separate folder ending in _AV1.')); ?></em></p>
		<p><input type="checkbox" class="checkbox" id="av1c-sound"><label for="av1c-sound"><b><?php p($l->t('Add sound for web browsers')); ?></b></label>
			<br><em><?php p($l->t('Browsers cannot play AC3, E-AC3 and DTS: the video runs without sound. This adds a second track in AAC stereo, about 70 MB per hour. The original sound stays and remains the first choice on a TV. This also applies to files that are already compressed.')); ?></em></p>
		<p><input type="checkbox" class="checkbox" id="av1c-paused"><label for="av1c-paused"><?php p($l->t('Pause')); ?></label></p>
		<p><label for="av1c-quality"><?php p($l->t('Quality')); ?></label>
			<select id="av1c-quality">
				<option value="24"><?php p($l->t('High (recommended)')); ?></option>
				<option value="28"><?php p($l->t('Medium, smaller files')); ?></option>
				<option value="32"><?php p($l->t('Low, smallest files')); ?></option>
			</select></p>
		<p><label for="av1c-min"><?php p($l->t('Keep the original if it saves less than (percent)')); ?></label> <input type="number" id="av1c-min" min="0" max="90"></p>
		<p><label for="av1c-watch"><?php p($l->t('Compress new videos in these folders automatically, one per line as user:/folder')); ?></label><br>
			<textarea id="av1c-watch" rows="3" cols="50" placeholder="anna:/Videos"></textarea></p>
		<button type="submit" class="primary"><?php p($l->t('Save')); ?></button> <span id="av1c-saved" hidden><?php p($l->t('Saved')); ?></span>
	</form>
	<p id="av1c-totals"></p>
	<div id="av1c-soundbox"></div>
	<div id="av1c-lists"></div>
</div>
