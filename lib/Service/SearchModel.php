<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Florian Schneider
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Glimpse\Service;

use OCP\Http\Client\IClientService;

/** The model Immich searches with, and texts as it encodes them (to compare with its embeddings). */
class SearchModel {
	private ?string $name = null;

	public function __construct(
		private Config $config,
		private ImmichClient $immich,
		private IClientService $clients,
	) {
	}

	public function name(): string {
		if ($this->name === null) {
			$ml = $this->immich->json('GET', '/system-config')['machineLearning'] ?? [];
			if (!($ml['enabled'] ?? true) || !($ml['clip']['enabled'] ?? true)) {
				throw new \RuntimeException('Smart search is turned off in Immich');
			}
			$this->name = (string)($ml['clip']['modelName'] ?? '') ?: throw new \RuntimeException('Immich did not say which search model it uses');
		}
		return $this->name;
	}

	/** Immich's machine-learning service can be asked directly. */
	public function isAvailable(): bool {
		return rtrim((string)$this->config->get('ml_ping_url'), '/') !== '';
	}

	/** @return list<float> */
	public function embed(string $text, int $timeout = 120): array {
		if (!$this->isAvailable()) {
			throw new \RuntimeException('The address of Immich\'s machine-learning service is not set (Settings → Connection)');
		}
		$resp = $this->clients->newClient()->post(rtrim((string)$this->config->get('ml_ping_url'), '/') . '/predict', [
			'form_params' => ['entries' => json_encode(['clip' => ['textual' => ['modelName' => $this->name()]]]), 'text' => $text],
			'timeout' => $timeout,
			'nextcloud' => ['allow_local_address' => true],
		]);
		$clip = json_decode((string)$resp->getBody(), true)['clip'] ?? null;
		$vector = is_string($clip) ? json_decode($clip, true) : $clip;
		if (!is_array($vector) || $vector === []) {
			throw new \RuntimeException('The machine-learning service returned no vector');
		}
		return array_map('floatval', $vector);
	}
}
