# Changelog

All notable changes. Format: [Keep a Changelog](https://keepachangelog.com/), versions follow
`appinfo/info.xml`.

## [4.15.2] - 2026-12-23

### Changed
- On phones the filters that are set stand first in the row, so they are always in sight.

## [4.15.1] - 2026-12-23

### Fixed
- A text search inside a place, the favorites or a tag is fast and complete, also for places with only
  a few pictures (needs the optional connection to Immich's database).

### Changed
- The info sheet shows the picture's details first.

## [4.15.0] - 2026-12-23

### Added
- Search can be narrowed by date, place and your Nextcloud favorites, and ordered by color, with a
  slider between description and color. The filters stay in the address, so reload and back work.
- Viewer: open the picture in Nextcloud, see its details (size, camera, place …), show its day in the
  timeline or its spot on the map.
- Folders open in Nextcloud, and after deleting there is a link to the trash bin.

### Changed
- *Share* no longer creates a public link right away: it asks first, and an existing link can be
  copied or deleted.
- *Favorite* in the viewer shows the real state and can be taken back.
- Duplicates ask before deleting or dismissing.
- An empty search names the active filters and can remove them; a failed one offers *Try again*.

### Fixed
- Escape closes dialogs also from a text field, and the folder picker has *Cancel*.
- *Delete* in the viewer was cut off on narrow phones.
- Error while scrolling a person's page; an unknown person is now "not found" instead of a server error.

## [4.14.2] - 2026-12-23

### Fixed
- Searching with the *Videos* filter also finds scenes inside videos again, not only their preview
  picture; the *Photos* filter no longer lists videos.

## [4.14.1] - 2026-12-23

### Fixed
- The first search after a pause no longer fails while Immich is still loading its search model: it
  waits up to 55 instead of 30 seconds, and a slow answer is no longer reported as "not reachable".

## [4.14.0] - 2026-11-21

### Added
- Shared sensitive filters: multiple Nextcloud users can collaborate on training and using a shared
  sensitive filter (*Settings → Sensitive pictures*).
- Roles for shared filters: *Editor* trains the classifier with corrections; *User* applies the filter
  with personal local exceptions.
- Pooled training: hand marks from the owner and editors are combined when training the model, with
  newer marks taking precedence on conflict. A user's own mark always overrides locally.
- Invitation workflow: owners invite Nextcloud users with a role; invited members receive a pending
  invitation notice in Settings to accept or decline.
- Member management: owners can change member roles, cancel invitations, or remove members; members
  can leave a shared filter at any time and return to their personal filter.
- Indicator in the sensitive pictures view showing "Gemeinsamer Filter mit <name>" when using a shared filter.
- Console command `occ glimpse:sensitive:share <owner> <member> [--role=editor]` (also available as
  `occ glimpse:sensitive share`) to share filters via CLI.
- Automatic lazy migration and repair step (`MigrateSensitiveFilters`) to convert existing per-user filter
  models to shared filter storage.


## [4.13.3] - 2026-11-21

### Fixed
- Immich unreachable after Nextcloud 35.0.3 ("violates local access rules"): requests to the
  Immich and machine-learning addresses the admin set now allow local network addresses.

## [4.13.2] - 2026-11-19

### Fixed
- `appinfo/info.xml` validates against the Nextcloud App Store schema again
  (`repair-steps` must come before `commands`).

### Added
- Releases are signed and published to the Nextcloud App Store automatically by the
  release workflow; CI validates `info.xml` against the App Store schema.

## [4.13.1] - 2026-11-14

### Fixed
- Tiny images are no longer written into Immich's exclusion patterns; they stay in Immich's
  trash and are trashed again should Immich empty it. With ~1,800 paths the patterns became one
  245 kB regex that kept Postgres at 100 % CPU for hours during every library scan. An upgrade
  step rewrites the patterns once without them.

## [4.13.0] - 2026-11-13

### Added
- Hide folders from timeline, search, map, memories and people samples per user (`GET/POST/PUT /api/hidden-folders`).
- Quick "Show only this folder" action on open pictures and selection bar to view the folder gallery.
- "Hide this folder" action on open pictures and selection bar with an undo toast.
- Slim notice with "Show again" button when browsing a hidden folder.
- List of hidden folders under *Settings → Display* to review and unhide folders.

## [4.12.4] - unreleased

### Fixed
- The tools on a tile line up again: the similar pictures button sat lower than the folder button,
  with its icon off centre.

## [4.12.3] - unreleased

### Changed
- Sensitive pictures show the shield everywhere: viewer, tiles, selection and settings, instead of
  the crossed-out eye.

## [4.12.2] - unreleased

### Added
- A small shield next to the name while sensitive pictures can show. A click hides them; the safe
  shield confirms it and fades out.

## [4.12.1] - unreleased

### Added
- The search model warms up when Glimpse opens and when the search field gets focus
  (`POST /api/warmup`, once a minute at most): Immich's machine learning unloads its text model
  after idle time, and the first search then waited for the load. Now it loads while you type.

## [4.11.4] - 2026-10-24

### Changed
- Sensitive pictures are quieter: no eye in the bar any more (what to show is under
  *Settings → Sensitive pictures*, the trainer too); the mark on tiles is small and light, and
  off unless the user turns it on.

## [4.11.2] - 2026-10-24

### Added
- Viewer: the picture's folder right above the actions, a click opens it in Glimpse. Admins
  can *Ignore this folder …* in the info sheet: it joins the excluded folders and Immich drops
  its pictures on the next scan.

### Fixed
- Viewer: no "Open sidebar" any more; it needs the Files app's sidebar, which Glimpse does not
  have (the info sheet has the same).
- Person page: the name is smaller, and "Unnamed" is no longer cut off and pushed down.

## [4.10.8] - 2026-10-24

### Added
- **Sensitive pictures (optional).** Each user decides what counts:
  - *Terms*: search, select the last result that still counts, *Sensitive up to here*; the
    search is saved with that picture's similarity as its limit.
  - *Marks* by hand always win for their picture. From 20 marks as sensitive on, a linear SVM
    is trained per user on them (plus a fixed sample of the library as "probably not"), and
    pictures on its sensitive side count too, also new ones.
    Solved to the end (dual coordinate descent, as LIBLINEAR), so the same marks always give
    the same model and a few new marks move it a little. Each build logs at debug level what
    it learned (`Sensitive: ...`): marks it gets wrong, how it scores the new marks before and
    after, how many pictures came and went.
  - *Train the sensitive filter* (`/sensitive`), one page with two sides, back and forth:
    *Hidden* shows what the filter hides, the least sensitive-looking first, to bring back
    what it hides too much; *Visible* what it lets through, the most sensitive-looking first,
    or sorted by a search term to start or for a new topic. Each mark is saved at once and the
    filter learns again in the background; no steps, no threshold to set: the boundary is the
    one learned from the marks. A click selects, shift-click a range.
  No extra model, no extra container: Immich's search embeddings are read from its database.
  Each user can show all pictures (sensitive ones marked on their tile), hide them, or see only
  them; "only" lists straight from the database, and marking takes a picture out of a filtered
  view at once. Applies to search, timeline, map, folders, people and memories; hiding also to
  the Nextcloud search bar and the dashboard. Off until the admin allows it
  (`sensitive_detection`) and the user turns it on under *Settings → Sensitive pictures*. Needs read access
  to Immich's `smart_search` table and a few `asset` columns (README), and the machine-learning
  service's address. New: `occ glimpse:sensitive`, the hourly `UpdateSensitive` job.

### Changed
- The Immich database connection moved out of `MoveTracker` into `ImmichDb`, shared by moves
  and sensitive pictures.

## [4.7.0] - 2026-10-14

### Added
- **Actions in the viewer, like in the Android app.** Below an open picture: share (public
  link, through the device's share sheet or copied), favorite, similar, info and delete, with
  the app's Material icons. Info opens a sheet with date and time, the people in the picture,
  its folder (in Glimpse or in Files) and download, move, copy, album and tag. Replaces the
  "Show in folder" button. The picture and a video's controls end above the bar.

### Fixed
- A person recognized in the search text ("Tara coffee") now shows in the person filter.
  Picking someone else or "All people" there drops the name from the text.
- Toasts had no styles (`@nextcloud/dialogs/style.css` was never loaded), so they showed as
  plain text in the corner and behind the viewer.

## [4.6.1] - 2026-10-13

### Fixed
- Person timeline review findings: malformed person ids answer with nothing, a person's years
  are cached and refreshed when a new year shows up, "more like this" and date links keep
  working on a person's page.

## [4.6.0] - 2026-10-13

### Added
- **A person's page is a timeline.** Newest pictures first in year bands, the person's years
  along the right edge to jump to (say, their oldest pictures), scrolling on in both directions
  and "Back to today" – like the main timeline. Typing words still searches in their pictures.
  `/api/timeline` takes `person`; page 1 then lists that person's years.

## [4.5.2] - 2026-10-13

### Fixed
- The night window for video stills goes by the server's local time (TZ of the container or
  default_timezone), not UTC.

## [4.5.1] - 2026-10-13

### Changed
- Search inside videos works in a night window (default 2:00–7:00, settable next to the
  switch); `occ glimpse:video-scenes` ignores it.

### Fixed
- Review findings: a run stops when Immich is unreachable instead of giving up on videos, and
  failed videos are retried daily; an interrupted run never uploads a still twice; only local
  storage is read (no temporary copies of remote files); ffmpeg's error output can no longer
  block it; deleted videos' stills are found with a few listings instead of one call per video;
  "more like this" from a video hides the video itself.

## [4.5.0] - 2026-10-13

### Added
- **Search inside videos.** Immich looks at one still per video; Glimpse now takes a still
  every 15 seconds or so (two for short clips, at most 40 for long videos) and hands them to
  Immich as archived pictures. A search finds the moment: the result shows that still with
  its time, and the video starts there. Off by default (settings, "What gets indexed"); needs
  ffmpeg on the Nextcloud server. A background job works through the videos, newest first;
  `occ glimpse:video-scenes` does it at once, `--status` shows progress, `--purge` removes
  all stills again. Stills of deleted videos are removed daily.

### Changed
- The timeline and date-ordered lists ask Immich for timeline pictures only, so the stills
  never show up there; the photo count in the status leaves them out.

## [4.4.1] - 2026-10-13

### Fixed
- Review findings: newer pictures loaded above are anchored on a picture, not on whatever
  sits at that spot; a jump to a year with nothing older still loads the newer ones; the
  years list checks its cache first and asks Immich less often; the own-folder scope needs
  `{user}` in the path pattern and ends in a slash.
- Phones: the selection bar takes the dock's place. Leaving the search clears the pill; the
  name "Glimpse" opens the start view; light theme marks with the darker apricot; settings,
  folders and duplicates keep a margin on phones; the year rail scrolls when it is long.

## [4.4.0] - 2026-10-13

### Changed
- **New look, the same as the Android app.** Night blue around the pictures, the lens's
  blue-to-violet for actions, apricot for what is chosen, years and names in Bricolage
  Grotesque. Nextcloud's light theme gets a light version of it.
- **One navigation instead of two.** The side panel and the row of tabs are gone; the views
  sit as words next to the app's name, the search is a pill that is always there. On phones
  the search and the views sit at the bottom, in reach of the thumb, as in the app.
- **Timeline in year bands.** Each year opens with its number in big type; all years run down
  the right edge, the one in view in apricot, and a click jumps there. "Back to today" floats
  in the corner after a jump.
- An empty search shows the people to start from. Photo/video filters are chips; selected
  pictures get a floating bar at the bottom. A person's name is the page's heading and is
  edited in place.

## [4.3.4] - 2026-10-13

### Changed
- **The timeline goes on in both directions after a jump.** Pick a year and scroll down into
  older pictures as before, or up into newer ones up to today; it is one unbroken list.
  "Show in timeline" works the same way.

### Fixed
- Someone who sees only their own files no longer gets the years of everyone's library, and
  their timeline no longer pages through other people's pictures (empty pages, slow): Immich
  is asked for their own folder only. With files shared to them, it stays as before.

## [4.2.3] - 2026-10-13

### Added
- **"Show in timeline"** for one selected picture: the timeline opens at its day, with the
  pictures before it below and the year buttons to move on.
- **"Open in Memories"**, if the Memories app is installed and the picture lies in one of its
  timeline folders: Memories opens the picture; closing it leaves its timeline at that day.

## [4.2.1] - 2026-10-11

### Added
- **"Not {person}" for many pictures at once:** on a person's page (or a search filtered by a
  person), select the wrongly recognized pictures, then "⋯ → Not Tanja …". Her faces in them
  go to another person, a new named one, one new unnamed person, or are dropped as "not a
  face". Other faces in the same pictures stay. The people list and the person's face picture
  update right away.

## [4.1.2] - 2026-10-11

### Added
- **Tag filter in the search:** pick a collaborative tag next to the person filter. With text
  or a person it narrows the results to tagged files; alone it lists every picture with the
  tag, newest first (straight from Nextcloud, also files Immich has not indexed yet).
- **Share an album right away:** "Add to an album" can share the album with users or groups.
  They see it in Photos under the shared albums; the files are neither moved nor copied.
  Existing shares of the album are kept and shown.

## [4.0.4] - 2026-10-07

### Fixed
- Phones: no double frame and padding around the app (our `.content` class also matched
  Nextcloud's own app container), full width below 600 px, all tabs in one row (duplicates and
  settings stay in the side navigation).
- Browser tab title showed `[object Object]`.
- Person page: "Hide" sits in the filter row next to photos/videos; header fits one row.

### Removed
- Birthdays of people (field, age and backend field).

## [4.0.2] - 2026-10-06

All 49 findings of the code review on #3.

### Security
- Private area: turning off the password prompt needs password confirmation; while locked,
  lists are not shown and can only grow; private people (faces, samples, search, single
  faces) are not found while locked.
- Revoked shares: thumbnail grants are re-checked against the file; share deletions and
  moves invalidate the people and map index; all share types count.
- Tags need write permission on the file; ZIP respects shares without download.
- Duplicate groups can only be dismissed by someone who sees the whole group (or an admin).
- Ids are validated before they go into Immich URLs and encoded in the frontend.

### Immich
- Moves: database timeouts, a failed connection is not retried per file, no password in traces.
- Pruning only touches library assets; folder exclusions only cover the tiny files' types;
  patterns are written before they are recorded and escaped everywhere; entries are cleaned
  up, `occ glimpse:prune --reset`; large state is stored lazily; locks against parallel runs.
- Non-JSON answers from Immich are errors instead of empty results.

### Files and UI
- ZIP via POST with size limits and skipped unreadable files; undo restores the original
  name; copies queue a scan of the owner's library only.
- Map tiles: max zoom 18, 600/min, cache capped at 500 MB by a daily job, stale tile on errors.
- "On this day" in the user's timezone; people search paginates.
- Selection drops pictures that left the view; shift ranges across months; sturdier
  long-press; no stuck spinner; stale responses ignored in timeline, folders, sidebar, people.

## [4.0.0] - 2026-10-05

### Changed
- **Renamed to Glimpse**: app id `glimpse` (was `immich_search`), PHP namespace `OCA\Glimpse`,
  commands `occ glimpse:*`, URL `/apps/glimpse/`. Moving an existing install over: copy the
  app config and user preferences to the new id, move `appdata_*/immich_search` to
  `appdata_*/glimpse`, `occ files:scan-app-data glimpse` (done this way on flo-server).

### Fixed
- Map tiles were always requested at zoom 0, so every tile showed the whole world.


### Added
- Moves and renames in Nextcloud are carried over to Immich (optional, needs a restricted
  database user): pictures keep their analysis and faces instead of being imported again.
- "Show in folder" on the viewer opened from the app.

### Changed
- Search starts on Enter and when leaving the field.
- People are sorted by number of pictures everywhere.
- "Who is this?" is now "Label people", with three faces per person.

### Fixed
- Opening a picture in a folder with thousands of files froze the browser for a minute
  (nextcloud/viewer#3015). The app hands the viewer its list; in the Files app a workaround
  does the same until Nextcloud 33.0.10 / 34.0.5 / 35.0.1.

## [3.0.0] - 2026-10-04

### Added
- Settings page in the app: status (queues, libraries, people index), display, Nextcloud
  search, what gets indexed (file types, folders with suggestions, minimum size, libraries
  per user), people, connection, private area.
- Tiny images are taken out of Immich for good (trash + packed exclusion patterns).
- "People in photos" in the Nextcloud search; "Tara beach" = person + text.
- Similar pictures; bulk favorite, tags, Photos albums, ZIP, delete, share; undo for moves,
  recent target folders.
- Timeline with "on this day" and year jumps, map (tiles proxied), duplicates, folder galleries.
- Faces per picture (assign, new person, remove), "Who is this?", birthdays, favorites.
- Private area for folders, people and single pictures, unlocked per session with password.
- Files app: "Similar pictures" action and a sidebar tab; dashboard widget "On this day".
- E2E smoke test with blurred pictures; unit tests for people names, pruning, private area.

### Changed
- People and map indexes are skipped when nothing changed (seconds instead of a minute).
- Rate limits on search, bulk actions, face changes, unlocking and tiles.

### Fixed
- Search providers lost their app data and translations when built outside the app container.
- Malformed versions from `deploy.sh` could put the whole instance into "update required".

## [2.3.0] - 2026-10-04

### Added
- Unit tests (PHPUnit against the OCP stubs, Vitest), ESLint and php-cs-fixer with the
  Nextcloud standards, GitHub Actions for CI and releases.

## [2.2.0] - 2026-10-04

### Added
- Minimum picture size (default 256 px, admin setting); SVGs and tiny images never show up
  in results or people.

## [2.1.0] - 2026-10-04

### Added
- Own app icon; tabs Search / People / Settings always visible (also on phones).

## [2.0.0] - 2026-10-04

### Added
- Vue 3 interface with `@nextcloud/vue`: navigation, settings dialog.
- Multi-select (hover checkbox, shift range, long-press on touch); move or copy into a folder
  with Nextcloud's folder picker and permissions; Immich rescans afterwards.
- People: name, hide, merge. Only people from pictures the user may open, faces cut from such
  pictures; hourly background index.
- Unified search: first entry opens all results in the app.

## [1.2.0] - 2026-10-04

### Changed
- One shared Immich index for all users; Nextcloud permissions decide what each user finds.
- Configurable path pattern, translations (English source, German), AGPL license.

## [1.0.0] - 2026-10-04

### Added
- Content search via Immich smart search, unified search provider, search page.
