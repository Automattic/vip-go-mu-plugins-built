# Changelog

## [0.3.0](https://github.com/WordPress/real-time-collaboration/compare/v0.2.1...v0.3.0) (2026-12-23)


### ⚠ BREAKING CHANGES

* Treat post title, excerpt and named meta fields as mergeable text ([#218](https://github.com/WordPress/real-time-collaboration/issues/218))
* Implement live cursors for intent-log ([#213](https://github.com/WordPress/real-time-collaboration/issues/213))

### Features

* Implement live cursors for intent-log ([#213](https://github.com/WordPress/real-time-collaboration/issues/213)) ([19abefe](https://github.com/WordPress/real-time-collaboration/commit/19abefeb8fa6cac4515b02a19e1729251971d30b))
* Keep caret position, show who is editing in post text fields ([#219](https://github.com/WordPress/real-time-collaboration/issues/219)) ([2952896](https://github.com/WordPress/real-time-collaboration/commit/2952896d60883ddae115f108ee71110d3fbaebb4))
* Support text fields outside blocks ([#217](https://github.com/WordPress/real-time-collaboration/issues/217)) ([6067d0c](https://github.com/WordPress/real-time-collaboration/commit/6067d0cbae8592e2f7bd0d596e6e6d9f707183d5))
* Treat post title, excerpt and named meta fields as mergeable text ([#218](https://github.com/WordPress/real-time-collaboration/issues/218)) ([bd18e62](https://github.com/WordPress/real-time-collaboration/commit/bd18e62f1ed9b5ef360c75a176b4e222b258d7c9))


### Bug Fixes

* load diagnostics only when WP_RTC_DIAGNOSTICS is true ([#221](https://github.com/WordPress/real-time-collaboration/issues/221)) ([0bf1a0f](https://github.com/WordPress/real-time-collaboration/commit/0bf1a0fa3248bb7f05fa7977109c134d6ecf3b83))


### Code Refactoring

* render conflict diffs with the editor's diff hook and resources component ([#211](https://github.com/WordPress/real-time-collaboration/issues/211)) ([25d1310](https://github.com/WordPress/real-time-collaboration/commit/25d1310a9dc40d1853bc33e2dbf19abd00235464))

## [0.2.1](https://github.com/WordPress/real-time-collaboration/compare/v0.2.0...v0.2.1) (2026-12-15)


### Bug Fixes

* create the scenes folder before the Playground blueprint writes into it ([#202](https://github.com/WordPress/real-time-collaboration/issues/202)) ([f3b8483](https://github.com/WordPress/real-time-collaboration/commit/f3b8483f5e57ad4f894de6d13ca52a5179bf693a))
* move the caret with the person's own undo and redo ([#201](https://github.com/WordPress/real-time-collaboration/issues/201)) ([8a4dab5](https://github.com/WordPress/real-time-collaboration/commit/8a4dab5bcdac77d43f0b5aee0766d24b88908ee2))
* put the caret in front of the text an undone forward Delete brings back ([#205](https://github.com/WordPress/real-time-collaboration/issues/205)) ([5a1f921](https://github.com/WordPress/real-time-collaboration/commit/5a1f921061ee97494e80f4f588148e47c959879b))
* undo a coalesced text burst as one edit so it restores in order ([#208](https://github.com/WordPress/real-time-collaboration/issues/208)) ([0e837d8](https://github.com/WordPress/real-time-collaboration/commit/0e837d8e662d418515319ebb1739fcf0b18c433a))
* undo the whole typed run on a second undo after a delete burst ([#209](https://github.com/WordPress/real-time-collaboration/issues/209)) ([11bc2ae](https://github.com/WordPress/real-time-collaboration/commit/11bc2ae3dc7792a6609e68b2c58882899321ef67))


### Code Refactoring

* move the plugin into plugins/real-time-collaboration ([#210](https://github.com/WordPress/real-time-collaboration/issues/210)) ([d272a1d](https://github.com/WordPress/real-time-collaboration/commit/d272a1df470ee2c7d189a5ddd7f0a8319d1feb37))

## [0.2.0](https://github.com/WordPress/real-time-collaboration/compare/v0.1.1...v0.2.0) (2026-12-10)


### ⚠ BREAKING CHANGES

* make the intent-log protocol easier to read ([#200](https://github.com/WordPress/real-time-collaboration/issues/200))

### Features

* make the intent-log protocol easier to read ([#200](https://github.com/WordPress/real-time-collaboration/issues/200)) ([0299135](https://github.com/WordPress/real-time-collaboration/commit/02991359a3d1eb6624d737830e4abe609baa7c84))


### Bug Fixes

* fill the Playground demo with a Presence Scene ([#198](https://github.com/WordPress/real-time-collaboration/issues/198)) ([ee8de15](https://github.com/WordPress/real-time-collaboration/commit/ee8de15cfb7c31ccd14ca3d3c14138503f647b70))


### Documentation

* say pull requests run axe-core ([#197](https://github.com/WordPress/real-time-collaboration/issues/197)) ([9919d0a](https://github.com/WordPress/real-time-collaboration/commit/9919d0a6586a4486cd0c29a476f999d5bfab1da1))


### Tests

* scan the conflict card and dialog with axe-core ([#195](https://github.com/WordPress/real-time-collaboration/issues/195)) ([8d9628c](https://github.com/WordPress/real-time-collaboration/commit/8d9628cf85ba458813bdda8711d1458815baa0d4))

## [0.1.1](https://github.com/WordPress/real-time-collaboration/compare/v0.1.0...v0.1.1) (2026-12-08)


### Bug Fixes

* let release-please count from the 0.1.0 release ([#194](https://github.com/WordPress/real-time-collaboration/issues/194)) ([7857f6d](https://github.com/WordPress/real-time-collaboration/commit/7857f6ddeaa52399177997ec3d15ada6e00d009d))


### Documentation

* add an accessibility page ([#192](https://github.com/WordPress/real-time-collaboration/issues/192)) ([dfe3bb0](https://github.com/WordPress/real-time-collaboration/commit/dfe3bb0a12d6242a4ad784c4872a4664bfcaacfb))

## [0.1.0](https://github.com/WordPress/real-time-collaboration/compare/v0.0.3...v0.1.0) (2026-12-08)


### ⚠ BREAKING CHANGES

* name the plugin real-time-collaboration to match this repository

### Features

* name the plugin real-time-collaboration to match this repository ([7307f8f](https://github.com/WordPress/real-time-collaboration/commit/7307f8f742d683bf5b73b0d1730cc7c96f27d30e))
* open Playground in a post where two people are already editing ([#189](https://github.com/WordPress/real-time-collaboration/issues/189)) ([827bfa7](https://github.com/WordPress/real-time-collaboration/commit/827bfa7d88448fb2a178cf8998b2857d966ca145))


### Bug Fixes

* clear the Plugin Check errors in the plugin's own code ([#187](https://github.com/WordPress/real-time-collaboration/issues/187)) ([3353e01](https://github.com/WordPress/real-time-collaboration/commit/3353e01eb2e22abf2f0b7200e889e847133df416))
* keep the version sync going when no n.e.x.t placeholder is left ([#188](https://github.com/WordPress/real-time-collaboration/issues/188)) ([d32d463](https://github.com/WordPress/real-time-collaboration/commit/d32d463a844afc99133938ac21c25247e16b1aae))
* leave the changelog alone when stamping the release version ([#190](https://github.com/WordPress/real-time-collaboration/issues/190)) ([c284343](https://github.com/WordPress/real-time-collaboration/commit/c284343f320b05179f2ff4553ae4136446734764))


### Documentation

* add an MCP example for collaborative post editing ([#182](https://github.com/WordPress/real-time-collaboration/issues/182)) ([01733fe](https://github.com/WordPress/real-time-collaboration/commit/01733fe2489998e71d56639863be24daa9c439c4))
* cut the parts of AGENTS.md that repeat other files ([#178](https://github.com/WordPress/real-time-collaboration/issues/178)) ([6631b44](https://github.com/WordPress/real-time-collaboration/commit/6631b44f680841018586e2b45c25a60aa2778dc2))
* drop the experimental framing and the manual Presence API step ([#175](https://github.com/WordPress/real-time-collaboration/issues/175)) ([a656da0](https://github.com/WordPress/real-time-collaboration/commit/a656da036dd8f1b2965dece75abeaf17b1c0d26d))


### Miscellaneous Chores

* remove the Claude-only commands ([#176](https://github.com/WordPress/real-time-collaboration/issues/176)) ([6369092](https://github.com/WordPress/real-time-collaboration/commit/6369092e17f0d57ccfe46f88b405711eaed3707c))


### Continuous Integration

* add a CI badge that shows trunk's real result ([#184](https://github.com/WordPress/real-time-collaboration/issues/184)) ([20d9237](https://github.com/WordPress/real-time-collaboration/commit/20d9237d26de357a0249a84ec0b63dab7cf10170))
* build a Playground preview for each pull request ([#181](https://github.com/WordPress/real-time-collaboration/issues/181)) ([8857e7e](https://github.com/WordPress/real-time-collaboration/commit/8857e7e931b788bdeeb64911018fdb5bb6667b28))
* credit contributors with props-bot's Co-authored-by lines ([#180](https://github.com/WordPress/real-time-collaboration/issues/180)) ([9682f95](https://github.com/WordPress/real-time-collaboration/commit/9682f95c3090002c5ce9df9ab18b977ee4f6fccf))
* drop the Presence API note from the Playground comment ([#185](https://github.com/WordPress/real-time-collaboration/issues/185)) ([8985f98](https://github.com/WordPress/real-time-collaboration/commit/8985f98b908aea603c1d5ce0989821d6e1b7bbb8))
* keep the release version out of the milestone script ([#179](https://github.com/WordPress/real-time-collaboration/issues/179)) ([3c81c10](https://github.com/WordPress/real-time-collaboration/commit/3c81c104ccad36c503c5ffffc6e49207c3be154c))
* list every commit type in the changelog ([#186](https://github.com/WordPress/real-time-collaboration/issues/186)) ([e269138](https://github.com/WordPress/real-time-collaboration/commit/e269138fcb38b17c26970e7e3ac47611abac0887))
* list readme contributors in the order they first contributed ([#183](https://github.com/WordPress/real-time-collaboration/issues/183)) ([c89ed94](https://github.com/WordPress/real-time-collaboration/commit/c89ed94627763afbb2548f5842f6a5161d6a6bce))
* release with release-please ([#174](https://github.com/WordPress/real-time-collaboration/issues/174)) ([493e600](https://github.com/WordPress/real-time-collaboration/commit/493e600caf952e534c2e55b89f6a5991acaf7f6a))

## 0.0.3 — December 2026

### Added

- An on/off switch for real-time collaboration on the Settings →
  Collaboration screen, stored in the `wp_rtc_enabled` option. Saving it
  also switches Gutenberg's real-time collaboration experiment, which
  the bundled Gutenberg still reads.
- The `wp_rtc_storage` filter, to substitute another storage backend.
- A server-side agent or a script can change a post while people edit
  it, through the core REST route for posts. It reads the post's new
  `collaboration` field (the content with unsaved edits, and the
  version it is at) and saves a changed copy with `base_seq`. The server
  works out the edits, word by word, and merges them with other
  people's. See
  [A writer that is not an editor tab](docs/protocol.md#a-writer-that-is-not-an-editor-tab).
- The single-site sync daemon supports process-local cache refresh,
  database readiness checks, bounded output, and randomized restarts.
  Enterprise hosts can supply cache and database adapters through the
  [daemon host hooks](docs/protocol.md#daemon-host-hooks). The
  [WPVIP deployment plan](docs/wpvip.md) starts with one daemon and no Redis.
- The sync daemon serves Prometheus metrics on the port given with
  `--metrics-port`. The `wp_rtc_metrics_prefix` filter sets the prefix
  of their names, and every sample has the label `server="wp-wss"`.
- This plugin was created from `gutenberg-sync-engines` at commit
  `9f5267b8914db5c8a72eff19aa9c75c7b8d63bf5`. It keeps the intent-log
  engine, the polling and WebSocket transports, the advisory channel,
  and the conflict review screens.

### Changed

- The settings screen no longer offers a sync engine, WebSocket advisory
  channel, or awareness channel choice. The built-in engine is intent-log,
  and block presence always uses the sync transport.

- Two people typing at different places in one paragraph no longer send
  each other's typing to review. Text goes to review only when the two
  edits really overlap: typing inside text someone else deletes, or two
  rewrites of the same words. Text positions are now moved by the Delta
  library (`quill-delta` in the browser, a copy of `delta-php` in
  `includes/lib/delta-php/` on the server).
- The intent-log protocol is version 4. One text edit, `edit_text`,
  replaces `insert_text`, `delete_text` and `replace_text`. A tab sends
  one group of edits and waits for the answer before it sends the next.
  A browser tab loaded before the update is refused and falls back to
  the post lock until it is reloaded. **A post that is being edited
  together during the update starts over from its last saved version:**
  what was typed since that save, and its open review items, are lost.
  Save open posts before updating.
- WebSocket connections now use the PHP daemon with WordPress login
  cookies and an exact Origin check. Connection tokens, the separate signing
  secret, external advisory relay, and separate advisory server setting are removed.
  See [authentication](docs/protocol.md#who-may-do-what).
- A tab that edits alone now sends its edits to the room, at most once
  per polling interval. It used to keep them in the browser until
  someone else arrived, a save, or the tab going hidden.
- An edit sent over a WebSocket that closes before the server answers
  is sent again, over polling or the next socket. It used to stay on the
  sender's screen only.
- The contract between an engine's session and a transport changed
  (`src/registry/types.ts`): the session keeps all unsent updates and
  the transport asks for them (`takeUpdatesToSend`, `connectionLost`,
  `receiveUpdates`, `onWorkWaiting`). `onLocalUpdate`,
  `getInitialUpdates`, and the compaction and recovery update methods
  are gone.
- The plugin now owns the server side of collaborative editing: the
  engine and transport contracts and registries, room names and
  permissions, the REST routes, and the settings printed for the
  browser. They used to come from the bundled Gutenberg.
- Four classes have new names, so they no longer clash with a released
  Gutenberg: `WP_RTC_Storage` (was `WP_Sync_Storage`),
  `WP_RTC_Post_Meta_Storage`, `WP_RTC_Config`, and
  `WP_RTC_HTTP_Polling_Sync_Server`. Code that implements the storage
  interface or registers a transport must use the new names.
- Gutenberg's `__unstable_wp_sync_storage` filter no longer changes the
  plugin's storage. Use `wp_rtc_storage`.
- WebSocket, with polling as its backup, is the default transport. A
  site that has set no sync daemon address is taken to have no daemon:
  its tabs do not try the socket and poll, as before. A site that
  defines `WP_RTC_WEBSOCKET_HOST` or `WP_RTC_WEBSOCKET_PORT`, or has
  entered a daemon address, and has never chosen a transport, now uses
  the socket. Choose "Polling" on the settings screen to keep polling.
- The intent-log protocol is version 3. Each stored edit carries the
  room's position after it (`seq`), a request must name its protocol
  version, and each row of a request gets its own answer. A browser tab
  loaded before the update is refused and falls back to the post lock
  until it is reloaded. A room that still holds edits from an older
  version is reset to the saved post when it is first opened, so edits
  in it that were never saved are lost.
- Every name the plugin owns now starts with the plugin's own prefix.
  The names from the plugin this one was created from, and the ones
  taken over from Gutenberg's sync code, are gone. **The stored
  settings reset**: choose the transport, the daemon address and the
  other options again on the settings screen. Rooms kept by the fallback
  storage start again from the saved post. What changed:
  - Options, filters, actions and functions: `gutenberg_sync_engines_*`
    and `wp_sync_*` are now `wp_rtc_*` (for example the `wp_rtc_engines`
    and `wp_rtc_transports` filters).
  - Classes and interfaces: `Gutenberg_Sync_Engines_*` and `WP_Sync_*`
    are now `WP_RTC_*` (for example `WP_RTC_Engine` and
    `WP_RTC_Transport`). The intent-log engine's `WP_Intent_Log_*` and
    the `WP_WebSocket_*` classes keep their names.
  - Constants: `WP_SYNC_WEBSOCKET_*` and `GUTENBERG_SYNC_ENGINES_*` are
    now `WP_RTC_*` (for example `WP_RTC_WEBSOCKET_HOST`).
    A `wp-config.php` that defines the old ones must be updated.
  - REST routes: `wp-sync/v1` and `gutenberg-sync-engines/v1` are now
    `wp-rtc/v1`.
  - The WebSocket subprotocol is `wp-rtc`.
  - The text domain is `wp-real-time-collaboration`.
  - `gutenberg_sync_engines_storage()` is gone. Call
    `wp_rtc_get_storage()`.
- Only a user who may publish unfiltered HTML can approve an edit held
  for that reason, and only such a user or the edit's author can dismiss
  it. The server refuses any other decision.

### Removed

- The `POST /wp-sync/v1/save` route, which only a Yjs engine used.
- The `yjs-server` and `de-rtc` engines, with their vendored libraries
  and the de-rtc commit interval setting. A site set to either engine
  now runs intent-log.
- The `sse` and `sse-daemon` transports, with the
  `WP_SYNC_SSE_REDIS_URL` setting that was removed with them. A site
  set to either transport, or to the older long-polling transport that
  was retired before them, now runs polling.

## Earlier history

Changes made before this plugin was created are in the
[changelog of `gutenberg-sync-engines`](https://github.com/WordPress/gutenberg-sync-engines/blob/9f5267b8914db5c8a72eff19aa9c75c7b8d63bf5/CHANGELOG.md).
