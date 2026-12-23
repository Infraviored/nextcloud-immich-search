<?php

/**
 * SPDX-FileCopyrightText: 2026 Florian Schneider
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

return [
	'routes' => [
		['name' => 'page#index',          'url' => '/',                          'verb' => 'GET'],
		// Deep links into the single-page app (reloads land on the same page)
		['name' => 'page#index',          'url' => '/people',                    'verb' => 'GET', 'postfix' => 'people'],
		['name' => 'page#index',          'url' => '/people/{id}',               'verb' => 'GET', 'postfix' => 'person'],
		['name' => 'page#index',          'url' => '/settings',                  'verb' => 'GET', 'postfix' => 'settings'],
		['name' => 'page#index',          'url' => '/settings/{section}',        'verb' => 'GET', 'postfix' => 'settingsSection'],
		['name' => 'page#index', 'url' => '/timeline', 'verb' => 'GET', 'postfix' => 'timeline'],
		['name' => 'page#index', 'url' => '/map', 'verb' => 'GET', 'postfix' => 'map'],
		['name' => 'page#index', 'url' => '/folders', 'verb' => 'GET', 'postfix' => 'folders'],
		['name' => 'page#index', 'url' => '/duplicates', 'verb' => 'GET', 'postfix' => 'duplicates'],
		['name' => 'page#index', 'url' => '/sensitive', 'verb' => 'GET', 'postfix' => 'sensitive'],

		['name' => 'api#search',          'url' => '/api/search',                'verb' => 'GET'],
		['name' => 'api#places', 'url' => '/api/places', 'verb' => 'GET'],
		['name' => 'api#warmup', 'url' => '/api/warmup', 'verb' => 'POST'],
		['name' => 'api#thumbnail',       'url' => '/api/assets/{id}/thumbnail', 'verb' => 'GET'],
		['name' => 'api#assetForFile', 'url' => '/api/files/{fileId}/asset', 'verb' => 'GET'],

		['name' => 'info#get', 'url' => '/api/files/{fileId}/info', 'verb' => 'GET'],

		['name' => 'browse#timeline', 'url' => '/api/timeline', 'verb' => 'GET'],
		['name' => 'browse#memories', 'url' => '/api/memories', 'verb' => 'GET'],
		['name' => 'browse#duplicates', 'url' => '/api/duplicates', 'verb' => 'GET'],
		['name' => 'browse#dismissDuplicate', 'url' => '/api/duplicates/{id}', 'verb' => 'DELETE'],
		['name' => 'browse#folder', 'url' => '/api/folder', 'verb' => 'GET'],
		['name' => 'browse#items', 'url' => '/api/items', 'verb' => 'GET'],
		['name' => 'browse#map', 'url' => '/api/map', 'verb' => 'GET'],
		['name' => 'browse#tile', 'url' => '/api/tiles/{z}/{x}/{y}', 'verb' => 'GET'],

		['name' => 'people#index',        'url' => '/api/people',                'verb' => 'GET'],
		['name' => 'people#face',         'url' => '/api/people/{id}/face',      'verb' => 'GET'],
		['name' => 'people#samples', 'url' => '/api/people/{id}/samples', 'verb' => 'GET'],
		['name' => 'people#update',       'url' => '/api/people/{id}',           'verb' => 'PUT'],
		['name' => 'people#merge',        'url' => '/api/people/{id}/merge',     'verb' => 'POST'],
		['name' => 'people#moveFaces', 'url' => '/api/people/{id}/move-faces', 'verb' => 'POST'],
		['name' => 'people#faces', 'url' => '/api/assets/{assetId}/faces', 'verb' => 'GET'],
		['name' => 'people#reassignFace', 'url' => '/api/faces/{faceId}', 'verb' => 'PUT'],
		['name' => 'people#deleteFace', 'url' => '/api/faces/{faceId}', 'verb' => 'DELETE'],

		['name' => 'files#transfer',      'url' => '/api/files/transfer',        'verb' => 'POST'],
		['name' => 'files#undo', 'url' => '/api/files/undo', 'verb' => 'POST'],
		['name' => 'files#favorite', 'url' => '/api/files/favorite', 'verb' => 'POST'],
		['name' => 'files#delete', 'url' => '/api/files/delete', 'verb' => 'POST'],
		['name' => 'files#tags', 'url' => '/api/tags', 'verb' => 'GET'],
		['name' => 'files#tag', 'url' => '/api/files/tag', 'verb' => 'POST'],
		['name' => 'files#zip', 'url' => '/api/files/zip', 'verb' => 'POST'],

		['name' => 'settings#save',       'url' => '/api/settings',              'verb' => 'PUT'],
		['name' => 'settings#test',       'url' => '/api/settings/test',         'verb' => 'POST'],
		['name' => 'prefs#get', 'url' => '/api/prefs', 'verb' => 'GET'],
		['name' => 'prefs#save', 'url' => '/api/prefs', 'verb' => 'PUT'],
		['name' => 'prefs#status', 'url' => '/api/status', 'verb' => 'GET'],

		['name' => 'private#get', 'url' => '/api/private', 'verb' => 'GET'],
		['name' => 'private#setLists', 'url' => '/api/private', 'verb' => 'PUT'],
		['name' => 'private#setFiles', 'url' => '/api/private/files', 'verb' => 'POST'],
		['name' => 'private#unlockWithPassword', 'url' => '/api/private/unlock-password', 'verb' => 'POST'],
		['name' => 'private#unlock', 'url' => '/api/private/unlock', 'verb' => 'POST'],
		['name' => 'private#lock', 'url' => '/api/private/lock', 'verb' => 'POST'],

		['name' => 'hidden_folders#get', 'url' => '/api/hidden-folders', 'verb' => 'GET'],
		['name' => 'hidden_folders#hide', 'url' => '/api/hidden-folders', 'verb' => 'POST'],
		['name' => 'hidden_folders#set', 'url' => '/api/hidden-folders', 'verb' => 'PUT'],

		['name' => 'sensitive#status', 'url' => '/api/sensitive', 'verb' => 'GET'],
		['name' => 'sensitive#mark', 'url' => '/api/sensitive/marks', 'verb' => 'POST'],
		['name' => 'sensitive#rebuild', 'url' => '/api/sensitive/rebuild', 'verb' => 'POST'],
		['name' => 'sensitive#setTerm', 'url' => '/api/sensitive/terms', 'verb' => 'POST'],
		['name' => 'sensitive#removeTerm', 'url' => '/api/sensitive/terms/remove', 'verb' => 'POST'],
		['name' => 'sensitive#review', 'url' => '/api/sensitive/review', 'verb' => 'GET'],
		['name' => 'sensitive#inviteMember', 'url' => '/api/sensitive/filter/members', 'verb' => 'POST'],
		['name' => 'sensitive#updateMemberRole', 'url' => '/api/sensitive/filter/members/{memberUid}', 'verb' => 'PUT'],
		['name' => 'sensitive#removeMember', 'url' => '/api/sensitive/filter/members/{memberUid}', 'verb' => 'DELETE'],
		['name' => 'sensitive#leaveFilter', 'url' => '/api/sensitive/filter/leave', 'verb' => 'POST'],
		['name' => 'sensitive#switchFilter', 'url' => '/api/sensitive/filter/switch', 'verb' => 'POST'],
		['name' => 'sensitive#acceptInvitation', 'url' => '/api/sensitive/invitations/accept', 'verb' => 'POST'],
		['name' => 'sensitive#declineInvitation', 'url' => '/api/sensitive/invitations/decline', 'verb' => 'POST'],

		['name' => 'admin#settings', 'url' => '/api/admin/settings', 'verb' => 'GET'],
		['name' => 'admin#saveSettings', 'url' => '/api/admin/settings', 'verb' => 'PUT'],
		['name' => 'admin#libraries', 'url' => '/api/admin/libraries', 'verb' => 'GET'],
		['name' => 'admin#createLibrary', 'url' => '/api/admin/libraries', 'verb' => 'POST'],
		['name' => 'admin#folderSuggestions', 'url' => '/api/admin/folder-suggestions', 'verb' => 'GET'],
		['name' => 'admin#excludeFolder', 'url' => '/api/admin/exclude-folder', 'verb' => 'POST'],
		['name' => 'admin#queueMissing', 'url' => '/api/admin/queue-missing', 'verb' => 'POST'],
		['name' => 'admin#scan', 'url' => '/api/admin/scan', 'verb' => 'POST'],
		['name' => 'admin#prune', 'url' => '/api/admin/prune', 'verb' => 'POST'],
		['name' => 'admin#sensitiveCheck', 'url' => '/api/admin/sensitive-check', 'verb' => 'GET'],

		['name' => 'settings#reindex',    'url' => '/api/settings/reindex',      'verb' => 'POST'],
	],
];
