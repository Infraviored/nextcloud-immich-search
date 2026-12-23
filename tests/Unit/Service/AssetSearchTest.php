<?php

/**
 * SPDX-FileCopyrightText: 2026 Florian Schneider
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Glimpse\Tests\Unit\Service;

use OCA\Glimpse\Service\AssetSearch;
use OCA\Glimpse\Service\Config;
use OCA\Glimpse\Service\ImmichClient;
use OCA\Glimpse\Service\SetRanking;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\Security\ICrypto;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The permission model: a hit is shown only if the searching user can reach the file
 * in Nextcloud, under the path they know it by.
 *
 * World: alice owns /Photos/beach.jpg (id 10, shared with bob as /Shared/Photos/beach.jpg)
 * and /Private/secret.jpg (id 11, not shared). carol does not exist in Nextcloud.
 */
class AssetSearchTest extends TestCase {
	private ImmichClient&MockObject $immich;
	private array $app = [];
	private array $grants = [];
	/** File ids that no longer resolve for a user (share taken back): uid => list<int> */
	private array $revoked = [];
	private AssetSearch $search;
	/** What SetRanking gives, null for "not possible here" */
	private ?array $ranked = null;
	private IShareManager&MockObject $shares;

	protected function setUp(): void {
		$beach = $this->file(10, '/alice/files/Photos/beach.jpg');
		$secret = $this->file(11, '/alice/files/Private/secret.jpg');
		$beachForBob = $this->file(10, '/bob/files/Shared/Photos/beach.jpg');

		$alice = $this->folder('alice', ['Photos/beach.jpg' => $beach, 'Private/secret.jpg' => $secret], [10 => $beach, 11 => $secret]);
		$bob = $this->folder('bob', [], [10 => $beachForBob]);

		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturnMap([['alice', $alice], ['bob', $bob]]);
		$users = $this->createMock(IUserManager::class);
		$users->method('userExists')->willReturnCallback(fn ($u) => in_array($u, ['alice', 'bob'], true));

		$cache = $this->createMock(ICache::class);
		$cache->method('set')->willReturnCallback(function ($k, $v) {
			$this->grants[$k] = $v;
			return true;
		});
		$cache->method('get')->willReturnCallback(fn ($k) => $this->grants[$k] ?? null);
		$cache->method('remove')->willReturnCallback(function ($k) {
			unset($this->grants[$k]);
			return true;
		});
		$caches = $this->createMock(ICacheFactory::class);
		$caches->method('createDistributed')->willReturn($cache);

		$iconfig = $this->createMock(IConfig::class);
		$iconfig->method('getAppValue')->willReturnCallback(fn ($a, $k, $d) => $this->app[$k] ?? $d);
		$config = new Config($iconfig, $this->createMock(ICrypto::class));

		$this->immich = $this->createMock(ImmichClient::class);
		$this->shares = $this->createMock(IShareManager::class);
		$this->shares->method('getSharedWith')->willReturnCallback(fn ($uid) => $uid === 'bob' ? [$this->createMock(IShare::class)] : []);
		$sets = $this->createMock(SetRanking::class);
		$sets->method('assets')->willReturnCallback(fn () => $this->ranked);
		$this->search = new AssetSearch($this->immich, $config, $root, $users, $caches, $this->shares, $sets);
	}

	private function asset(string $id, string $path, array $extra = []): array {
		return $extra + ['id' => $id, 'originalPath' => $path, 'type' => 'IMAGE', 'width' => 4000, 'height' => 3000,
			'originalMimeType' => 'image/jpeg', 'localDateTime' => '2025-09-24T13:00:00.000Z'];
	}

	public function testOwnerSeesOwnFile(): void {
		$item = $this->search->visibleItem('alice', $this->asset('a1', '/mnt/nextcloud/alice/Photos/beach.jpg'));
		$this->assertSame('/Photos/beach.jpg', $item['path']);
		$this->assertSame(10, $item['fileId']);
	}

	public function testShareRecipientSeesItUnderTheirPath(): void {
		$item = $this->search->visibleItem('bob', $this->asset('a1', '/mnt/nextcloud/alice/Photos/beach.jpg'));
		$this->assertSame('/Shared/Photos/beach.jpg', $item['path']);
	}

	public function testUnsharedFileIsHidden(): void {
		$this->assertNull($this->search->visibleItem('bob', $this->asset('a2', '/mnt/nextcloud/alice/Private/secret.jpg')));
	}

	public function testUnknownOwnerAndForeignPathsAreHidden(): void {
		$this->assertNull($this->search->visibleItem('alice', $this->asset('a3', '/mnt/nextcloud/carol/x.jpg')));
		$this->assertNull($this->search->visibleItem('alice', $this->asset('a4', '/somewhere/else/alice/Photos/beach.jpg')));
		$this->assertNull($this->search->visibleItem('alice', $this->asset('a5', '/mnt/nextcloud/alice/Photos/gone.jpg')));
	}

	public function testCustomPathPattern(): void {
		$this->app['path_pattern'] = '/data/{user}/files/';
		$item = $this->search->visibleItem('alice', $this->asset('a1', '/data/alice/files/Photos/beach.jpg'));
		$this->assertSame('/Photos/beach.jpg', $item['path']);
		$this->assertNull($this->search->visibleItem('alice', $this->asset('a1', '/mnt/nextcloud/alice/Photos/beach.jpg')));
	}

	public function testIconsAndTinyImagesAreHidden(): void {
		$p = '/mnt/nextcloud/alice/Photos/beach.jpg';
		$this->assertNull($this->search->visibleItem('alice', $this->asset('s', $p, ['originalMimeType' => 'image/svg+xml'])));
		$this->assertNull($this->search->visibleItem('alice', $this->asset('t', $p, ['width' => 16, 'height' => 16])));
		$this->assertNotNull($this->search->visibleItem('alice', $this->asset('v', $p, ['width' => 0, 'height' => 0])), 'unknown size passes');
		$this->app['min_size'] = '0';
		$search = $this->searchWithFreshConfig();
		$this->assertNotNull($search->visibleItem('alice', $this->asset('t', $p, ['width' => 16, 'height' => 16])), '0 turns the filter off');
	}

	public function testSearchSkipsPagesUntilHalfFilled(): void {
		$hidden = fn ($i) => $this->asset("h$i", '/mnt/nextcloud/carol/x.jpg');
		$pages = [
			1 => ['items' => array_map($hidden, range(1, 4)), 'nextPage' => '2'],
			2 => ['items' => [$this->asset('a1', '/mnt/nextcloud/alice/Photos/beach.jpg'), $this->asset('a6', '/mnt/nextcloud/alice/Private/secret.jpg')], 'nextPage' => '3'],
			3 => ['items' => [], 'nextPage' => null],
		];
		$this->immich->method('json')->willReturnCallback(fn ($m, $e, $b) => ['assets' => $pages[$b['page']]]);

		$res = $this->search->search('alice', 'beach', 1, 4);
		$this->assertCount(2, $res['items']);
		$this->assertSame(3, $res['nextPage'], 'stops once half a page is filled');
	}

	public function testTagFilterKeepsOnlyTaggedFiles(): void {
		$this->immich->method('json')->willReturn(['assets' => ['items' => [
			$this->asset('a1', '/mnt/nextcloud/alice/Photos/beach.jpg'),
			$this->asset('a2', '/mnt/nextcloud/alice/Private/secret.jpg'),
		], 'nextPage' => null]]);

		$res = $this->search->search('alice', 'beach', 1, 4, '', '', '', [11 => true]);
		$this->assertSame(['a2'], array_column($res['items'], 'id'));
	}

	public function testTagFilterStopsOnceEveryTaggedFileIsFound(): void {
		$this->immich->expects($this->once())->method('json')->willReturn(['assets' => ['items' => [
			$this->asset('a1', '/mnt/nextcloud/alice/Photos/beach.jpg'),
		], 'nextPage' => '2']]);

		$res = $this->search->search('alice', 'beach', 1, 4, '', '', '', [10 => true]);
		$this->assertSame(['a1'], array_column($res['items'], 'id'));
		$this->assertNull($res['nextPage'], 'the only tagged file is found, no second page');
	}

	public function testEmptyTagAsksImmichNothing(): void {
		$this->immich->expects($this->never())->method('json');
		$res = $this->search->search('alice', 'beach', 1, 4, '', '', '', []);
		$this->assertSame(['items' => [], 'nextPage' => null], $res);
	}

	private const A1 = '11111111-1111-4111-8111-111111111111';
	private const A2 = '22222222-2222-4222-8222-222222222222';

	private const VIDEO = '33333333-3333-4333-8333-333333333333';
	private const STILL = '44444444-4444-4444-8444-444444444444';

	private function still(string $id, string $video, int $ms): array {
		return ['id' => $id, 'originalPath' => '/data/upload/x/' . $id . '.jpg', 'type' => 'IMAGE', 'visibility' => 'archive',
			'originalFileName' => "glimpse-frame_{$video}_{$ms}.jpg", 'originalMimeType' => 'image/jpeg', 'width' => 768, 'height' => 432];
	}

	private function immichWithVideo(array $hits): void {
		$this->immich->method('json')->willReturnCallback(fn ($m, $e) => $m === 'GET'
			? $this->asset(self::VIDEO, '/mnt/nextcloud/alice/Photos/beach.jpg', ['type' => 'VIDEO'])
			: ['assets' => ['items' => $hits, 'nextPage' => null]]);
	}

	public function testStillStandsForItsVideoOnceAtThatMoment(): void {
		$this->immichWithVideo([
			$this->still(self::STILL, self::VIDEO, 30500),
			$this->asset(self::VIDEO, '/mnt/nextcloud/alice/Photos/beach.jpg', ['type' => 'VIDEO']),
		]);
		$res = $this->search->search('alice', 'dog', 1, 10);
		$this->assertCount(1, $res['items'], 'the video once, at its best place');
		$this->assertSame(self::VIDEO, $res['items'][0]['id']);
		$this->assertSame(10, $res['items'][0]['fileId']);
		$this->assertSame(30.5, $res['items'][0]['at']);
		$this->assertSame(self::STILL, $res['items'][0]['thumbId']);
		$this->assertTrue($this->search->maySee('alice', self::STILL), 'its thumbnail may be shown');
	}

	public function testVideoSearchFindsScenesAndDropsPhotos(): void {
		$body = null;
		$this->immich->method('json')->willReturnCallback(function ($m, $e, $b = null) use (&$body) {
			if ($m === 'GET') {
				return $this->asset(self::VIDEO, '/mnt/nextcloud/alice/Photos/beach.jpg', ['type' => 'VIDEO']);
			}
			$body = $b;
			return ['assets' => ['items' => [
				$this->asset('a2', '/mnt/nextcloud/alice/Private/secret.jpg'),
				$this->still(self::STILL, self::VIDEO, 30500),
			], 'nextPage' => null]];
		});
		$res = $this->search->search('alice', 'baby watches tv', 1, 60, '', 'VIDEO');
		$this->assertArrayNotHasKey('type', $body, 'Immich would leave the stills out');
		$this->assertSame([10], array_column($res['items'], 'fileId'));
		$this->assertSame(30.5, $res['items'][0]['at']);
	}

	public function testPhotoSearchLeavesOutStills(): void {
		$body = null;
		$this->immich->method('json')->willReturnCallback(function ($m, $e, $b = null) use (&$body) {
			$body = $b;
			return ['assets' => ['items' => [], 'nextPage' => null]];
		});
		$this->search->search('alice', 'beach', 1, 60, '', 'IMAGE');
		$this->assertSame('IMAGE', $body['type']);
		$this->assertSame('timeline', $body['visibility']);
	}

	public function testStillsStayOutOfEverythingButSearches(): void {
		$this->immichWithVideo([]);
		$this->assertNull($this->search->visibleItem('alice', $this->still(self::STILL, self::VIDEO, 1000)));
	}

	public function testStillOfAVideoTheUserCannotOpenIsHidden(): void {
		$this->immich->method('json')->willReturnCallback(fn ($m) => $m === 'GET'
			? $this->asset(self::VIDEO, '/mnt/nextcloud/alice/Private/secret.jpg', ['type' => 'VIDEO'])
			: ['assets' => ['items' => [$this->still(self::STILL, self::VIDEO, 1000)], 'nextPage' => null]]);
		$this->assertSame([], $this->search->search('bob', 'dog', 1, 10)['items']);
	}

	public function testPersonTimelineAsksForThatPerson(): void {
		$bodies = [];
		$this->immich->method('json')->willReturnCallback(function ($m, $e, $b) use (&$bodies) {
			$bodies[] = $b;
			return ['assets' => ['items' => [], 'nextPage' => null]];
		});
		$this->search->timeline('alice', null, 1, 10, '', null, self::A1);
		$this->assertSame([self::A1], $bodies[0]['personIds']);
		$this->assertSame('timeline', $bodies[0]['visibility']);
	}

	public function testPersonTimelineWithInvalidUuidReturnsEmpty(): void {
		$this->immich->expects($this->never())->method('json');
		$this->assertSame(['items' => [], 'nextPage' => null], $this->search->timeline('alice', null, 1, 10, '', null, 'not-a-uuid'));
	}

	public function testPersonYearsOfSomeoneWithoutSharesOnlyFromTheirFolder(): void {
		$this->immich->method('json')->willReturnCallback(fn ($m, $e, $b = null) => $m === 'GET'
			? [['timeBucket' => '2024-05-01'], ['timeBucket' => '2019-01-01'], ['timeBucket' => '2019-07-01']]
			: ['assets' => ['items' => str_starts_with($b['takenAfter'], '2024') ? [['id' => 'x']] : []]]);
		$this->assertSame([2024], $this->search->personYears('alice', self::A1));
		$this->assertSame([], $this->search->personYears('alice', 'not-a-uuid'));
	}

	public function testPersonYearsCacheAvoidsBucketsCallOnCacheHit(): void {
		$calls = [];
		$this->immich->method('json')->willReturnCallback(function ($m, $e, $b = null) use (&$calls) {
			$calls[] = $e;
			return $e === '/timeline/buckets?visibility=timeline&personId=' . self::A1
				? [['timeBucket' => '2024-01-01']]
				: ['assets' => ['items' => [['id' => 'x']]]];
		});
		$first = $this->search->personYears('alice', self::A1);
		$this->assertSame([2024], $first);
		$callCountBefore = count($calls);
		$second = $this->search->personYears('alice', self::A1);
		$this->assertSame([2024], $second);
		$this->assertSame($callCountBefore, count($calls), 'cache hit does not call /timeline/buckets or /search/metadata');
	}

	public function testPersonYearsInvalidatesWhenNewYearSeen(): void {
		$calls = [];
		$this->immich->method('json')->willReturnCallback(function ($m, $e, $b = null) use (&$calls) {
			$calls[] = $e;
			return $m === 'GET'
				? [['timeBucket' => '2025-01-01'], ['timeBucket' => '2024-01-01']]
				: ['assets' => ['items' => [['id' => 'x']]]];
		});
		$this->search->personYears('alice', self::A1);
		$callCountAfterFirst = count($calls);
		// Passing an already cached year does not invalidate
		$this->search->personYears('alice', self::A1, 2024);
		$this->assertSame($callCountAfterFirst, count($calls));
		// Passing an unseen year invalidates the cache and re-queries
		$this->search->personYears('alice', self::A1, 2026);
		$this->assertGreaterThan($callCountAfterFirst, count($calls));
	}

	public function testPersonYearsWithSharesCachesBuckets(): void {
		$calls = [];
		$this->immich->method('json')->willReturnCallback(function ($m, $e, $b = null) use (&$calls) {
			$calls[] = $e;
			return [['timeBucket' => '2024-05-01'], ['timeBucket' => '2022-01-01']];
		});
		$first = $this->search->personYears('bob', self::A1);
		$this->assertSame([2024, 2022], $first);
		$callCountBefore = count($calls);
		$second = $this->search->personYears('bob', self::A1);
		$this->assertSame([2024, 2022], $second);
		$this->assertSame($callCountBefore, count($calls), 'cache hit does not call /timeline/buckets for shared scope');
	}

	public function testThumbnailGrantFromSearch(): void {
		$this->immich->expects($this->once())->method('json')->willReturn($this->asset(self::A2, '/mnt/nextcloud/alice/Private/secret.jpg'));
		$this->search->visibleItem('bob', $this->asset(self::A1, '/mnt/nextcloud/alice/Photos/beach.jpg'));
		$this->assertTrue($this->search->maySee('bob', self::A1), 'granted by the search, no Immich call');
		$this->assertFalse($this->search->maySee('bob', self::A2), 'asks Immich, then refuses');
	}

	public function testGrantEndsWhenShareIsTakenBack(): void {
		$this->search->visibleItem('bob', $this->asset(self::A1, '/mnt/nextcloud/alice/Photos/beach.jpg'));
		$this->assertTrue($this->search->maySee('bob', self::A1));
		$this->revoked['bob'] = [10];
		// Immich is asked again and the owner's file no longer resolves for bob
		$this->immich->method('json')->willReturn($this->asset(self::A1, '/mnt/nextcloud/alice/Photos/beach.jpg'));
		$this->assertFalse($this->search->maySee('bob', self::A1), 'the cached grant does not outlive the share');
	}

	public function testMaySeeRejectsMalformedIdsWithoutAskingImmich(): void {
		$this->immich->expects($this->never())->method('json');
		$this->assertFalse($this->search->maySee('bob', '../server/config'));
		$this->assertFalse($this->search->maySee('bob', self::A1 . '/thumbnail'));
	}

	private function searchWithFreshConfig(): AssetSearch {
		$iconfig = $this->createMock(IConfig::class);
		$iconfig->method('getAppValue')->willReturnCallback(fn ($a, $k, $d) => $this->app[$k] ?? $d);
		$r = new \ReflectionClass($this->search);
		$copy = clone $this->search;
		$prop = $r->getProperty('config');
		$prop->setValue($copy, new Config($iconfig, $this->createMock(ICrypto::class)));
		$r->getProperty('minSize')->setValue($copy, null);
		return $copy;
	}

	private function file(int $id, string $path): File&MockObject {
		$f = $this->createMock(File::class);
		$f->method('getId')->willReturn($id);
		$f->method('getPath')->willReturn($path);
		$f->method('getName')->willReturn(basename($path));
		$f->method('getMimetype')->willReturn('image/jpeg');
		return $f;
	}

	private function folder(string $uid, array $byPath, array $byId): Folder&MockObject {
		$f = $this->createMock(Folder::class);
		$f->method('get')->willReturnCallback(fn ($p) => $byPath[$p] ?? throw new NotFoundException($p));
		$f->method('getFirstNodeById')->willReturnCallback(fn ($id) => in_array($id, $this->revoked[$uid] ?? [], true) ? null : ($byId[$id] ?? null));
		$f->method('getRelativePath')->willReturnCallback(fn ($p) => substr($p, strlen("/$uid/files")));
		return $f;
	}

	public function testTimelineOfSomeoneWithoutSharesAsksOnlyForTheirFolder(): void {
		$bodies = [];
		$this->immich->method('json')->willReturnCallback(function ($m, $e, $b) use (&$bodies) {
			$bodies[] = $b;
			return ['assets' => ['items' => [$this->asset('a1', '/mnt/nextcloud/alice/Photos/beach.jpg')], 'nextPage' => null]];
		});
		$this->search->timeline('alice', null, 1, 4);
		$this->search->timeline('bob', null, 1, 4);
		$this->assertSame('/mnt/nextcloud/alice/', $bodies[0]['originalPath']);
		$this->assertArrayNotHasKey('originalPath', $bodies[1], 'bob sees shared files from other folders');
	}

	public function testTimelineForwardFromAPointInTime(): void {
		$body = null;
		$this->immich->method('json')->willReturnCallback(function ($m, $e, $b) use (&$body) {
			$body = $b;
			return ['assets' => ['items' => [], 'nextPage' => null]];
		});
		$this->search->timeline('bob', null, 1, 4, '', '2020-01-01T00:00:00.000Z');
		$this->assertSame('asc', $body['order']);
		$this->assertSame('2020-01-01T00:00:00.000Z', $body['takenAfter']);
	}

	public function testYearsOnlyThoseOfTheirOwnFolder(): void {
		$this->immich->method('json')->willReturnCallback(fn ($m, $e, $b = null) => $e === '/timeline/buckets'
			? [['timeBucket' => '2024-05-01'], ['timeBucket' => '2023-01-01'], ['timeBucket' => '2022-03-01']]
			: ['assets' => ['items' => str_starts_with($b['takenAfter'] ?? '', '2023') ? [] : [['id' => 'x']]]]);
		$this->assertSame([2024, 2022], $this->search->years('alice'));
		$this->assertSame([2024, 2023, 2022], $this->search->years('bob'), 'shares can come from any year');
	}

	public function testYearsCacheAvoidsBucketsCallOnCacheHit(): void {
		$calls = [];
		$this->immich->method('json')->willReturnCallback(function ($m, $e, $b = null) use (&$calls) {
			$calls[] = $e;
			return $e === '/timeline/buckets'
				? [['timeBucket' => '2024-01-01']]
				: ['assets' => ['items' => [['id' => 'x']]]];
		});
		$first = $this->search->years('alice');
		$this->assertSame([2024], $first);
		$callCountBefore = count($calls);
		$second = $this->search->years('alice');
		$this->assertSame([2024], $second);
		$this->assertSame($callCountBefore, count($calls), 'cache hit does not call /timeline/buckets or /search/metadata');
	}

	public function testYearsInvalidatesWhenNewYearSeen(): void {
		$calls = [];
		$this->immich->method('json')->willReturnCallback(function ($m, $e, $b = null) use (&$calls) {
			$calls[] = $e;
			return $e === '/timeline/buckets'
				? [['timeBucket' => '2025-01-01'], ['timeBucket' => '2024-01-01']]
				: ['assets' => ['items' => [['id' => 'x']]]];
		});
		$this->search->years('alice');
		$callCountAfterFirst = count($calls);
		// Passing an already cached year does not invalidate
		$this->search->years('alice', 2024);
		$this->assertSame($callCountAfterFirst, count($calls));
		// Passing an unseen year invalidates the cache and re-queries
		$this->search->years('alice', 2026);
		$this->assertGreaterThan($callCountAfterFirst, count($calls));
	}

	public function testOwnScopeRequiresUserPlaceholderAndTrailingSlash(): void {
		$bodies = [];
		$this->immich->method('json')->willReturnCallback(function ($m, $e, $b) use (&$bodies) {
			$bodies[] = $b;
			return ['assets' => ['items' => [], 'nextPage' => null]];
		});

		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturnMap([
			['dan', $this->folder('dan', [], [])],
			['charlie', $this->folder('charlie', [], [])],
		]);
		$users = $this->createMock(IUserManager::class);
		$users->method('userExists')->willReturn(true);
		$caches = $this->createMock(ICacheFactory::class);
		$caches->method('createDistributed')->willReturn($this->createMock(ICache::class));
		$shares = $this->createMock(IShareManager::class);
		$shares->method('getSharedWith')->willReturn([]);

		// Pattern without {user} placeholder: falls back to unscoped
		$iconfigNoUser = $this->createMock(IConfig::class);
		$iconfigNoUser->method('getAppValue')->willReturn('/mnt/nextcloud/data/');
		$searchNoUser = new AssetSearch($this->immich, new Config($iconfigNoUser, $this->createMock(ICrypto::class)), $root, $users, $caches, $shares);
		$searchNoUser->timeline('dan', null, 1, 4);
		$this->assertArrayNotHasKey('originalPath', $bodies[0], 'no {user} placeholder falls back to unscoped');

		// Pattern without trailing slash: ensures trailing slash is appended
		$iconfigSlash = $this->createMock(IConfig::class);
		$iconfigSlash->method('getAppValue')->willReturn('/mnt/nextcloud/{user}');
		$searchSlash = new AssetSearch($this->immich, new Config($iconfigSlash, $this->createMock(ICrypto::class)), $root, $users, $caches, $shares);
		$searchSlash->timeline('charlie', null, 1, 4);
		$this->assertSame('/mnt/nextcloud/charlie/', $bodies[1]['originalPath'], 'trailing slash is ensured');
	}

	public function testVisibleItemParsesStillWithoutVisibilityAttribute(): void {
		$vidId = '33333333-3333-4333-8333-333333333333';
		$stillName = "glimpse-frame_{$vidId}_15000.jpg";

		$this->immich->method('json')->willReturnCallback(function ($m, $e) use ($vidId) {
			if ($e === '/assets/' . $vidId) {
				return $this->asset($vidId, '/mnt/nextcloud/alice/Photos/beach.jpg', ['type' => 'VIDEO']);
			}
			return [];
		});

		$stillAsset = [
			'id' => 'still-1',
			'originalFileName' => $stillName,
		];

		$item = $this->search->visibleItem('alice', $stillAsset, true, true);
		$this->assertNotNull($item);
		$this->assertSame(10, $item['fileId']);
		$this->assertEquals(15.0, $item['at']);
		$this->assertSame('still-1', $item['thumbId']);
	}

	public function testSimilarSearchSuppressesSourceVideoMatchedViaStill(): void {
		$vidId = '33333333-3333-4333-8333-333333333333';
		$stillName = "glimpse-frame_{$vidId}_15000.jpg";

		$this->immich->method('json')->willReturnCallback(function ($m, $e) use ($vidId, $stillName) {
			if ($e === '/assets/' . $vidId) {
				return $this->asset($vidId, '/mnt/nextcloud/alice/Photos/beach.jpg', ['type' => 'VIDEO']);
			}
			if ($e === '/search/smart') {
				return ['assets' => ['items' => [
					['id' => 's1', 'originalFileName' => $stillName],
					$this->asset('a2', '/mnt/nextcloud/alice/Private/secret.jpg'),
				], 'nextPage' => null]];
			}
			return [];
		});

		$res = $this->search->search('alice', '', 1, 10, '', '', $vidId);
		$items = $res['items'];

		$this->assertCount(1, $items);
		$this->assertSame(11, $items[0]['fileId']);
	}

	public function testOnlyFilesKeepsPagingPastEmptyCallsUntilTheClientHasThemAll(): void {
		$calls = 0;
		$this->immich->method('json')->willReturnCallback(function ($m, $e, $b) use (&$calls) {
			$calls++;
			return ['assets' => [
				'items' => [$this->asset('a1', '/mnt/nextcloud/alice/Photos/beach.jpg')],
				'nextPage' => $calls + 1,
			]];
		});

		// File 11 not in these pages: the rest of the set can be further back, paging goes on
		$res = $this->search->timeline('alice', null, 1, 4, '', null, '', [11 => true]);
		$this->assertSame([], $res['items']);
		$this->assertNotNull($res['nextPage']);
		$this->assertSame(10, $calls, 'probes up to MAX_PAGES_PER_CALL_FILTERED pages per call');

		// The client already shows the one file of the set: nothing more to look for
		$calls = 0;
		$res = $this->search->timeline('alice', null, 11, 4, '', null, '', [11 => true], 1);
		$this->assertNull($res['nextPage']);
		$this->assertSame(0, $calls);
	}

	public function testTimelineOnlyFilesCompletesEvenOnSubsequentPages(): void {
		$this->immich->method('json')->willReturnCallback(function ($m, $e, $b) {
			return ['assets' => [
				'items' => [$this->asset('a2', '/mnt/nextcloud/alice/Private/secret.jpg')],
				'nextPage' => 12,
			]];
		});

		// Page cursor is 5 (subsequent page); file 11 is the only target file
		$res = $this->search->timeline('alice', null, 5, 4, '', null, '', [11 => true]);
		$this->assertCount(1, $res['items']);
		$this->assertNull($res['nextPage'], 'all files in onlyFiles found, ends with nextPage null even on subsequent pages');
	}

	public function testWarmUpRunsOnceEveryMinute(): void {
		$stored = null;
		$cache = $this->createMock(ICache::class);
		$cache->expects($this->once())
			->method('set')
			->with('last', 1, 60)
			->willReturnCallback(function ($k, $v) use (&$stored) {
				$stored = $v;
				return true;
			});
		$cache->method('get')
			->with('last')
			->willReturnCallback(function () use (&$stored) {
				return $stored;
			});

		$caches = $this->createMock(ICacheFactory::class);
		$caches->method('createDistributed')->willReturn($cache);

		$immich = $this->createMock(ImmichClient::class);
		$immich->expects($this->once())
			->method('json')
			->with('POST', '/search/smart', ['query' => 'photo', 'page' => 1, 'size' => 1])
			->willReturn(['assets' => []]);

		$search = new AssetSearch(
			$immich,
			new Config($this->createMock(IConfig::class), $this->createMock(ICrypto::class)),
			$this->createMock(IRootFolder::class),
			$this->createMock(IUserManager::class),
			$caches,
			$this->createMock(IShareManager::class),
		);

		// First call: cache empty, sets 'last' with TTL 60, calls Immich once, returns true
		$this->assertTrue($search->warmUp());

		// Second call: 'last' is set, returns false, makes no Immich call
		$this->assertFalse($search->warmUp());
	}

	/** A day is a local day: Immich gets a wider window, the items are cut exactly. */
	public function testDateRangeIsCutByLocalDay(): void {
		$body = null;
		$this->immich->method('json')->willReturnCallback(function ($m, $e, $b) use (&$body) {
			$body = $b;
			return ['assets' => ['items' => [
				$this->asset('a1', '/mnt/nextcloud/alice/Photos/beach.jpg', ['localDateTime' => '2025-09-24T00:10:00.000Z']),
				$this->asset('a2', '/mnt/nextcloud/alice/Private/secret.jpg', ['localDateTime' => '2025-09-25T00:10:00.000Z']),
			], 'nextPage' => null]];
		});
		$res = $this->search->search('alice', 'beach', 1, 4, '', '', '', null, 0, '2025-09-24', '2025-09-24');
		$this->assertSame(['a1'], array_column($res['items'], 'id'));
		$this->assertSame('2025-09-23T10:00:00.000Z', $body['takenAfter']);
		$this->assertSame('2025-09-25T13:59:59.999Z', $body['takenBefore']);
		$this->assertArrayNotHasKey('originalPath', $body, 'text search is ranked over everything');
	}

	public function testFiltersWithoutTextListNewestOfTheOwnFolder(): void {
		$this->immich->expects($this->once())->method('json')->with('POST', '/search/metadata', $this->callback(
			fn ($b) => $b['order'] === 'desc' && $b['originalPath'] === '/mnt/nextcloud/alice/' && !isset($b['ownPath'])
		))->willReturn(['assets' => ['items' => [], 'nextPage' => null]]);
		$this->search->search('alice', '', 1, 4, '', '', '', [10 => true]);
	}

	private function colored(string $id, string $path, array $rgb): array {
		return $this->asset($id, $path, ['thumbhash' => ColorRankTest::encode(12, 9, static fn () => $rgb)]);
	}

	public function testColourReordersTheTextHitsByWeight(): void {
		$this->immich->method('json')->willReturn(['assets' => ['items' => [
			$this->colored('a1', '/mnt/nextcloud/alice/Photos/beach.jpg', [30, 60, 220]),
			$this->colored('a2', '/mnt/nextcloud/alice/Private/secret.jpg', [220, 30, 30]),
		], 'nextPage' => null]]);
		$ids = fn (int $weight, string $q = 'x') => array_column($this->search->searchByColor('alice', 'e53935', $weight, $q, 1, 10)['items'], 'id');
		$this->assertSame(['a1', 'a2'], $ids(0), 'text only');
		$this->assertSame(['a2', 'a1'], $ids(100), 'colour only');
		$this->assertSame(['a2', 'a1'], $ids(0, ''), 'without text the weight does not matter');
	}

	public function testColourPagesDoNotRepeatAndAskImmichOnce(): void {
		$this->immich->expects($this->once())->method('json')->willReturn(['assets' => ['items' => [
			$this->colored('a1', '/mnt/nextcloud/alice/Photos/beach.jpg', [30, 60, 220]),
			$this->colored('a0', '/mnt/nextcloud/carol/x.jpg', [220, 30, 30]),
			$this->colored('a2', '/mnt/nextcloud/alice/Private/secret.jpg', [220, 30, 30]),
		], 'nextPage' => null]]);
		$first = $this->search->searchByColor('alice', 'e53935', 100, 'x', 1, 1);
		$this->assertSame(['a2'], array_column($first['items'], 'id'), 'not carol\'s');
		$second = $this->search->searchByColor('alice', 'e53935', 100, 'x', $first['nextPage'], 1);
		$this->assertSame(['a1'], array_column($second['items'], 'id'));
		$this->assertNull($second['nextPage']);
	}

	public function testColourOrderIsCheckedForEachUser(): void {
		$this->immich->method('json')->willReturn(['assets' => ['items' => [
			$this->colored('a2', '/mnt/nextcloud/alice/Private/secret.jpg', [220, 30, 30]),
		], 'nextPage' => null]]);
		$this->search->searchByColor('alice', 'e53935', 50, 'x', 1, 10);
		$this->assertSame([], $this->search->searchByColor('bob', 'e53935', 50, 'x', 1, 10)['items']);
	}

	public function testColourKeepsScenesForVideos(): void {
		$this->immichWithVideo([
			$this->colored('p1', '/mnt/nextcloud/alice/Private/secret.jpg', [220, 30, 30]),
			$this->still(self::STILL, self::VIDEO, 30500) + ['thumbhash' => ColorRankTest::encode(12, 9, static fn () => [220, 30, 30])],
			$this->colored(self::VIDEO, '/mnt/nextcloud/alice/Photos/beach.jpg', [30, 60, 220]) + [],
		]);
		$res = $this->search->searchByColor('alice', 'e53935', 100, 'dog', 1, 10, '', 'VIDEO');
		$this->assertCount(1, $res['items'], 'the video once, no photo');
		$this->assertSame(30.5, $res['items'][0]['at'], 'at its most fitting moment');
	}

	public function testASetIsRankedByItselfInsteadOfPaging(): void {
		$this->immich->expects($this->never())->method('json');
		$this->ranked = [
			$this->asset('x', '/mnt/nextcloud/carol/x.jpg'),
			$this->asset('a1', '/mnt/nextcloud/alice/Photos/beach.jpg'),
			$this->asset('a1', '/mnt/nextcloud/alice/Photos/beach.jpg'),
			$this->asset('a2', '/mnt/nextcloud/alice/Private/secret.jpg', ['localDateTime' => '2019-01-01T10:00:00.000Z']),
		];
		$files = [10 => true, 11 => true];
		$first = $this->search->search('alice', 'beach', 1, 1, '', '', '', $files);
		$this->assertSame([10], array_column($first['items'], 'fileId'));
		$next = $this->search->search('alice', 'beach', $first['nextPage'], 1, '', '', '', $files, 1);
		$this->assertSame([11], array_column($next['items'], 'fileId'), 'the next page goes on where the first ended');
		$this->assertNull($next['nextPage']);
		$dated = $this->search->search('alice', 'beach', 1, 60, '', '', '', $files, 0, '2019-01-01', '2019-12-31');
		$this->assertSame([11], array_column($dated['items'], 'fileId'));
	}

	public function testRankingASetDoesNotWidenIt(): void {
		$this->ranked = [$this->asset('a2', '/mnt/nextcloud/alice/Private/secret.jpg')];
		$this->assertSame([], $this->search->search('alice', 'beach', 1, 60, '', '', '', [10 => true])['items']);
		$this->assertSame([], $this->search->search('bob', 'beach', 1, 60, '', '', '', [11 => true])['items'], 'permissions still count');
	}
}
