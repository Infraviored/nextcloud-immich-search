<?php

/**
 * SPDX-FileCopyrightText: 2026 Florian Schneider
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Glimpse\Tests\Unit\Service;

use OCA\Glimpse\Service\HiddenFolders;
use OCA\Glimpse\Service\MapIndex;
use OCA\Glimpse\Service\Places;
use OCA\Glimpse\Service\PrivateArea;
use OCA\Glimpse\Service\SensitiveContent;
use PHPUnit\Framework\TestCase;

class PlacesTest extends TestCase {
	private function places(array $private = [], bool $unlocked = false): Places {
		$map = $this->createMock(MapIndex::class);
		$map->method('places')->willReturn([
			'aaaa' => ['name' => 'Home, Germany', 'files' => [1, 2]],
			'bbbb' => ['name' => 'Germany', 'files' => [1, 2, 3]],
			'cccc' => ['name' => 'Secret, Germany', 'files' => [3]],
		]);
		$map->method('forUser')->willReturn(json_encode(['markers' => [
			['a1', 1, 0, 0, 0, 0, '/Photos/1.jpg'], ['a2', 2, 0, 0, 0, 0, '/Photos/2.jpg'], ['a3', 3, 0, 0, 0, 0, '/Private/3.jpg'],
		]]));
		$area = $this->createMock(PrivateArea::class);
		$area->method('get')->willReturn(['folders' => $private, 'files' => [], 'assets' => [], 'people' => []]);
		$area->method('isUnlocked')->willReturn($unlocked);
		$area->method('isPrivate')->willReturnCallback(fn ($uid, $i) => $private !== [] && str_starts_with($i['path'], $private[0] . '/'));
		$sensitive = $this->createMock(SensitiveContent::class);
		$sensitive->method('mode')->willReturn('all');
		$hidden = $this->createMock(HiddenFolders::class);
		$hidden->method('get')->willReturn([]);
		return new Places($map, $area, $sensitive, $hidden);
	}

	public function testMostPicturesFirst(): void {
		$this->assertSame([
			['key' => 'bbbb', 'name' => 'Germany', 'count' => 3],
			['key' => 'aaaa', 'name' => 'Home, Germany', 'count' => 2],
			['key' => 'cccc', 'name' => 'Secret, Germany', 'count' => 1],
		], $this->places()->list('u'));
	}

	public function testALockedPrivateFolderGivesNoPlaceAway(): void {
		$places = $this->places(['/Private']);
		$this->assertSame(['bbbb', 'aaaa'], array_column($places->list('u'), 'key'));
		$this->assertSame([2, 2], array_column($places->list('u'), 'count'));
		$this->assertNull($places->fileIds('u', 'cccc'));
		$this->assertSame([1 => true, 2 => true], $places->fileIds('u', 'bbbb'));
		$this->assertCount(3, $this->places(['/Private'], true)->list('u'), 'unlocked');
	}
}
