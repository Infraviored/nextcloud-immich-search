<?php

/**
 * SPDX-FileCopyrightText: 2026 Florian Schneider
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Glimpse\Service;

/**
 * Where the user's pictures were taken, from MapIndex's places file. A place counts only the
 * pictures the user would be shown right now: nothing private (while locked), hidden or
 * filtered as sensitive, so a place never gives such an area away.
 */
class Places {
	public function __construct(
		private MapIndex $map,
		private PrivateArea $privateArea,
		private SensitiveContent $sensitive,
		private HiddenFolders $hiddenFolders,
	) {
	}

	/** @return list<array{key: string, name: string, count: int}> most pictures first */
	public function list(string $uid): array {
		$out = [];
		foreach ($this->visible($uid) as $key => $place) {
			$out[] = ['key' => (string)$key, 'name' => $place['name'], 'count' => count($place['files'])];
		}
		usort($out, static fn ($a, $b) => [$b['count'], $a['name']] <=> [$a['count'], $b['name']]);
		return $out;
	}

	/** @return ?array<int, true> the files of a place, null if the user has no such place */
	public function fileIds(string $uid, string $key): ?array {
		$place = $this->visible($uid)[$key] ?? null;
		return $place === null ? null : array_fill_keys($place['files'], true);
	}

	/** @return array<string, array{name: string, files: list<int>}> */
	private function visible(string $uid): array {
		$places = $this->map->places($uid);
		if ($places === []) {
			return [];
		}
		$p = $this->privateArea->get($uid);
		$private = !$this->privateArea->isUnlocked() && ($p['folders'] !== [] || $p['files'] !== [] || $p['assets'] !== []);
		$sensitive = $this->sensitive->mode($uid) !== 'all';
		$hidden = $this->hiddenFolders->get($uid) !== [];
		if (!$private && !$sensitive && !$hidden) {
			return $places;
		}
		$flagged = $sensitive ? $this->sensitive->flagged($uid) : [];
		$keep = [];
		// Markers: [assetId, fileId, lat, lon, video, timestamp, path]
		foreach (json_decode($this->map->forUser($uid), true)['markers'] ?? [] as $m) {
			$path = (string)($m[6] ?? '');
			if (!($private && $this->privateArea->isPrivate($uid, ['id' => $m[0], 'fileId' => $m[1], 'path' => $path]))
				&& (!$sensitive || $this->sensitive->keeps($uid, (int)$m[1], $flagged))
				&& !($hidden && $this->hiddenFolders->isHidden($uid, $path))) {
				$keep[(int)$m[1]] = true;
			}
		}
		$out = [];
		foreach ($places as $key => $place) {
			$files = array_values(array_filter($place['files'], static fn ($id) => isset($keep[(int)$id])));
			if ($files !== []) {
				$out[$key] = ['name' => $place['name'], 'files' => $files];
			}
		}
		return $out;
	}
}
