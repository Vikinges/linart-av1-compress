<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LinArt Labs, Vladimir Linartas <vladimir@linart.club>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Av1Compress\Db;

use OCP\AppFramework\Db\Entity;

/**
 * queued -> running -> done -> replaced; or skipped / failed / cancelled
 * @method string getUserId() @method void setUserId(string $v)
 * @method int getFileId() @method void setFileId(int $v)
 * @method ?string getPath() @method void setPath(?string $v)
 * @method ?string getOutPath() @method void setOutPath(?string $v)
 * @method string getStatus() @method void setStatus(string $v)
 * @method int getProgress() @method void setProgress(int $v)
 * @method int getPriority() @method void setPriority(int $v)
 * @method int getAttempts() @method void setAttempts(int $v)
 * @method int getSizeBefore() @method void setSizeBefore(int $v)
 * @method int getSizeAfter() @method void setSizeAfter(int $v)
 * @method int getSourceMtime() @method void setSourceMtime(int $v)
 * @method ?string getMessage() @method void setMessage(?string $v)
 * @method ?string getSound() @method void setSound(?string $v)  null = not checked yet, see JobService::SOUND
 * @method ?string getCodecs() @method void setCodecs(?string $v)
 * @method int getStarted() @method void setStarted(int $v)
 * @method int getFinished() @method void setFinished(int $v)
 * @method int getSeconds() @method void setSeconds(int $v)
 * @method int getUpdated() @method void setUpdated(int $v)
 */
class Job extends Entity implements \JsonSerializable {
	protected $userId;
	protected $fileId;
	protected $path;
	protected $outPath;
	protected $status;
	protected $progress;
	protected $priority;
	protected $attempts;
	protected $sizeBefore;
	protected $sizeAfter;
	protected $sourceMtime;
	protected $message;
	protected $sound;
	protected $codecs;
	protected $started;
	protected $finished;
	protected $seconds;
	protected $updated;

	public function __construct() {
		foreach (['fileId', 'progress', 'priority', 'attempts', 'sizeBefore', 'sizeAfter', 'sourceMtime', 'started', 'finished', 'seconds', 'updated'] as $f) {
			$this->addType($f, 'integer');
		}
	}

	public function jsonSerialize(): array {
		return ['id' => $this->getId(), 'user' => $this->getUserId(), 'path' => $this->getPath(), 'out' => $this->getOutPath(),
			'status' => $this->getStatus(), 'progress' => $this->getProgress(), 'before' => $this->getSizeBefore(),
			'after' => $this->getSizeAfter(), 'message' => $this->getMessage(), 'sound' => $this->getSound(), 'codecs' => $this->getCodecs(), 'updated' => $this->getUpdated()];
	}
}
