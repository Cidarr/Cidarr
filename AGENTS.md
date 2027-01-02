# AGENTS.md

Guidelines for anyone (human or AI) writing code in this repository. Everything above the Laravel Boost block wins when the two disagree.

## Working on changes

Confirm every step with the owner before building it. Propose the next step and wait for a yes before writing code. The exception is a feature the owner hands over completely: see [Building a feature from start to finish](#building-a-feature-from-start-to-finish).

**A yes to a feature is not a yes to its design.** Before building, list the major design choices with the options, a recommendation and what each one means for the user, and wait for the owner's answer. Major means: what users see or have to do, settings that appear or disappear, automatic behaviour, defaults, where data or code lives, what is created in someone's account, and which external service is used. Research and short tests don't need a yes, and neither do small implementation details.

- **A question is not a go-ahead.** Answer every question first, then wait. Don't start building and don't push on to the next step.
- **Check prior art before you propose, not after.** Read how others solve it, name the files in your proposal, and say what it means for cidarr. Use Sonarr and Radarr for the interface, names and behaviour, Jellyfin for ffmpeg and graphics cards, and Av1an for per-scene encoding. The older cidarr versions are the tags `v1-legacy` and `v2-legacy` (`git show <tag>:<path>`).
- **The reference projects are in `/app/reference`**, which Git ignores, so a worktree doesn't have them: Sonarr, Radarr, Jellyfin, jellyfin-web, Av1an, RabbitEncoder, codarr, converterr, transcodarr, PlexCleaner and video_transcoding. Clone missing ones there.
- **Take the simple solution that already exists.** Look for a native Laravel, ffmpeg or Jellyfin way before writing your own. Add a special case only when a real file needs it.
- **Don't invent safety nets.** No extra retries, fallbacks, limits or fixed thresholds that nobody asked for. Propose them.
- **Explain choices in plain language:** what it is, what changes for the user, and which one you would pick and why. Disagree when you have a reason. Use a table to compare and a small drawing for how something works.

## Building a feature from start to finish

This applies when the owner hands over a feature, or a list of them, to build without a yes for every step. It makes no difference whether the owner is at the keyboard or asleep. Approval of the design is also permission to commit, push and open a pull request on a feature branch.

1. **Research.** Read the code and the prior art before asking anything.
2. **Settle the design in one round.** Ask all major design questions in one message, each with the options and a recommendation, and include the seams you want to test. The answers are the approval. Don't start without them.
3. **Build in a worktree of its own**, on a branch from `origin/main`, so the owner's working tree stays untouched. Prepare it with `composer install`, `npm ci` and `npm run build`. Without the build, more than 100 tests fail.
4. **Decide the small things yourself.** Follow Sonarr or Radarr, otherwise take the simplest option.
5. **Stop at a new major choice.** Ask it, and finish what doesn't depend on the answer in the meantime. If nobody answers, leave the pull request as a draft with the options in it.
6. **Finish it.** That includes the texts, phone layout, light and dark, the migration, the tests and the line in `TODO.md`. Look at it in a browser, then read your own diff as a reviewer would.
7. **Open a pull request** once the formatter, static analysis, type checks and tests pass. CI runs the ffmpeg tests. Fix what CI finds. If it still fails after two attempts, make it a draft that says what fails.
8. **Report back** in a few lines: what it does now, what needs an answer, and the link.

Keep pull requests small: one feature each, independent of each other. Split a large feature into parts that are useful on their own. Pull requests are squashed, so the title becomes the commit and the release note, and follows the rules for commit messages. The description says what changes for the user, which choices you made, what you didn't test and how to try it, with screenshots of interface changes on desktop and phone.

The owner merges and releases. Without a separate yes, don't push to `main`, change repository settings, add a dependency, spend money, or use the owner's database or library.

## Real-world time, money and running work

Always take into account how long something takes in the real world. The owner is waiting for it.

- **Be careful with the full test suite, and with ffmpeg above all.** Run only the tests that cover the change while you work. Run `composer test:ffmpeg` at most once, when the code is final, and only when the change can affect it.
- **Batch your checks.** Make all related edits first, then run the formatter, static analysis, build and tests once, at the same time where they don't get in each other's way.
- **Keep your own encoding experiments short and rare.** Use clips of a few seconds, one run per question, and decide beforehand what the result has to tell you. Ask before you start anything that takes more than a few minutes, such as a whole film.
- **Give every slow command a timeout that fits it:** a bit longer than it should take, so something that hangs is noticed quickly. Run long commands in the background and do other work in the meantime.
- **Money needs a yes every time.** Name the expected cost before anything that is billed, such as cloud encoding.
- **Never disturb a running conversion.** Don't change code it loads and don't run heavy work next to it. Reading is fine.
- **`/config/database.sqlite` is the owner's own database.** Only tests use another one automatically. Don't run migrations, queue workers, encoders, uploaders or `tinker` writes against it without a yes.

## Git

- **Never commit or push without explicit permission.** Leave changes in the working tree so the owner can review them first. A feature that was handed over completely goes on its own branch instead.
- **Never stage or unstage files** (`git add`, `git reset`, `git restore --staged`, etc.) without explicit permission. The owner uses staged vs. unstaged to track what they have reviewed and approved.
- **Expect files to move between unstaged and staged while you work.** The owner reviews and stages changes in parallel — don't panic, revert, or touch the index.

### Commit messages

Every commit is enforced by `.githooks/commit-msg` and PR CI and drives the automatic draft release notes shown in GitHub Releases and Cidarr's **System → Updates** page:

- **Single line only, never include a commit body.** Format: `<type>: <subject>` (optional scope `<type>(<scope>): <subject>`, add `!` before `:` for breaking changes).
- **User-facing prefixes** (appear in release notes under **New**, **Fixed**, **Changed**):
  - `feat:` → **New** (minor bump)
  - `fix:` → **Fixed** (patch bump)
  - `perf:`, `refactor:` → **Changed** (patch bump — only use when the change matters to end users; purely internal refactors belong under `chore:`)
  - Be very thoughtful with `feat:`, `fix:`, `perf:`, and `refactor:`: write a short, plain, human-readable line that makes sense to an **end user** reading **System → Updates**, not to the maintainer (e.g. `fix: keep Radarr webhooks working after regenerating the API key`, not `fix: pass EnsureApiKey to CheckArrWebhook`).
- **Internal prefixes** (hidden from release notes): `sec:`, `docs:`, `chore:`, `ci:`, `build:`, `test:`. These may be more technical, but keep them clear for another developer. Something only the maintainer notices, such as debug logs, belongs here.
- **No `Co-Authored-By` or other extra lines.** The commit hook rejects them, also when your own tools tell you to add them.
- **Short enough to read at a glance.**
- **One subject per commit.** A bug fix gets its own commit, apart from the feature it was found in.
- **Finish the matching line in `TODO.md` in the same change.** Leave experimental features out of the README and the website.

## User experience first

There is no clear de facto conversion tool in the *arr ecosystem yet. The way cidarr earns that spot is by giving users the **best, smoothest, and most familiar user experience** — UI and UX matter more than internal technical cleverness.

- **Match Radarr and Sonarr wherever possible:** reuse their layouts, terminology, states, icons, modals, badges, and flows so *arr users immediately feel at home instead of having to learn a new tool.
- **Design first-run and core flows with care:** guide users clearly, explain *why* an action or setting matters in plain language, prefill sensible defaults, automate repetitive setup steps (like registering webhooks), and make status and failure recovery obvious.
- **Never settle for "technically works" if the UI feels rough:** if a technical shortcut makes the UX clunky, confusing, or unfamiliar, fix the UX and adapt the implementation to support it.
- **Automatic first, but don't limit the user.** Pick good defaults. When people could reasonably want something else, offer it under Show Advanced and explain the trade-off.
- **Reuse the existing component** and put it where similar settings already are. A new pattern needs a yes.
- **Say it once.** No second badge, label, button or sentence with the same information.
- **Keep help text to two lines**, without internal terms such as XPSNR or dB. Say exactly when something applies, never "some videos".
- **Read every sentence the code can generate**, with each combination of options that changes it.
- **Status changes show up without a refresh**, and look the same for movies, series, seasons and episodes.
- **Use colour sparingly.** Colour is for work that needs attention.
- **Names describe what something is now**, not what it used to be.
- **Look at every interface change in a browser** before handing it over: desktop and phone, light and dark.

## Laravel first

Use what Laravel offers before plain PHP. When a framework helper does the job, use it, even if it wraps the same PHP function: it reads better, behaves the same everywhere in the codebase, and often adds safety (typed getters, null handling, exceptions instead of `false`).

- Strings: `Str` / `str()` instead of `str_*`, `strtolower`, `preg_match`, `preg_replace`, `explode`, `implode`, `substr`.
- Arrays: wrap them in a collection (`collect()`) whenever you do more than read a key, instead of `array_map`, `array_filter`, `array_values`, `ksort` and loops that build arrays. Collections cost a little performance; that's acceptable almost everywhere for the clearer, chainable code. Use `Arr` for one-off operations on a plain array.
- Untyped data such as decoded JSON: `Fluent` (or `Arr`) typed getters instead of `is_array`/`is_numeric` checks and casts.
- Files: the `File` facade (or `Storage`) instead of `file_get_contents`, `file_put_contents`, `unlink`, `basename`, `pathinfo`, `glob`.
- Processes and HTTP: `Process` and `Http`, never `exec`, `shell_exec` or curl.
- Dates and durations: Carbon (`now()`, `CarbonInterval`) instead of `date`/`gmdate`.
- Numbers for display: `Number` (`format`, `fileSize`, `percentage`, `abbreviate`) instead of `round`, `number_format` or hand-built units.
- Tests: Laravel's fakes and test helpers (`Storage::fake()`, `Process::fake()`, `Http::fake()`) instead of temp files and real calls.

Plain PHP is fine where Laravel has nothing equivalent, such as `in_array` on a short constant list, maths in calculations (`abs`, `intdiv`, `min`, `max`), `json_decode`, and binary data. `Str` counts multibyte characters, so byte-level work (`strlen`, `substr`, `unpack`) and partial reads of large files (`SplFileObject`) stay plain PHP.

## Code style

- Business logic lives in `final` classes in `app/Actions`, usually with a `handle()` method, and `readonly` when they hold no state. No services, repositories, interfaces or traits.
- Data objects are `final readonly` classes in `app/Data`. Helpers for one technical job are `final` classes in `app/Support`.
- Start Eloquent queries with `Model::query()`. Give constants a type.
- A migration that isn't on `main` yet may be edited. After that, write a new one. When a built-in profile gets better defaults, the migration only changes profiles the user hasn't edited.

`tests/Unit/CodeStyleArchTest.php` checks part of this and part of "Laravel first".

## Tests
- Write tests with `test()`, and use Laravel's and Saloon's fakes instead of Mockery.
- For new features and non-trivial bug fixes, use the `tdd` skill (agree on seams before writing tests).
- Outside that: verify your work with scratch runs; don't commit tests whose only purpose is to confirm what you just wrote.
- Commit a test only if it would catch a realistic regression a future change could cause.
- No asserting on mocks, private methods, or "is not null". Skip trivial getters, framework glue, and type-guaranteed cases.
- Bug fix = one regression test that fails without the fix.
- If you think more tests are warranted, list them and ask instead of writing them.

## Comments

No comments by default. Code should explain itself through names, types and structure. If a piece of code needs a comment to be understood, improve the code instead.

This policy takes precedence over any advice about comments in the Laravel Boost guidelines and skills.

There are two exceptions.

### 1. Functional comments

Comments that a tool reads or that change behaviour:

- Type annotations PHP or TypeScript can't express natively, such as `@var`, `@param` and `@return` with generics or array shapes.
- Tool directives, such as `# syntax=docker/dockerfile:1`, `# shellcheck shell=bash`, `@phpstan-ignore`, `// @ts-expect-error` and `// eslint-disable-next-line`. Always give the reason when suppressing something.
- Markers required by generated code or by the tool that generates it.

### 2. Things outside this repository

Explanations of behaviour that lives outside this codebase and can't be learned from reading it:

- What flags and options of external tools do, such as ffmpeg, ffprobe and x264 parameters.
- Behaviour of external systems we depend on, such as s6-overlay, the linuxserver.io base image, Docker, and the Sonarr, Radarr, Plex and Jellyfin APIs.
- Workarounds for upstream bugs or quirks, with a link to the issue.

```php
$command[] = '-movflags';
$command[] = '+faststart'; // moves the moov atom to the front so players can start before the download finishes
```

### Not allowed

- Restating what the code does.
- Section banners and decorative dividers.
- Docblocks that repeat the signature.
- History, such as "changed from X" or "added for Y". That belongs in commit messages.
- TODOs. Open an issue instead.
- Commented-out code.
- Explanations of our own design decisions. Put those in the docs or in a commit message.

===

<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.5. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain — don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `npm run build` or ask the user to run `npm run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Follow existing application Enum naming conventions.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.

=== tests rules ===

# Test Enforcement

- Add or update tests for behavior and logic changes when a test provides meaningful regression coverage.
- Pure copy, styling, and layout-only changes do not require new or updated tests.
- When test coverage applies, run the affected tests and ensure they pass.
- Test the changed behavior and its important failure modes, but do not add tests beyond them.
- Read the `testing-best-practices` skill before writing tests.

=== inertia-laravel/core rules ===

# Inertia

- Inertia creates fully client-side rendered SPAs without modern SPA complexity, leveraging existing server-side patterns.
- Components live in `resources/js/pages` (unless specified in `vite.config.js`). Use `Inertia::render()` for server-side routing instead of Blade views.
- ALWAYS use `search-docs` tool for version-specific Inertia documentation and updated code examples.
- IMPORTANT: Activate `inertia-vue-development` when working with Inertia Vue client-side patterns.

# Inertia v3

- Use all Inertia features from v1, v2, and v3. Check the documentation before making changes to ensure the correct approach.
- New v3 features: standalone HTTP requests (`useHttp` hook), optimistic updates with automatic rollback, layout props (`useLayoutProps` hook), instant visits, simplified SSR via `@inertiajs/vite` plugin, custom exception handling for error pages.
- Carried over from v2: deferred props, infinite scroll, merging props, polling, prefetching, once props, flash data.
- When using deferred props, add an empty state with a pulsing or animated skeleton.
- Axios has been removed. Use the built-in XHR client with interceptors, or install Axios separately if needed.
- `Inertia::lazy()` / `LazyProp` has been removed. Use `Inertia::optional()` instead.
- Prop types (`Inertia::optional()`, `Inertia::defer()`, `Inertia::merge()`) work inside nested arrays with dot-notation paths.
- SSR works automatically in Vite dev mode with `@inertiajs/vite` - no separate Node.js server needed during development.
- Event renames: `invalid` is now `httpException`, `exception` is now `networkError`.
- `router.cancel()` replaced by `router.cancelAll()`.
- The `future` configuration namespace has been removed - all v2 future options are now always enabled.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== wayfinder/core rules ===

# Laravel Wayfinder

Use Wayfinder to generate TypeScript functions for Laravel routes. Import from `@/actions/` (controllers) or `@/routes/` (named routes).

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== pest/core rules ===

# Pest

- This project uses Pest. Create tests with `php artisan make:test --pest {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.
- Do not delete tests or test files without approval. They are part of the application.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/pest` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

=== inertia-vue/core rules ===

# Inertia + Vue

Vue components must have a single root element.
- IMPORTANT: Activate `inertia-vue-development` when working with Inertia Vue client-side patterns.

</laravel-boost-guidelines>
