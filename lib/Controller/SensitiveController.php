<?php

/**
 * SPDX-FileCopyrightText: 2026 Florian Schneider
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Glimpse\Controller;

use OCA\Glimpse\AppInfo\Application;
use OCA\Glimpse\BackgroundJob\RebuildSensitive;
use OCA\Glimpse\Service\SensitiveContent;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\BackgroundJob\IJobList;
use OCP\IRequest;
use OCP\IUserSession;

/** The user's sensitive content: terms with their limits, marking pictures by hand, recomputing. */
class SensitiveController extends Controller {
	private const REVIEW_PAGE = 120;

	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private SensitiveContent $sensitive,
		private IJobList $jobs,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function status(): JSONResponse {
		$uid = $this->uid();
		if (!$this->sensitive->isEnabled($uid)) {
			return new JSONResponse([
				'available' => $this->sensitive->isAvailable(),
				'enabled' => false,
				'invitations' => $this->sensitive->invitationsForUser($uid),
			]);
		}
		return new JSONResponse(['available' => true, 'enabled' => true, 'queued' => $this->queued($uid)] + $this->sensitive->status($uid));
	}

	/**
	 * @param array<string, ?bool> $marks fileId => true (sensitive), false (not), null (back to
	 *                                    what the terms say)
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 300, period: 60)]
	public function mark(array $marks = []): JSONResponse {
		$uid = $this->uid();
		if (!$this->sensitive->isEnabled($uid)) {
			return new JSONResponse(['error' => 'off'], Http::STATUS_CONFLICT);
		}
		// At once, no build: a file's own mark counts right away; what the model learns from it
		// follows with the next build (sorting asks for one, or the hourly job)
		$res = $this->sensitive->mark($uid, $marks);
		if (!$this->queued($uid)) {
			$this->jobs->add(RebuildSensitive::class, ['uid' => $uid]);
		}
		// Objects also when empty (none of the files was the user's): [] would not decode as a map
		return new JSONResponse(['previous' => (object)$res['previous'], 'sensitive' => (object)$res['sensitive']]);
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 300)]
	public function rebuild(): JSONResponse {
		return $this->rebuilt($this->uid());
	}

	/**
	 * "Up to here": $q counts as sensitive down to the picture $assetId (its Immich id; for a
	 * video found through a still, the still's).
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 300)]
	public function setTerm(string $q = '', string $assetId = ''): JSONResponse {
		$uid = $this->uid();
		if (!$this->sensitive->isEnabled($uid)) {
			return new JSONResponse(['error' => 'off'], Http::STATUS_CONFLICT);
		}
		try {
			$this->sensitive->setTerm($uid, $q, $assetId);
		} catch (\DomainException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		return $this->rebuilt($uid);
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 300)]
	public function removeTerm(string $q = ''): JSONResponse {
		$uid = $this->uid();
		if (!$this->sensitive->isEnabled($uid)) {
			return new JSONResponse(['error' => 'off'], Http::STATUS_CONFLICT);
		}
		try {
			$this->sensitive->removeTerm($uid, $q);
		} catch (\DomainException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		return $this->rebuilt($uid);
	}

	/**
	 * One page of the review (training the filter): $side hidden or visible (sorted by $q if
	 * given). $page is where the previous answer said the next page starts.
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 300, period: 60)]
	public function review(string $side = 'hidden', string $q = '', int $page = 0): JSONResponse {
		$uid = $this->uid();
		if (!$this->sensitive->isEnabled($uid)) {
			return new JSONResponse(['error' => 'off'], Http::STATUS_CONFLICT);
		}
		if (!in_array($side, SensitiveContent::SIDES, true)) {
			return new JSONResponse(['error' => 'side'], Http::STATUS_BAD_REQUEST);
		}
		return new JSONResponse($this->sensitive->review($uid, $side, $q, $page, self::REVIEW_PAGE));
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 300)]
	public function inviteMember(string $uid = '', string $role = 'editor'): JSONResponse {
		$actingUid = $this->uid();
		if (!$this->sensitive->isEnabled($actingUid)) {
			return new JSONResponse(['error' => 'off'], Http::STATUS_CONFLICT);
		}
		try {
			$this->sensitive->inviteMember($actingUid, $uid, $role);
		} catch (\DomainException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		return $this->status();
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 300)]
	public function updateMemberRole(string $memberUid = '', string $role = 'editor'): JSONResponse {
		$actingUid = $this->uid();
		if (!$this->sensitive->isEnabled($actingUid)) {
			return new JSONResponse(['error' => 'off'], Http::STATUS_CONFLICT);
		}
		try {
			$this->sensitive->updateMemberRole($actingUid, $memberUid, $role);
		} catch (\DomainException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		return $this->status();
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 300)]
	public function removeMember(string $memberUid = ''): JSONResponse {
		$actingUid = $this->uid();
		if (!$this->sensitive->isEnabled($actingUid)) {
			return new JSONResponse(['error' => 'off'], Http::STATUS_CONFLICT);
		}
		try {
			$this->sensitive->removeMember($actingUid, $memberUid);
		} catch (\DomainException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		return $this->status();
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 300)]
	public function leaveFilter(): JSONResponse {
		$actingUid = $this->uid();
		if (!$this->sensitive->isEnabled($actingUid)) {
			return new JSONResponse(['error' => 'off'], Http::STATUS_CONFLICT);
		}
		try {
			$this->sensitive->leaveFilter($actingUid);
		} catch (\DomainException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		return $this->status();
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 300)]
	public function switchFilter(string $filterId = '', string $id = ''): JSONResponse {
		$actingUid = $this->uid();
		if (!$this->sensitive->isEnabled($actingUid)) {
			return new JSONResponse(['error' => 'off'], Http::STATUS_CONFLICT);
		}
		$target = $filterId !== '' ? $filterId : $id;
		try {
			$this->sensitive->switchFilter($actingUid, $target);
		} catch (\DomainException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		return $this->status();
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 300)]
	public function acceptInvitation(string $id = ''): JSONResponse {
		$actingUid = $this->uid();
		try {
			$this->sensitive->acceptInvitation($actingUid, $id);
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		return $this->status();
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 300)]
	public function declineInvitation(string $id = ''): JSONResponse {
		$actingUid = $this->uid();
		try {
			$this->sensitive->declineInvitation($actingUid, $id);
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		return $this->status();
	}

	private function rebuilt(string $uid): JSONResponse {
		if (!$this->sensitive->isEnabled($uid)) {
			return new JSONResponse(['error' => 'off'], Http::STATUS_CONFLICT);
		}
		try {
			$this->sensitive->rebuild($uid);
		} catch (\Throwable) {
			// The error is in the status
		}
		return new JSONResponse(['available' => true, 'enabled' => true, 'queued' => false] + $this->sensitive->status($uid));
	}

	private function queued(string $uid): bool {
		return $this->jobs->has(RebuildSensitive::class, ['uid' => $uid]);
	}

	private function uid(): string {
		return $this->userSession->getUser()?->getUID() ?? throw new \RuntimeException('Not logged in');
	}
}
