<?php

/**
 * SPDX-FileCopyrightText: 2026 Florian Schneider
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Glimpse\Tests\Unit\Service;

use OCA\Glimpse\Service\Favorites;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\ITagManager;
use OCP\ITags;
use PHPUnit\Framework\TestCase;

class FavoritesTest extends TestCase {
	public function testOnlyReachablePicturesAndVideos(): void {
		$file = function (string $mime) {
			$f = $this->createMock(File::class);
			$f->method('getMimetype')->willReturn($mime);
			return $f;
		};
		$nodes = [1 => $file('image/jpeg'), 2 => $file('video/mp4'), 3 => $file('text/plain'), 4 => $this->createMock(Folder::class)];
		$home = $this->createMock(Folder::class);
		$home->method('getFirstNodeById')->willReturnCallback(fn ($id) => $nodes[$id] ?? null);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturn($home);
		$tags = $this->createMock(ITags::class);
		$tags->method('getFavorites')->willReturn(['1', '2', '3', '4', '5']);
		$manager = $this->createMock(ITagManager::class);
		$manager->method('load')->willReturn($tags);
		$favorites = new Favorites($manager, $root);

		$this->assertSame([1 => true, 2 => true], $favorites->mediaIds('u'));
		$this->assertSame([2 => true], $favorites->mediaIds('u', 'VIDEO'));
	}
}
