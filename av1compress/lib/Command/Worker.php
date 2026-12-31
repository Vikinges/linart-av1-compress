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
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** The interface for the encoding worker. Prints one JSON object. */
class Worker extends Command {
	public function __construct(private JobService $jobs) { parent::__construct(); }

	protected function configure(): void {
		$this->setName('av1compress:worker')->setDescription('Interface for the encoding worker')
			->addArgument('action', InputArgument::REQUIRED, 'hello|scan|claim|progress|complete|skip|fail|replace|status')
			->addOption('id', null, InputOption::VALUE_REQUIRED)->addOption('percent', null, InputOption::VALUE_REQUIRED)
			->addOption('tmp', null, InputOption::VALUE_REQUIRED)->addOption('message', null, InputOption::VALUE_REQUIRED)
			->addOption('ok', null, InputOption::VALUE_NONE)->addOption('final', null, InputOption::VALUE_NONE);
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$id = (int)$input->getOption('id');
		$msg = (string)$input->getOption('message');
		$r = ['ok' => true];
		try {
			switch ($input->getArgument('action')) {
				case 'hello':
					$this->jobs->hello($msg, (bool)$input->getOption('ok'));
					$r['recovered'] = $this->jobs->recover();
					break;
				case 'scan': $r['added'] = $this->jobs->scanWatched(); break;
				case 'claim': $r['job'] = $this->jobs->claim(); break;
				case 'progress': $r['continue'] = $this->jobs->progress($id, (int)$input->getOption('percent')); break;
				case 'complete': $this->jobs->complete($id, (string)$input->getOption('tmp')); break;
				case 'skip': $this->jobs->skip($id, $msg); break;
				case 'fail': $this->jobs->fail($id, $msg, (bool)$input->getOption('final')); break;
				case 'replace': $r['replaced'] = $this->jobs->applyReplace(); break;
				case 'status': $r['totals'] = $this->jobs->state()['totals']; break;
				default: throw new \InvalidArgumentException('Unknown action');
			}
		} catch (\Throwable $e) {
			$r = ['ok' => false, 'error' => $e->getMessage()];
		}
		$output->writeln((string)json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
		return $r['ok'] ? 0 : 1;
	}
}
