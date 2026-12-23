<?php

/**
 * SPDX-FileCopyrightText: 2026 Florian Schneider
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Glimpse\Controller;

use OCA\Glimpse\AppInfo\Application;
use OCA\Glimpse\Service\AssetSearch;
use OCA\Glimpse\Service\Config;
use OCA\Glimpse\Service\Favorites;
use OCA\Glimpse\Service\HiddenFolders;
use OCA\Glimpse\Service\ImmichClient;
use OCA\Glimpse\Service\ImmichException;
use OCA\Glimpse\Service\PeopleIndex;
use OCA\Glimpse\Service\PeopleNames;
use OCA\Glimpse\Service\Places;
use OCA\Glimpse\Service\PrivateArea;
use OCA\Glimpse\Service\SearchFilters;
use OCA\Glimpse\Service\SensitiveContent;
use OCA\Glimpse\Service\TagFilter;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

class ApiController extends Controller {
	private const PAGE_SIZE = 100;
	private const IMAGE_CACHE_SECONDS = 86400;

	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private Config $config,
		private AssetSearch $search,
		private PeopleNames $names,
		private PrivateArea $privateArea,
		private SensitiveContent $sensitive,
		private ImmichClient $immich,
		private TagFilter $tagFilter,
		private IL10N $l,
		private LoggerInterface $logger,
		private ?HiddenFolders $hiddenFolders = null,
		private ?Favorites $favoriteFiles = null,
		private ?Places $places = null,
		private ?PeopleIndex $people = null,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * @param bool $literal take $q as it is; otherwise a person's name at its start or end
	 *                      becomes the person filter ("Tara beach" = Tara + "beach")
	 * @param string $tag id of a collaborative tag: only files with it. Alone, it lists them
	 *                    all, newest first, straight from Nextcloud.
	 * @param string $after first day, YYYY-MM-DD by local taken time
	 * @param string $before last day, inclusive
	 * @param string $place a key from places()
	 * @param string $favorites "1": only the user's Nextcloud favourites
	 * @param string $color "rrggbb": order by this colour
	 * @param string $colorWeight 0 (text only) to 100 (colour only), 50 if empty
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 300, period: 60)]
	public function search(string $q = '', int $page = 1, string $person = '', string $type = '', bool $literal = false, string $similar = '', string $tag = '', int $seen = 0,
		string $after = '', string $before = '', string $place = '', string $favorites = '', string $color = '', string $colorWeight = ''): Response {
		// How many results the client already has: with a filter set, the search ends once all are found
		$seen = max(0, $seen);
		$q = trim($q);
		return $this->guard(function () use ($q, $page, $person, $type, $literal, $similar, $tag, $seen, $after, $before, $place, $favorites, $color, $colorWeight) {
			$filters = SearchFilters::parse($this->l, $after, $before, $place, $favorites, $color, $colorWeight);
			if ($similar === '' && $q === '' && $person === '' && $tag === '' && !$filters->any()) {
				return new JSONResponse(['items' => [], 'nextPage' => null]);
			}
			$uid = $this->uid();
			if ($similar !== '') {
				// Only from a picture the user may see: its embedding says something about it.
				if (!$this->search->maySee($uid, $similar)) {
					throw new ImmichException($this->l->t('Not found'), Http::STATUS_NOT_FOUND);
				}
				$only = $this->restrict($uid, $tag, $type, $filters);
				return new JSONResponse($this->private($uid, $this->hits($uid, '', $page, '', $type, $similar, $only, $seen, $filters)) + ['person' => null]);
			}
			if ($q === '' && $person === '' && !$filters->any()) {
				try {
					$res = $this->tagFilter->items($uid, $tag, $type);
				} catch (\InvalidArgumentException) {
					throw new ImmichException($this->l->t('Tag not found'), Http::STATUS_NOT_FOUND);
				}
				return new JSONResponse($this->private($uid, ['items' => $res['items'], 'nextPage' => null]) + ['person' => null, 'truncated' => $res['truncated']]);
			}
			$only = $this->restrict($uid, $tag, $type, $filters);
			$resolved = null;
			// Private people while locked: not recognised by name, and nothing to show by id
			$hidden = $this->privateArea->hiddenPeople($uid);
			if ($person !== '' && in_array($person, $hidden, true)) {
				return new JSONResponse(['items' => [], 'nextPage' => null, 'person' => null]);
			}
			if ($person === '' && !$literal) {
				[$found, $rest] = $this->names->split($uid, $q);
				if ($found !== null && !in_array($found, $hidden, true)) {
					$resolved = ['id' => $found, 'name' => $this->names->visible($uid)[$found]['name'], 'rest' => $rest];
					[$person, $q] = [$found, $rest];
				}
			}
			// "Only sensitive": straight from the list instead of paging through everything
			$res = $person === '' && $tag === '' && !$filters->any() ? $this->sensitive->onlyPage($uid, $q, null, null, $type, $page, self::PAGE_SIZE) : null;
			return new JSONResponse($this->private($uid, $res ?? $this->knownPerson($uid, $person, fn () => $this->hits($uid, $q, $page, $person, $type, '', $only, $seen, $filters))) + ['person' => $resolved]);
		});
	}

	/** Places of the pictures the user may see, most pictures first. */
	#[NoAdminRequired]
	public function places(): Response {
		return $this->guard(fn () => new JSONResponse($this->places?->list($this->uid()) ?? []));
	}

	/**
	 * Immich rejects a person id it does not know, which would read as "Immich is broken".
	 * If the user has no such person, say so instead.
	 */
	private function knownPerson(string $uid, string $person, callable $fn): array {
		try {
			return $fn();
		} catch (ImmichException $e) {
			if ($person !== '' && $this->people !== null && !isset($this->people->forUser($uid)['people'][$person])) {
				throw new ImmichException($this->l->t('Person not found'), Http::STATUS_NOT_FOUND);
			}
			throw $e;
		}
	}

	private function hits(string $uid, string $q, int $page, string $person, string $type, string $similar, ?array $only, int $seen, SearchFilters $f): array {
		return $f->color === ''
			? $this->search->search($uid, $q, $page, self::PAGE_SIZE, $person, $type, $similar, $only, $seen, $f->after, $f->before)
			: $this->search->searchByColor($uid, $f->color, $f->colorWeight, $q, $page, self::PAGE_SIZE, $person, $type, $similar, $only, $seen, $f->after, $f->before);
	}

	/**
	 * @return ?array<int, true> the files to search in: those with the tag, the favourites, of
	 *                           the place, and with "only sensitive" those; null for all
	 */
	private function restrict(string $uid, string $tag, string $type, SearchFilters $filters): ?array {
		$sets = [];
		if (($only = $this->sensitive->onlyFiles($uid)) !== null) {
			$sets[] = $only;
		}
		$type = in_array($type, ['IMAGE', 'VIDEO'], true) ? $type : '';
		if ($tag !== '') {
			try {
				$sets[] = $this->tagFilter->mediaIds($uid, $tag, $type);
			} catch (\InvalidArgumentException) {
				throw new ImmichException($this->l->t('Tag not found'), Http::STATUS_NOT_FOUND);
			}
		}
		if ($filters->favorites) {
			$sets[] = $this->favoriteFiles?->mediaIds($uid, $type) ?? [];
		}
		if ($filters->place !== '') {
			$sets[] = $this->places?->fileIds($uid, $filters->place) ?? throw new ImmichException($this->l->t('Unknown place'), Http::STATUS_BAD_REQUEST);
		}
		if ($sets === []) {
			return null;
		}
		return count($sets) === 1 ? $sets[0] : array_intersect_key(...$sets);
	}

	/**
	 * Only for assets whose file the user can reach in Nextcloud.
	 * No CSRF check: loaded by <img> tags, which cannot send the request token. Read-only.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function thumbnail(string $id, string $size = 'thumbnail'): Response {
		if (!preg_match(AssetSearch::UUID, $id)) {
			return new JSONResponse(['error' => $this->l->t('Invalid ID')], Http::STATUS_BAD_REQUEST);
		}
		$size = $size === 'preview' ? 'preview' : 'thumbnail';
		return $this->guard(function () use ($id, $size) {
			if (!$this->search->maySee($this->uid(), $id)) {
				return new JSONResponse(['error' => $this->l->t('Not found')], Http::STATUS_NOT_FOUND);
			}
			$img = $this->immich->binary('/assets/' . $id . '/thumbnail?size=' . $size);
			$resp = new DataDisplayResponse($img['body'], Http::STATUS_OK, ['Content-Type' => $img['type']]);
			$resp->cacheFor(self::IMAGE_CACHE_SECONDS, false);
			return $resp;
		});
	}

	/**
	 * Lets Immich load its search model now (app or search opened), so the first search does
	 * not wait for it. The answer carries nothing; clients do not wait for it.
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	public function warmup(): JSONResponse {
		return $this->guard(function () {
			$this->uid();
			return new JSONResponse(['warming' => $this->search->warmUp()]);
		});
	}

	/** The Immich side of a Nextcloud file (Files app integration). */
	#[NoAdminRequired]
	public function assetForFile(int $fileId): JSONResponse {
		return $this->guard(function () use ($fileId) {
			$item = $this->search->assetForFile($this->uid(), $fileId);
			if ($item === null) {
				throw new ImmichException($this->l->t('Not found'), Http::STATUS_NOT_FOUND);
			}
			return new JSONResponse($item);
		});
	}

	/** Leave out what the user marked private, unless unlocked; sensitive pictures by their mode. */
	private function private(string $uid, array $res): array {
		$items = $this->privateArea->filter($uid, $res['items']);
		if ($this->hiddenFolders !== null) {
			$items = $this->hiddenFolders->filter($uid, $items);
		}
		$res['items'] = $this->sensitive->apply($uid, $items);
		return $res;
	}

	private function uid(): string {
		$uid = $this->userSession->getUser()?->getUID();
		if ($uid === null) {
			throw new ImmichException($this->l->t('Not logged in'), Http::STATUS_UNAUTHORIZED);
		}
		if (!$this->config->isConfigured()) {
			throw new ImmichException($this->l->t('Glimpse is not set up yet'), Http::STATUS_PRECONDITION_FAILED);
		}
		return $uid;
	}

	/** Turns ImmichException into a JSON error with its status; anything else is logged as a bug. */
	private function guard(callable $fn): Response {
		try {
			return $fn();
		} catch (ImmichException $e) {
			return new JSONResponse(['error' => $e->getMessage()], $e->getCode() ?: Http::STATUS_BAD_GATEWAY);
		} catch (\Throwable $e) {
			$this->logger->error('Glimpse failed: ' . $e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
			return new JSONResponse(['error' => $this->l->t('Internal error')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
