<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LinArt Labs, Vladimir Linartas <vladimir@linart.club>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Av1Compress\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @extends QBMapper<Job> */
class JobMapper extends QBMapper {
	public function __construct(IDBConnection $db) { parent::__construct($db, 'av1c_jobs', Job::class); }

	public function get(int $id): Job {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from($this->getTableName())->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($q);
	}

	public function byFile(int $fileId): ?Job {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from($this->getTableName())->where($q->expr()->eq('file_id', $q->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		try {
			return $this->findEntity($q);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/** @return Job[] */
	public function byStatus(array $status, int $limit, bool $newestFirst = false): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from($this->getTableName())
			->where($q->expr()->in('status', $q->createNamedParameter($status, IQueryBuilder::PARAM_STR_ARRAY)))
			->setMaxResults($limit);
		if ($newestFirst) {
			$q->orderBy('updated', 'DESC');
		} else {
			$q->orderBy('priority', 'DESC')->addOrderBy('id', 'ASC');
		}
		return $this->findEntities($q);
	}

	/** Finished jobs by the result of the sound check; null = not checked yet @return Job[] */
	public function bySound(?array $sound, int $limit): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from($this->getTableName())
			->where($q->expr()->in('status', $q->createNamedParameter(['done', 'replaced'], IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($sound === null ? $q->expr()->isNull('sound')
				: $q->expr()->in('sound', $q->createNamedParameter($sound, IQueryBuilder::PARAM_STR_ARRAY)))
			->orderBy('id', 'ASC')->setMaxResults($limit);
		return $this->findEntities($q);
	}

	/** @return array<string, int> */
	public function soundTotals(): array {
		$q = $this->db->getQueryBuilder();
		$q->select('sound')->selectAlias($q->func()->count('*'), 'n')->from($this->getTableName())
			->where($q->expr()->in('status', $q->createNamedParameter(['done', 'replaced'], IQueryBuilder::PARAM_STR_ARRAY)))
			->groupBy('sound');
		$r = $q->executeQuery();
		$out = [];
		foreach ($r->fetchAll() as $row) {
			$out[$row['sound'] ?? 'unchecked'] = (int)$row['n'];
		}
		$r->closeCursor();
		return $out;
	}

	public function totals(): array {
		$q = $this->db->getQueryBuilder();
		$q->select('status')->selectAlias($q->func()->count('*'), 'n')->selectAlias($q->func()->sum('size_before'), 'b')
			->selectAlias($q->func()->sum('size_after'), 'a')->from($this->getTableName())->groupBy('status');
		$r = $q->executeQuery();
		$out = [];
		foreach ($r->fetchAll() as $row) {
			$out[$row['status']] = ['count' => (int)$row['n'], 'before' => (int)$row['b'], 'after' => (int)$row['a']];
		}
		$r->closeCursor();
		return $out;
	}
}
