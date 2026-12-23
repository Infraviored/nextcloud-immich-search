<?php

/**
 * SPDX-FileCopyrightText: 2026 Florian Schneider
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Glimpse\Controller;

use OCA\Glimpse\AppInfo\Application;
use OCA\Glimpse\Service\FileInfo;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/** Details of one file, for the info sheet of the web and Android viewers. */
class InfoController extends Controller {
	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private FileInfo $info,
		private IL10N $l,
		private LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function get(int $fileId): JSONResponse {
		try {
			$uid = $this->userSession->getUser()?->getUID() ?? throw new \RuntimeException('Not logged in');
			$info = $this->info->get($uid, $fileId);
			return $info === null
				? new JSONResponse(['error' => $this->l->t('Not found')], Http::STATUS_NOT_FOUND)
				: new JSONResponse($info);
		} catch (\Throwable $e) {
			$this->logger->error('File info: ' . $e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
			return new JSONResponse(['error' => $this->l->t('Internal error')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
