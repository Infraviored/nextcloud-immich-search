<?php

/**
 * SPDX-FileCopyrightText: 2026 Florian Schneider
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Glimpse\Service;

/**
 * How much of a picture has a colour, judged from Immich's ThumbHash (Evan Wallace's format,
 * https://evanw.github.io/thumbhash/): a few cosine coefficients of luma and two chroma
 * channels. It is decoded to a small grid and compared in OKLab, so no thumbnail has to be
 * loaded and Immich's database is not needed. Pure: no dependencies, no state beyond tables.
 */
class ColorRank {
	public const GRID = 8;
	/** Share of the cells that make a picture's score: a colour need not fill the whole frame. */
	private const BEST = 0.35;
	/** OKLab chroma below this is black, white or grey. */
	private const NEUTRAL = 0.05;

	/** @var ?list<list<float>> cos(pi / GRID * (cell + 0.5) * frequency) */
	private static ?array $cos = null;
	/** @var list<float> linear light of each 8-bit sRGB value */
	private static array $linear = [];

	/**
	 * @param string $rgb "rrggbb"
	 * @param ?string $thumbhash base64, as in Immich's asset responses
	 * @return float 0..1; 0 without a usable hash
	 */
	public static function score(?string $thumbhash, string $rgb): float {
		return self::scorer($rgb)($thumbhash);
	}

	/** @return \Closure(?string): float score() for one colour, to be used on many pictures */
	public static function scorer(string $rgb): \Closure {
		[$tl, $ta, $tb] = self::oklab(...array_map('hexdec', str_split($rgb, 2)));
		$tc = sqrt($ta * $ta + $tb * $tb);
		$th = atan2($tb, $ta);
		$neutral = $tc < self::NEUTRAL;
		$best = (int)ceil(self::GRID * self::GRID * self::BEST);
		return static function (?string $thumbhash) use ($tl, $tc, $th, $neutral, $best): float {
			$cells = self::grid($thumbhash);
			if ($cells === null) {
				return 0.0;
			}
			$scores = [];
			foreach ($cells as [$r, $g, $b]) {
				[$l, $a, $bb] = self::oklab($r, $g, $b);
				$c = sqrt($a * $a + $bb * $bb);
				if ($neutral) {
					// black, white, grey: the lightness, and as little colour as possible
					$scores[] = max(0.0, 1 - abs($l - $tl) / 0.45) * max(0.0, 1 - $c / 0.12);
					continue;
				}
				$dh = abs(atan2($bb, $a) - $th);
				if ($dh > M_PI) {
					$dh = 2 * M_PI - $dh;
				}
				// Hue first. Chroma so that greys do not count (their hue is noise; blurred hashes
				// are paler than the picture, hence 0.6). Lightness tells brown from orange.
				$scores[] = max(0.0, 1 - $dh / (M_PI / 3)) * min(1.0, $c / (0.6 * $tc))
					* (0.4 + 0.6 * max(0.0, 1 - abs($l - $tl) / 0.45));
			}
			rsort($scores);
			return array_sum(array_slice($scores, 0, $best)) / $best;
		};
	}

	/**
	 * The picture as GRID x GRID sRGB colours, row by row.
	 *
	 * @return ?list<array{0: int, 1: int, 2: int}> null if this is no ThumbHash
	 */
	public static function grid(?string $thumbhash): ?array {
		$raw = $thumbhash === null || $thumbhash === '' ? false : base64_decode($thumbhash, true);
		if ($raw === false || strlen($raw) < 5) {
			return null;
		}
		$hash = array_values(unpack('C*', $raw));
		$h24 = $hash[0] | ($hash[1] << 8) | ($hash[2] << 16);
		$h16 = $hash[3] | ($hash[4] << 8);
		$lDc = ($h24 & 63) / 63;
		$pDc = (($h24 >> 6) & 63) / 31.5 - 1;
		$qDc = (($h24 >> 12) & 63) / 31.5 - 1;
		$lScale = (($h24 >> 18) & 31) / 31;
		$hasAlpha = $h24 >> 23;
		$pScale = (($h16 >> 3) & 63) / 63;
		$qScale = (($h16 >> 9) & 63) / 63;
		$landscape = $h16 >> 15;
		$full = $hasAlpha ? 5 : 7;
		$lx = max(3, $landscape ? $full : $h16 & 7);
		$ly = max(3, $landscape ? $h16 & 7 : $full);

		// The varying part: 4 bits per coefficient, L then P then Q (alpha, which follows, is not needed)
		$start = $hasAlpha ? 6 : 5;
		$index = 0;
		$short = false;
		$channel = static function (int $nx, int $ny, float $scale) use ($hash, $start, &$index, &$short): array {
			$ac = [];
			for ($cy = 0; $cy < $ny; $cy++) {
				for ($cx = $cy ? 0 : 1; $cx * $ny < $nx * ($ny - $cy); $cx++) {
					$byte = $hash[$start + ($index >> 1)] ?? null;
					if ($byte === null) {
						$short = true;
						return [];
					}
					$ac[] = [$cx, $cy, (((($byte >> (($index++ & 1) << 2)) & 15) / 7.5) - 1) * $scale * 2];
				}
			}
			return $ac;
		};
		$l = $channel($lx, $ly, $lScale);
		$p = $channel(3, 3, $pScale * 1.25);
		$q = $channel(3, 3, $qScale * 1.25);
		if ($short) {
			return null;
		}

		$cos = self::$cos ??= array_map(static fn (int $i) => array_map(
			static fn (int $f) => cos(M_PI / self::GRID * ($i + 0.5) * $f), range(0, 7)), range(0, self::GRID - 1));
		$cells = [];
		for ($y = 0; $y < self::GRID; $y++) {
			$fy = $cos[$y];
			for ($x = 0; $x < self::GRID; $x++) {
				$fx = $cos[$x];
				$lum = $lDc;
				foreach ($l as [$cx, $cy, $v]) {
					$lum += $v * $fx[$cx] * $fy[$cy];
				}
				$pp = $pDc;
				foreach ($p as [$cx, $cy, $v]) {
					$pp += $v * $fx[$cx] * $fy[$cy];
				}
				$qq = $qDc;
				foreach ($q as [$cx, $cy, $v]) {
					$qq += $v * $fx[$cx] * $fy[$cy];
				}
				$b = $lum - 2 / 3 * $pp;
				$r = (3 * $lum - $b + $qq) / 2;
				$g = $r - $qq;
				$cells[] = [
					(int)(255 * ($r < 0 ? 0 : ($r > 1 ? 1 : $r))),
					(int)(255 * ($g < 0 ? 0 : ($g > 1 ? 1 : $g))),
					(int)(255 * ($b < 0 ? 0 : ($b > 1 ? 1 : $b))),
				];
			}
		}
		return $cells;
	}

	/** @return array{0: float, 1: float, 2: float} Björn Ottosson's OKLab of an 8-bit sRGB colour */
	public static function oklab(int $r, int $g, int $b): array {
		if (self::$linear === []) {
			for ($i = 0; $i < 256; $i++) {
				$v = $i / 255;
				self::$linear[] = $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
			}
		}
		$r = self::$linear[$r];
		$g = self::$linear[$g];
		$b = self::$linear[$b];
		$l = (0.4122214708 * $r + 0.5363325363 * $g + 0.0514459929 * $b) ** (1 / 3);
		$m = (0.2119034982 * $r + 0.6806995451 * $g + 0.1073969566 * $b) ** (1 / 3);
		$s = (0.0883024619 * $r + 0.2817188376 * $g + 0.6299787005 * $b) ** (1 / 3);
		return [
			0.2104542553 * $l + 0.7936177850 * $m - 0.0040720468 * $s,
			1.9779984951 * $l - 2.4285922050 * $m + 0.4505937099 * $s,
			0.0259040371 * $l + 0.7827717662 * $m - 0.8086757660 * $s,
		];
	}
}
