<?php

/**
 * SPDX-FileCopyrightText: 2026 Florian Schneider
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Glimpse\Tests\Unit\Service;

use OCA\Glimpse\Service\ColorRank;
use PHPUnit\Framework\TestCase;

class ColorRankTest extends TestCase {
	/** Evan Wallace's rgbaToThumbHash for opaque pictures, to have hashes of known pictures. */
	public static function encode(int $w, int $h, callable $pixel): string {
		$ls = $ps = $qs = [];
		for ($y = 0; $y < $h; $y++) {
			for ($x = 0; $x < $w; $x++) {
				[$r, $g, $b] = $pixel($x, $y);
				$ls[] = ($r + $g + $b) / 3 / 255;
				$ps[] = (($r + $g) / 2 - $b) / 255;
				$qs[] = ($r - $g) / 255;
			}
		}
		$channel = static function (array $c, int $nx, int $ny) use ($w, $h): array {
			$dc = 0;
			$ac = [];
			$scale = 0;
			for ($cy = 0; $cy < $ny; $cy++) {
				for ($cx = 0; $cx * $ny < $nx * ($ny - $cy); $cx++) {
					$f = 0;
					for ($y = 0; $y < $h; $y++) {
						for ($x = 0; $x < $w; $x++) {
							$f += $c[$x + $y * $w] * cos(M_PI / $w * $cx * ($x + 0.5)) * cos(M_PI / $h * $cy * ($y + 0.5));
						}
					}
					$f /= $w * $h;
					if ($cx || $cy) {
						$ac[] = $f;
						$scale = max($scale, abs($f));
					} else {
						$dc = $f;
					}
				}
			}
			return [$dc, $scale > 1e-9 ? array_map(static fn ($v) => 0.5 + 0.5 / $scale * $v, $ac) : array_fill(0, count($ac), 0.5), $scale > 1e-9 ? $scale : 0];
		};
		$landscape = $w > $h;
		$lx = max(1, (int)round(7 * $w / max($w, $h)));
		$ly = max(1, (int)round(7 * $h / max($w, $h)));
		[$lDc, $lAc, $lScale] = $channel($ls, max(3, $lx), max(3, $ly));
		[$pDc, $pAc, $pScale] = $channel($ps, 3, 3);
		[$qDc, $qAc, $qScale] = $channel($qs, 3, 3);
		$h24 = (int)round(63 * $lDc) | ((int)round(31.5 + 31.5 * $pDc) << 6) | ((int)round(31.5 + 31.5 * $qDc) << 12) | ((int)round(31 * $lScale) << 18);
		$h16 = ($landscape ? $ly : $lx) | ((int)round(63 * $pScale) << 3) | ((int)round(63 * $qScale) << 9) | ((int)$landscape << 15);
		$bytes = [$h24 & 255, ($h24 >> 8) & 255, $h24 >> 16, $h16 & 255, $h16 >> 8];
		$i = 0;
		foreach ([$lAc, $pAc, $qAc] as $ac) {
			foreach ($ac as $f) {
				$at = 5 + ($i >> 1);
				$bytes[$at] = ($bytes[$at] ?? 0) | ((int)round(15 * $f) << (($i++ & 1) << 2));
			}
		}
		return base64_encode(pack('C*', ...$bytes));
	}

	private static function solid(int $r, int $g, int $b): string {
		return self::encode(12, 9, static fn () => [$r, $g, $b]);
	}

	private function assertNear(array $expected, array $actual, int $delta = 16): void {
		foreach ($expected as $i => $v) {
			$this->assertEqualsWithDelta($v, $actual[$i], $delta, 'channel ' . $i . ' of ' . implode(',', $actual));
		}
	}

	/** The format's header: L = mean of RGB, P = yellow - blue, Q = red - green, no detail. */
	public function testKnownHeaderDecodesToItsAverageColour(): void {
		// r=1, g=0, b=0: L = 1/3, P = 0.5, Q = 1
		$h24 = 21 | (47 << 6) | (63 << 12);
		$hash = base64_encode(pack('C*', $h24 & 255, ($h24 >> 8) & 255, $h24 >> 16, 5, 0) . str_repeat("\x88", 20));
		foreach (ColorRank::grid($hash) as $cell) {
			$this->assertNear([255, 0, 0], $cell, 8);
		}
	}

	public function testRealHashFromTheFormatsDemo(): void {
		// The first example on evanw.github.io/thumbhash
		$cells = ColorRank::grid('1QcSHQRnh493V4dIh4eXh1h4kJUI');
		$this->assertCount(64, $cells);
	}

	public function testSolidColours(): void {
		foreach ([[200, 40, 40], [30, 130, 230], [240, 220, 60], [255, 255, 255], [0, 0, 0]] as $rgb) {
			foreach (ColorRank::grid(self::solid(...$rgb)) as $cell) {
				$this->assertNear($rgb, $cell);
			}
		}
	}

	public function testOrientationIsKept(): void {
		$cells = ColorRank::grid(self::encode(32, 20, static fn (int $x) => $x < 16 ? [220, 30, 30] : [30, 30, 220]));
		$this->assertGreaterThan($cells[0][2] + 60, $cells[0][0], 'left is red');
		$this->assertGreaterThan($cells[7][0] + 60, $cells[7][2], 'right is blue');
		$cells = ColorRank::grid(self::encode(20, 32, static fn (int $x, int $y) => $y < 16 ? [30, 200, 30] : [220, 30, 220]));
		$this->assertGreaterThan($cells[0][0] + 60, $cells[0][1], 'top is green');
		$this->assertGreaterThan($cells[56][1] + 60, $cells[56][0], 'bottom is magenta');
	}

	public function testRanksByHue(): void {
		$red = ColorRank::score(self::solid(220, 40, 40), 'e53935');
		$this->assertGreaterThan(0.7, $red);
		$this->assertLessThan(0.1, ColorRank::score(self::solid(30, 130, 230), 'e53935'));
		$this->assertLessThan(0.1, ColorRank::score(self::solid(128, 128, 128), 'e53935'), 'grey has no hue');
	}

	public function testAThirdOfThePictureIsEnough(): void {
		$part = self::encode(32, 24, static fn (int $x) => $x < 13 ? [30, 120, 220] : [120, 120, 120]);
		$this->assertGreaterThan(0.6, ColorRank::score($part, '1e88e5'));
	}

	public function testBrownAndOrangeDifferByLightness(): void {
		$brown = self::solid(121, 85, 72);
		$this->assertGreaterThan(ColorRank::score($brown, 'fb8c00'), ColorRank::score($brown, '795548'));
	}

	public function testNeutralsGoByLightness(): void {
		$white = self::solid(250, 250, 250);
		$black = self::solid(10, 10, 10);
		$this->assertGreaterThan(0.8, ColorRank::score($white, 'ffffff'));
		$this->assertLessThan(0.05, ColorRank::score($black, 'ffffff'));
		$this->assertGreaterThan(0.6, ColorRank::score($black, '000000'));
		$this->assertLessThan(0.1, ColorRank::score(self::solid(30, 130, 230), 'ffffff'));
	}

	public function testMissingOrBrokenHashScoresNothing(): void {
		foreach ([null, '', '!!', base64_encode('abc'), base64_encode("\x15\x07\x12\x1d\x04")] as $bad) {
			$this->assertSame(0.0, ColorRank::score($bad, 'e53935'));
		}
	}
}
