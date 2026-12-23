<?php

/**
 * SPDX-FileCopyrightText: 2026 Florian Schneider
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Glimpse\Service;

use OCP\AppFramework\Http;
use OCP\IL10N;

/** The optional filters of a search, checked. */
class SearchFilters {
	private function __construct(
		/** YYYY-MM-DD, inclusive, by local taken time; '' for open */
		public readonly string $after,
		public readonly string $before,
		/** A key from Places, '' for any */
		public readonly string $place,
		public readonly bool $favorites,
		/** "rrggbb", '' for none */
		public readonly string $color,
		/** 0 = text only, 100 = colour only */
		public readonly int $colorWeight,
	) {
	}

	/** @throws ImmichException with status 400 and a readable message */
	public static function parse(IL10N $l, string $after, string $before, string $place, string $favorites, string $color, string $colorWeight): self {
		$bad = static fn (string $message) => new ImmichException($message, Http::STATUS_BAD_REQUEST);
		foreach ([$after, $before] as $day) {
			if ($day !== '' && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]))) {
				throw $bad($l->t('Invalid date'));
			}
		}
		if ($after !== '' && $before !== '' && $after > $before) {
			throw $bad($l->t('The start date is after the end date'));
		}
		if ($place !== '' && !preg_match('/^[0-9a-f]{16}$/', $place)) {
			throw $bad($l->t('Unknown place'));
		}
		if (!in_array($favorites, ['', '0', '1'], true)) {
			throw $bad($l->t('Invalid favorites filter'));
		}
		if ($color !== '' && !preg_match('/^[0-9a-f]{6}$/i', $color)) {
			throw $bad($l->t('Invalid color'));
		}
		if ($colorWeight !== '' && (!preg_match('/^\d{1,3}$/', $colorWeight) || (int)$colorWeight > 100)) {
			throw $bad($l->t('Invalid color weight'));
		}
		return new self($after, $before, $place, $favorites === '1', strtolower($color), $colorWeight === '' ? 50 : (int)$colorWeight);
	}

	public function any(): bool {
		return $this->after !== '' || $this->before !== '' || $this->place !== '' || $this->favorites || $this->color !== '';
	}
}
