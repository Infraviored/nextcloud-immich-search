<?php

/**
 * SPDX-FileCopyrightText: 2026 Florian Schneider
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Glimpse\Tests\Unit\Controller;

use OCA\Glimpse\Controller\ApiController;
use OCA\Glimpse\Service\AssetSearch;
use OCA\Glimpse\Service\Config;
use OCA\Glimpse\Service\ImmichClient;
use OCA\Glimpse\Service\ImmichException;
use OCA\Glimpse\Service\PeopleIndex;
use OCA\Glimpse\Service\PeopleNames;
use OCA\Glimpse\Service\PrivateArea;
use OCA\Glimpse\Service\SensitiveContent;
use OCA\Glimpse\Service\TagFilter;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SearchUnknownPersonTest extends TestCase {
	private const KNOWN = '11111111-1111-4111-8111-111111111111';
	private const UNKNOWN = '22222222-2222-4222-8222-222222222222';

	private function api(): ApiController {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('u');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$config = $this->createMock(Config::class);
		$config->method('isConfigured')->willReturn(true);
		$search = $this->createMock(AssetSearch::class);
		$search->method('search')->willThrowException(new ImmichException('Immich said no', 502));
		$people = $this->createMock(PeopleIndex::class);
		$people->method('forUser')->willReturn(['people' => [self::KNOWN => []]]);
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);
		return new ApiController($this->createMock(IRequest::class), $session, $config, $search,
			$this->createMock(PeopleNames::class), $this->createMock(PrivateArea::class), $this->createMock(SensitiveContent::class),
			$this->createMock(ImmichClient::class), $this->createMock(TagFilter::class), $l, $this->createMock(LoggerInterface::class),
			people: $people);
	}

	public function testUnknownPersonIsNotFoundRatherThanABrokenServer(): void {
		$res = $this->api()->search(person: self::UNKNOWN);
		$this->assertSame(404, $res->getStatus());
		$this->assertSame(['error' => 'Person not found'], $res->getData());
		$this->assertSame(502, $this->api()->search(person: self::KNOWN)->getStatus(), 'a real failure stays one');
	}
}
