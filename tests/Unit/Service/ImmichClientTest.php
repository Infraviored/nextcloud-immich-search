<?php

/**
 * SPDX-FileCopyrightText: 2026 Florian Schneider
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Glimpse\Tests\Unit\Service;

use OCA\Glimpse\Service\Config;
use OCA\Glimpse\Service\ImmichClient;
use OCA\Glimpse\Service\ImmichException;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ImmichClientTest extends TestCase {
	private function client(int $status, string $body): ImmichClient {
		$resp = $this->createMock(IResponse::class);
		$resp->method('getStatusCode')->willReturn($status);
		$resp->method('getBody')->willReturn($body);
		$http = $this->createMock(IClient::class);
		$http->method('get')->willReturn($resp);
		$http->method('post')->willReturn($resp);
		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($http);
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);
		return new ImmichClient($this->createMock(Config::class), $service, $l, $this->createMock(LoggerInterface::class));
	}

	public static function answers(): array {
		return [
			'json' => [200, '{"a":1}', ['a' => 1]],
			'no content' => [204, '', []],
			'empty 200' => [200, '', []],
			'json scalar' => [200, 'true', []],
		];
	}

	#[DataProvider('answers')]
	public function testDecodes(int $status, string $body, array $expected): void {
		$this->assertSame($expected, $this->client($status, $body)->jsonWith('http://immich', 'k', 'POST', '/x'));
	}

	public function testAnswerThatIsNotJsonIsAnError(): void {
		$this->expectException(ImmichException::class);
		$this->client(200, '<html>Proxy login</html>')->jsonWith('http://immich', 'k', 'GET', '/search');
	}

	public static function transportErrors(): array {
		return [
			'model still loading' => ['cURL error 28: Operation timed out after 55001 milliseconds with 0 bytes received', 'Immich is taking too long to answer. Try again in a moment.'],
			'host does not answer' => ['cURL error 28: Connection timed out after 5000 milliseconds', 'Immich is not reachable'],
			'refused' => ['cURL error 7: Failed to connect to immich port 2283', 'Immich is not reachable'],
		];
	}

	#[DataProvider('transportErrors')]
	public function testTellsASlowAnswerFromNoConnection(string $curl, string $message): void {
		$http = $this->createMock(IClient::class);
		$http->expects($this->once())->method('post')
			->with($this->anything(), $this->callback(fn (array $o) => $o['timeout'] === ImmichClient::SEARCH_TIMEOUT))
			->willThrowException(new \RuntimeException($curl));
		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($http);
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);
		$client = new ImmichClient($this->createMock(Config::class), $service, $l, $this->createMock(LoggerInterface::class));
		$this->expectException(ImmichException::class);
		$this->expectExceptionMessage($message);
		$client->jsonWith('http://immich', 'k', 'POST', '/search/smart', [], ImmichClient::SEARCH_TIMEOUT);
	}

	public function testAllowsTheLocalAddressTheAdminSet(): void {
		$resp = $this->createMock(IResponse::class);
		$resp->method('getStatusCode')->willReturn(200);
		$resp->method('getBody')->willReturn('{}');
		$http = $this->createMock(IClient::class);
		$http->expects($this->once())->method('get')
			->with('http://192.168.178.2:2283/api/x', $this->callback(fn ($o) => ($o['nextcloud']['allow_local_address'] ?? false) === true))
			->willReturn($resp);
		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($http);
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);
		(new ImmichClient($this->createMock(Config::class), $service, $l, $this->createMock(LoggerInterface::class)))
			->jsonWith('http://192.168.178.2:2283', 'k', 'GET', '/x');
	}
}
