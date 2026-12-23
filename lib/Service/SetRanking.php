<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Florian Schneider
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Glimpse\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Ranks a set of files (a place, the favourites, a tag) by a text, a picture or date, in
 * Immich's database. Immich's API cannot search inside a set: paging through its hits until
 * enough of the set turned up takes many requests and never gets to the end for a small set.
 *
 * Optional like ImmichDb: null means "not possible here", and AssetSearch pages instead.
 * Says nothing about permissions; AssetSearch checks every hit.
 */
class SetRanking {
	private const LIMIT = 5000;
	private const TIMEOUT = '20s';
	/**
	 * Roles set up for sensitive pictures only may not read these columns. Without them tiny
	 * pictures are not left out, and there are no colours.
	 */
	private const FULL = "SELECT bool_and(has_column_privilege('asset', c, 'SELECT')) FROM unnest(ARRAY['visibility', 'width', 'height', 'thumbhash']) c";
	/** Seconds a search text's vector is kept, for the next pages and filters of that search */
	private const VECTOR_TTL = 900;

	private ICache $vectors;
	private ?bool $full = null;

	public function __construct(
		private ImmichDb $db,
		private SearchModel $model,
		private Config $config,
		private IDBConnection $nextcloud,
		ICacheFactory $caches,
		private LoggerInterface $logger,
	) {
		$this->vectors = $caches->createDistributed('glimpse_vectors');
	}

	/**
	 * @param array<int, true> $files file ids
	 * @param string $q text to rank by; empty with an empty $similar: newest first
	 * @param string $similar id of the asset to compare with, instead of a text
	 * @param string $type IMAGE, VIDEO or '' for both
	 * @param bool $colors with each asset's `thumbhash`; null if the database role may not read it
	 * @return ?list<array> assets as Immich's API returns them (the fields a search needs), best
	 *                      first; stills stand in for their video and can come more than once
	 */
	public function assets(array $files, string $q, string $similar, string $type, bool $colors = false): ?array {
		if (!$this->db->isEnabled() || ($q !== '' && !$this->model->isAvailable())) {
			return null;
		}
		try {
			$full = $this->full ??= (bool)$this->db->pdo()->query(self::FULL)->fetchColumn();
			if ($colors && !$full) {
				return null;
			}
			$paths = $this->immichPaths(array_keys($files));
			if ($paths === []) {
				return [];
			}
			$vector = $q !== '' ? $this->vector($q) : null;
			[$sql, $params] = self::query($paths, $vector, $similar, $type, $full);
			$stmt = $this->db->pdo(self::TIMEOUT)->prepare($sql);
			$stmt->execute($params);
			return array_map(self::asset(...), $stmt->fetchAll(\PDO::FETCH_ASSOC));
		} catch (\Throwable $e) {
			$this->logger->warning('Glimpse: cannot rank inside a set, paging through the search instead: ' . $e->getMessage(), ['app' => 'glimpse']);
			return null;
		}
	}

	/**
	 * @param list<string> $paths as Immich sees them
	 * @param ?string $vector pgvector literal
	 * @param bool $full all columns may be read, see FULL
	 * @return array{0: string, 1: list<string>}
	 */
	public static function query(array $paths, ?string $vector, string $similar, string $type, bool $full): array {
		$ranked = $vector !== null || $similar !== '';
		$params = [json_encode($paths, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)];
		$visible = $full ? ' AND a.visibility::text IN ' . ($ranked ? "('timeline', 'archive')" : "('timeline')") : '';
		$of = '';
		if (in_array($type, ['IMAGE', 'VIDEO'], true)) {
			$of = ' AND a.type = ?';
			$params[] = $type;
		}
		$set = 'SELECT a.id FROM asset a JOIN jsonb_array_elements_text(?::jsonb) AS p(path) ON a."originalPath" = p.path
			WHERE a."deletedAt" IS NULL' . $visible . $of;
		// Stills from videos (VideoScenes) have no file of their own: they belong to their video
		$stills = $ranked && $type !== 'IMAGE'
			? ' UNION ALL SELECT a.id FROM asset a JOIN f ON f.id::text = split_part(a."originalFileName", \'_\', 2)
				WHERE a."deletedAt" IS NULL AND a."originalFileName" LIKE \'glimpse-frame\\_%\''
			: '';
		$order = 'a."localDateTime" DESC, a.id';
		if ($ranked) {
			// "+ 0" keeps the approximate vector index out: these few are compared exactly
			$order = '(s.embedding <=> ' . ($vector !== null ? '?::vector' : '(SELECT embedding FROM smart_search WHERE "assetId" = ?::uuid)') . ') + 0, a.id';
			$params[] = $vector ?? $similar;
		}
		return ['WITH f AS MATERIALIZED (' . $set . '), h AS MATERIALIZED (SELECT id FROM f' . $stills . ')
			SELECT a.id, a.type, a."originalPath", a."originalFileName",' . ($full ? ' a.width, a.height, encode(a.thumbhash, \'base64\') AS thumbhash,' : '') . '
				to_char(a."localDateTime" AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.MS"Z"\') AS "localDateTime"
			FROM h JOIN asset a ON a.id = h.id' . ($ranked ? ' JOIN smart_search s ON s."assetId" = a.id' : '') . '
			ORDER BY ' . $order . ' LIMIT ' . self::LIMIT, $params];
	}

	/** Immich's API tells the kind of file; its database only the name. */
	private static function asset(array $row): array {
		$row['originalMimeType'] = str_ends_with(strtolower((string)$row['originalPath']), '.svg') ? 'image/svg+xml' : null;
		return $row;
	}

	private function vector(string $q): string {
		$key = hash('sha256', $this->model->name() . '|' . $q);
		$vector = $this->vectors->get($key);
		if (!is_string($vector)) {
			$vector = SensitiveModel::vector($this->model->embed($q, ImmichClient::SEARCH_TIMEOUT));
			$this->vectors->set($key, $vector, self::VECTOR_TTL);
		}
		return $vector;
	}

	/**
	 * Where Immich sees these files. Straight from the file cache, as one lookup per file would
	 * take longer than the search. Only files in a user's home: Immich sees nothing else.
	 *
	 * @param list<int> $ids
	 * @return list<string>
	 */
	private function immichPaths(array $ids): array {
		$paths = [];
		$pattern = $this->config->getPathPattern();
		foreach (array_chunk($ids, 1000) as $chunk) {
			$qb = $this->nextcloud->getQueryBuilder();
			$qb->select('f.path', 's.id')
				->from('filecache', 'f')
				->innerJoin('f', 'storages', 's', $qb->expr()->eq('f.storage', 's.numeric_id'))
				->where($qb->expr()->in('f.fileid', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$res = $qb->executeQuery();
			while ($row = $res->fetch()) {
				$path = self::immichPath($pattern, (string)$row['id'], (string)$row['path']);
				if ($path !== null) {
					$paths[] = $path;
				}
			}
			$res->closeCursor();
		}
		return $paths;
	}

	/** "home::alice" and "files/Photos/a.jpg" -> "/mnt/nextcloud/alice/Photos/a.jpg" */
	public static function immichPath(string $pattern, string $storage, string $path): ?string {
		if (!preg_match('/^(?:home::|object::user:)(.+)$/s', $storage, $m) || !str_starts_with($path, 'files/')) {
			return null;
		}
		return str_replace(Config::USER_PLACEHOLDER, $m[1], $pattern) . substr($path, strlen('files/'));
	}
}
