<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LinArt Labs, Vladimir Linartas <vladimir@linart.club>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Av1Compress\Command;

use OCA\Av1Compress\Service\JobService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Enqueue extends Command {
	public function __construct(private JobService $jobs) { parent::__construct(); }
	protected function configure(): void {
		$this->setName('av1compress:enqueue')->setDescription('Queue a video or a folder')
			->addArgument('user', InputArgument::REQUIRED)->addArgument('path', InputArgument::REQUIRED);
	}
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$output->writeln('Added: ' . $this->jobs->enqueuePath($input->getArgument('user'), $input->getArgument('path'), 10));
		return 0;
	}
}
