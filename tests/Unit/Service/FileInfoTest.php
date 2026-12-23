<?php

/**
 * SPDX-FileCopyrightText: 2026 Florian Schneider
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Glimpse\Tests\Unit\Service;

use OCA\Glimpse\Service\AssetSearch;
use OCA\Glimpse\Service\FileInfo;
use OCA\Glimpse\Service\HiddenFolders;
use OCA\Glimpse\Service\ImmichClient;
use OCA\Glimpse\Service\ImmichException;
use OCA\Glimpse\Service\PrivateArea;
use OCA\Glimpse\Service\SensitiveContent;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\ITagManager;
use OCP\ITags;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class FileInfoTest extends TestCase {
	private const ASSET = 'aaaaaaaa-1111-4111-8111-111111111111';

	private bool $immichDown = false;
	private bool $private = false;
	private bool $hidden = false;

	private function info(): FileInfo {
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn('a.jpg');
		$file->method('getPath')->willReturn('/u/files/Photos/a.jpg');
		$file->method('getMimetype')->willReturn('image/jpeg');
		$file->method('getSize')->willReturn(1234);
		$home = $this->createMock(Folder::class);
		$home->method('getFirstNodeById')->willReturnCallback(fn ($id) => $id === 7 ? $file : null);
		$home->method('getRelativePath')->willReturn('/Photos/a.jpg');
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturn($home);
		$tags = $this->createMock(ITags::class);
		$tags->method('getFavorites')->willReturn(['7']);
		$tagManager = $this->createMock(ITagManager::class);
		$tagManager->method('load')->willReturn($tags);
		$assets = $this->createMock(AssetSearch::class);
		$assets->method('assetForFile')->willReturnCallback(fn () => $this->immichDown
			? throw new ImmichException('down', 502)
			: ['id' => self::ASSET, 'fileId' => 7]);
		$immich = $this->createMock(ImmichClient::class);
		$immich->method('json')->willReturn(['type' => 'IMAGE', 'localDateTime' => '2025-03-07T12:00:00.000Z', 'width' => 4000, 'height' => 3000,
			'exifInfo' => ['make' => 'Canon', 'model' => 'Canon EOS R5', 'fNumber' => 1.8, 'exposureTime' => '1/120', 'iso' => 64,
				'latitude' => 47.5, 'longitude' => 9.6, 'city' => 'Bregenz', 'country' => 'Austria']]);
		$area = $this->createMock(PrivateArea::class);
		$area->method('filter')->willReturnCallback(fn ($uid, $items) => $this->private ? [] : $items);
		$hidden = $this->createMock(HiddenFolders::class);
		$hidden->method('filter')->willReturnCallback(fn ($uid, $items) => $this->hidden ? [] : $items);
		$sensitive = $this->createMock(SensitiveContent::class);
		$sensitive->method('apply')->willReturnArgument(1);
		return new FileInfo($root, $tagManager, $assets, $immich, $area, $hidden, $sensitive, $this->createMock(LoggerInterface::class));
	}

	public function testAllDetails(): void {
		$info = $this->info()->get('u', 7);
		$this->assertSame('/Photos/a.jpg', $info['path']);
		$this->assertSame(1234, $info['size']);
		$this->assertTrue($info['favorite']);
		$this->assertSame('2025-03-07T12:00:00.000Z', $info['date']);
		$this->assertSame('Canon EOS R5', $info['camera']);
		$this->assertSame('f/1.8  1/120 s  ISO 64', $info['exposure']);
		$this->assertSame('Bregenz, Austria', $info['place']);
		$this->assertSame(47.5, $info['lat']);
		$this->assertNull($info['duration']);
		$this->assertNull($info['lens']);
	}

	public function testImmichDownKeepsTheFileData(): void {
		$this->immichDown = true;
		$info = $this->info()->get('u', 7);
		$this->assertSame('a.jpg', $info['name']);
		$this->assertTrue($info['favorite']);
		$this->assertNull($info['date']);
		$this->assertNull($info['camera']);
		$this->assertNull($info['lat']);
	}

	public function testNotVisible(): void {
		$this->assertNull($this->info()->get('u', 8));
		$this->private = true;
		$this->assertNull($this->info()->get('u', 7));
		$this->private = false;
		$this->hidden = true;
		$this->assertNull($this->info()->get('u', 7));
	}

	public function testVideoAndTurnedPicture(): void {
		$video = FileInfo::fromAsset(['type' => 'VIDEO', 'duration' => 20500]);
		$this->assertSame(20.5, $video['duration']);
		$turned = FileInfo::fromAsset(['type' => 'IMAGE', 'exifInfo' => ['exifImageWidth' => 4000, 'exifImageHeight' => 3000, 'orientation' => '6']]);
		$this->assertSame([3000, 4000], [$turned['width'], $turned['height']]);
	}
}
