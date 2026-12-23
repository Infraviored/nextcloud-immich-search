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
use Psr\Log\LoggerInterface;

/**
 * Everything the info sheet says about one file: name, size and favorite from Nextcloud,
 * the camera data from the file's Immich asset. Private, hidden and filtered pictures are
 * as absent here as everywhere else.
 */
class FileInfo {
	public function __construct(
		private IRootFolder $rootFolder,
		private ITagManager $tagManager,
		private AssetSearch $assets,
		private ImmichClient $immich,
		private PrivateArea $privateArea,
		private HiddenFolders $hiddenFolders,
		private SensitiveContent $sensitive,
		private LoggerInterface $logger,
	) {
	}

	/** @return ?array null if $uid may not see the file */
	public function get(string $uid, int $fileId): ?array {
		$home = $this->rootFolder->getUserFolder($uid);
		$node = $home->getFirstNodeById($fileId);
		if (!$node instanceof File) {
			return null;
		}
		$path = (string)$home->getRelativePath($node->getPath());
		$asset = null;
		$id = null;
		try {
			$item = $this->assets->assetForFile($uid, $fileId);
			if ($item !== null) {
				$id = $item['id'];
				$asset = $this->immich->json('GET', '/assets/' . $id);
			}
		} catch (ImmichException $e) {
			// The file's own data still answers
			$this->logger->info('File info without Immich: ' . $e->getMessage(), ['app' => 'glimpse']);
		}
		$items = [['id' => $id, 'fileId' => $fileId, 'path' => $path]];
		$items = $this->hiddenFolders->filter($uid, $this->privateArea->filter($uid, $items));
		if ($this->sensitive->apply($uid, $items) === []) {
			return null;
		}
		$favorites = $this->tagManager->load('files', [], false, $uid)?->getFavorites() ?: [];
		return [
			'fileId' => $fileId,
			'name' => $node->getName(),
			'path' => $path,
			'mime' => $node->getMimetype(),
			'size' => (int)$node->getSize(),
			'favorite' => in_array($fileId, array_map('intval', $favorites), true),
		] + self::fromAsset($asset);
	}

	/** The fields only Immich knows; all null without an asset. */
	public static function fromAsset(?array $a): array {
		$exif = $a['exifInfo'] ?? [];
		$width = (int)($a['width'] ?? 0);
		$height = (int)($a['height'] ?? 0);
		if ($width <= 0 || $height <= 0) {
			$width = (int)($exif['exifImageWidth'] ?? 0);
			$height = (int)($exif['exifImageHeight'] ?? 0);
			// EXIF has the sensor's size: orientations 5 to 8 turn the picture on its side
			if (in_array((int)($exif['orientation'] ?? 1), [5, 6, 7, 8], true)) {
				[$width, $height] = [$height, $width];
			}
		}
		$duration = ($a['type'] ?? '') === 'VIDEO' ? VideoScenes::seconds($a['duration'] ?? null) : 0.0;
		$lat = $exif['latitude'] ?? null;
		$lon = $exif['longitude'] ?? null;
		$located = $lat !== null && $lon !== null;
		return [
			'date' => $a['localDateTime'] ?? $a['fileCreatedAt'] ?? null,
			'width' => $width > 0 ? $width : null,
			'height' => $height > 0 ? $height : null,
			'duration' => $duration > 0 ? $duration : null,
			'camera' => self::camera((string)($exif['make'] ?? ''), (string)($exif['model'] ?? '')),
			'lens' => trim((string)($exif['lensModel'] ?? '')) ?: null,
			'exposure' => self::exposure($exif),
			'lat' => $located ? (float)$lat : null,
			'lon' => $located ? (float)$lon : null,
			'place' => implode(', ', array_filter([$exif['city'] ?? null, $exif['country'] ?? null])) ?: null,
		];
	}

	/** "Canon" + "Canon EOS R5" names the maker once. */
	private static function camera(string $make, string $model): ?string {
		$make = trim($make);
		$model = trim($model);
		if ($make !== '' && $model !== '' && str_starts_with(mb_strtolower($model), mb_strtolower($make))) {
			return $model;
		}
		return trim($make . ' ' . $model) ?: null;
	}

	/** "f/1.8  1/120 s  ISO 64" */
	private static function exposure(array $exif): ?string {
		$parts = [];
		if (($exif['fNumber'] ?? 0) > 0) {
			$parts[] = 'f/' . round((float)$exif['fNumber'], 1);
		}
		if (($time = trim((string)($exif['exposureTime'] ?? ''))) !== '') {
			$parts[] = $time . ' s';
		}
		if (($exif['iso'] ?? 0) > 0) {
			$parts[] = 'ISO ' . (int)$exif['iso'];
		}
		return implode('  ', $parts) ?: null;
	}
}
