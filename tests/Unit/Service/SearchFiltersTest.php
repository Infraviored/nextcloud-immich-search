<?php

/**
 * SPDX-FileCopyrightText: 2026 Florian Schneider
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Glimpse\Tests\Unit\Service;

use OCA\Glimpse\Service\ImmichException;
use OCA\Glimpse\Service\SearchFilters;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

class SearchFiltersTest extends TestCase {
	private function parse(string ...$args): SearchFilters {
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);
		return SearchFilters::parse($l, ...array_pad($args, 6, ''));
	}

	public function testDefaults(): void {
		$f = $this->parse();
		$this->assertFalse($f->any());
		$this->assertSame(50, $f->colorWeight);
		$this->assertTrue($this->parse('2025-01-01')->any());
		$this->assertSame('e53935', $this->parse('', '', '', '', 'E53935', '0')->color);
		$this->assertSame(0, $this->parse('', '', '', '', 'e53935', '0')->colorWeight);
	}

	public function testInvalidValuesAre400(): void {
		$bad = [['2025-02-30'], ['yesterday'], ['', '2025-1-1'], ['2025-02-02', '2025-02-01'], ['', '', 'berlin'],
			['', '', '', 'yes'], ['', '', '', '', '#ff0000'], ['', '', '', '', '', '101'], ['', '', '', '', '', '-1']];
		foreach ($bad as $args) {
			try {
				$this->parse(...$args);
				$this->fail('accepted ' . json_encode($args));
			} catch (ImmichException $e) {
				$this->assertSame(400, $e->getCode());
				$this->assertNotSame('', $e->getMessage());
			}
		}
	}
}
