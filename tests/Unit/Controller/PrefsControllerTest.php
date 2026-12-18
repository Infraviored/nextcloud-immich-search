<?php

/**
 * SPDX-FileCopyrightText: 2026 Florian Schneider
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Glimpse\Tests\Unit\Controller;

use OCA\Glimpse\Controller\PrefsController;
use OCA\Glimpse\Service\IndexAdmin;
use OCA\Glimpse\Service\Permissions;
use OCA\Glimpse\Service\PrivateArea;
use OCA\Glimpse\Service\SensitiveContent;
use OCA\Glimpse\Service\UserPrefs;
use OCP\AppFramework\Http;
use OCP\BackgroundJob\IJobList;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PrefsControllerTest extends TestCase {
	private UserPrefs&MockObject $prefs;
	private SensitiveContent&MockObject $sensitive;
	private IUserSession&MockObject $userSession;

	protected function setUp(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('u');
		$this->userSession = $this->createMock(IUserSession::class);
		$this->userSession->method('getUser')->willReturn($user);
		$this->prefs = $this->createMock(UserPrefs::class);
		$this->sensitive = $this->createMock(SensitiveContent::class);
	}

	private function controller(): PrefsController {
		return new PrefsController(
			$this->createMock(IRequest::class),
			$this->userSession,
			$this->prefs,
			$this->createMock(IndexAdmin::class),
			$this->createMock(Permissions::class),
			$this->createMock(PrivateArea::class),
			$this->createMock(ISession::class),
			$this->sensitive,
			$this->createMock(IJobList::class),
		);
	}

	public function testSaveSensitiveFilterRejectsNonMemberWithForbidden(): void {
		$this->sensitive->method('roleInFilter')->with('u', 'victim')->willReturn('none');
		$this->prefs->expects($this->never())->method('setAll');

		$res = $this->controller()->save(['sensitive_filter' => 'victim']);
		$this->assertSame(Http::STATUS_FORBIDDEN, $res->getStatus());
		$this->assertSame(['error' => 'not a member of this filter'], $res->getData());
	}

	public function testSaveSensitiveFilterAllowsMember(): void {
		$this->sensitive->method('roleInFilter')->with('u', 'shared')->willReturn('editor');
		$this->sensitive->expects($this->once())->method('invalidateUserCache')->with('u');
		$this->prefs->expects($this->once())->method('setAll')->with('u', ['sensitive_filter' => 'shared']);
		$this->prefs->method('all')->with('u')->willReturn(['sensitive_filter' => 'shared']);

		$res = $this->controller()->save(['sensitive_filter' => 'shared']);
		$this->assertSame(Http::STATUS_OK, $res->getStatus());
	}

	public function testSaveSensitiveFilterAllowsResetToOwnUid(): void {
		$this->sensitive->expects($this->never())->method('roleInFilter');
		$this->sensitive->expects($this->once())->method('invalidateUserCache')->with('u');
		$this->prefs->expects($this->once())->method('setAll')->with('u', ['sensitive_filter' => 'u']);
		$this->prefs->method('all')->with('u')->willReturn(['sensitive_filter' => 'u']);

		$res = $this->controller()->save(['sensitive_filter' => 'u']);
		$this->assertSame(Http::STATUS_OK, $res->getStatus());
	}
}
