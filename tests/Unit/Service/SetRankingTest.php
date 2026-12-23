<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Florian Schneider
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Glimpse\Tests\Unit\Service;

use OCA\Glimpse\Service\SetRanking;
use PHPUnit\Framework\TestCase;

class SetRankingTest extends TestCase {
	private const PATTERN = '/mnt/nextcloud/{user}/';

	public function testPathAsImmichSeesIt(): void {
		$this->assertSame('/mnt/nextcloud/alice/Photos/a.jpg', SetRanking::immichPath(self::PATTERN, 'home::alice', 'files/Photos/a.jpg'));
		$this->assertSame('/mnt/nextcloud/a@b.c/a.jpg', SetRanking::immichPath(self::PATTERN, 'object::user:a@b.c', 'files/a.jpg'));
	}

	public function testFilesOutsideAHomeAreUnknownToImmich(): void {
		$this->assertNull(SetRanking::immichPath(self::PATTERN, 'local::/mnt/usb/', 'files/a.jpg'));
		$this->assertNull(SetRanking::immichPath(self::PATTERN, 'home::alice', 'files_trashbin/files/a.jpg.d1'));
	}

	/** One value per placeholder, in the order they stand in the statement. */
	public function testParametersMatchThePlaceholders(): void {
		foreach ([[null, ''], ['[1,2]', ''], [null, 'some-asset']] as [$vector, $similar]) {
			foreach ([['', true], ['IMAGE', true], ['VIDEO', false]] as [$type, $full]) {
				[$sql, $params] = SetRanking::query(['/a"b/ü.jpg'], $vector, $similar, $type, $full);
				$this->assertSame(substr_count($sql, '?'), count($params));
				$this->assertSame(['/a"b/ü.jpg'], json_decode($params[0], true));
			}
		}
	}

	public function testStillsOnlyWhereTheyCanMatch(): void {
		$this->assertStringContainsString('glimpse-frame', SetRanking::query(['/a'], '[1]', '', 'VIDEO', true)[0]);
		$this->assertStringNotContainsString('glimpse-frame', SetRanking::query(['/a'], '[1]', '', 'IMAGE', true)[0]);
		$this->assertStringNotContainsString('glimpse-frame', SetRanking::query(['/a'], null, '', '', true)[0]);
	}

	public function testAsksOnlyForColumnsTheRoleMayRead(): void {
		$sql = SetRanking::query(['/a'], '[1]', '', '', false)[0];
		$this->assertStringNotContainsString('visibility', $sql);
		$this->assertStringNotContainsString('thumbhash', $sql);
	}
}
