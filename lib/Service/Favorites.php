<?php

/**
 * SPDX-FileCopyrightText: 2026 Florian Schneider
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Glimpse\Service;

use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\ITagManager;

/** The user's Nextcloud favourites as a search filter. */
class Favorites {
	/** Favourites looked at at most. */
	private const MAX = 5000;

	public function __construct(
		private ITagManager $tagManager,
		private IRootFolder $rootFolder,
	) {
	}

	/**
	 * Favourite pictures and videos the user can reach, as keys.
	 *
	 * @param string $type '', 'IMAGE' or 'VIDEO'
	 * @return array<int, true>
	 */
	public function mediaIds(string $uid, string $type = ''): array {
		$tagger = $this->tagManager->load('files', [], false, $uid);
		$home = $this->rootFolder->getUserFolder($uid);
		$prefix = match ($type) {
			'IMAGE' => '#^image/#',
			'VIDEO' => '#^video/#',
			default => '#^(image|video)/#',
		};
		$out = [];
		foreach (array_slice($tagger?->getFavorites() ?: [], 0, self::MAX) as $id) {
			$node = $home->getFirstNodeById((int)$id);
			if ($node instanceof File && preg_match($prefix, $node->getMimetype())) {
				$out[(int)$id] = true;
			}
		}
		return $out;
	}
}
