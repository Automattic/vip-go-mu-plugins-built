# VIP Block Governance

This WordPress plugin governs block insertion, block settings, and editor features. PHP loads and merges JSON rules and generates editor settings and CSS. TypeScript applies governance in the block editor.

- Plugin entry point: `vip-governance.php`. PHP lives in `governance/` and editor code in `src/`.
- Rule format and examples: `README.md`, `governance-schema.json`, and `governance-rules.json`.
- Main paths: `governance/rules-parser.php` parses rules, `governance/governance-utilities.php` resolves them, and `src/nested-settings-filter.ts` matches block hierarchies.
- The rules preview REST route is `GET vip-governance/v1/rules` and requires `manage_options`. Keep the settings UI and editor behavior in sync with server-side rule resolution.

## Compatibility

- Preserve insertion, editing, styling, and feature behavior for existing rule files. Before changing rule parsing or matching, compare realistic configurations against the old behavior and check every caller. Keep legacy compatibility tests and add coverage for the specific issue. Obtain explicit approval before fixing a security or scanning alert in a way that changes supported behavior.
- The first matching role and post-type rules are selected. Fields provided by the role rule replace the corresponding post-type fields. Omitted role fields retain their post-type values. The default rule is then added to the selected values.
- Block insertion is opt-in. Keep `core/paragraph` available in default rules because the editor uses it as an insertion primitive. The bundled fallback allows all blocks and supported features. On WordPress 6.8 and newer, disallowed blocks can still appear in the inserter and be rejected on insertion.
- The editor script and governance settings load only on post editor screens (`should_load_for_current_page()` in `governance/init-governance.php`), not in the Site Editor, Widgets, or other block editors. Nested preset CSS loads wherever block assets load, including the front end.
- Nested `allowedBlocks` supports exact and wildcard parent paths. The deepest matching path with a child list wins. At equal depths, keys are compared from the immediate parent outward, preferring exact names, then namespace wildcards, then `*`. See the [README wildcard rules](README.md#wildcards) and check the hierarchy tests before changing wildcard matching or precedence.
- Before modifying nested CSS, read `NESTED-GOVERNANCE.md` and prefer supported WordPress APIs. Avoid production reflection for protected helpers. Compare changes with `WP_Theme_JSON` in WordPress 6.8 and other supported versions, document intentional differences, and run the characterization and core-parity tests before and after. Get explicit approval for output changes caused by a core update.

## Development and verification

Use Node.js 24, PHP 8.2+, Composer, and Docker. Run `npm ci` for JavaScript and production Composer dependencies, then `composer install` for PHP development tools. Start WordPress with `npx wp-env start --config=.wp-env.test.json` to mount the test rules and use the port Playwright expects. See the [README development guide](README.md#development) for browser installation and the full test setup.

| Check                   | Command                   |
| ----------------------- | ------------------------- |
| Production build        | `npm run build`           |
| Formatting and lint     | `npm run lint`            |
| TypeScript              | `npm run typecheck`       |
| JavaScript unit tests   | `npm run test:js`         |
| PHP single-site tests   | `composer run test`       |
| PHP multisite tests     | `composer test-multisite` |
| Editor end-to-end tests | `npx playwright test`     |

- PHP tests live in `tests/`, Jest tests next to their source, and Playwright specs in `tests/e2e/`. E2E setup uses the private test rules and a disposable admin session. Keep generated authentication state out of version control.
- wp-env mounts the plugin under its checkout folder name, and the Composer test scripts assume `vip-governance-plugin`. In a checkout with another folder name, such as a worktree, start wp-env from that folder and run PHPUnit with `npx wp-env run cli --config=.wp-env.test.json --env-cwd=wp-content/plugins/<folder> ./vendor/bin/phpunit -c phpunit.xml.dist`, using `-c tests/phpunit/multisite.xml` for multisite.
- CI checks PHP 8.2 through 8.5 against WordPress 6.8 and current WordPress, with Gutenberg coverage. Check the workflow files for the exact matrix.
- Keep TypeScript on 6.x while the ESLint parser lacks 7.x support, and Babel on 7.x while the WordPress preset requires it. Preserve the Jest adapter and explicit Jest dependencies. Review npm overrides when their parent packages change and run `npm audit` and `composer audit --locked` after dependency updates.
- Follow the configured WordPress VIP PHPCS, ESLint, and Prettier rules. Build assets through the build command. Commit changes under `vendor/composer/` only when updating the production dependency bundle. The tracked pre-commit hook runs checks relevant to staged files.

## Pull requests

Use `.github/PULL_REQUEST_TEMPLATE.md`. Describe the problem and resulting behavior briefly, state compatibility impacts that reviewers need, and give exact verification steps. Include screenshots for visual changes or state when they do not apply. Keep Linear IDs and links out of PR titles and descriptions.
