# wpm – WordPress Package Manager

**wpm is for everybody who wants to manage WordPress websites with Git and Composer** – without giving up the familiar WordPress file structure. If you want to keep your site in a Git repository, review changes to core, plugins, and themes before they go live, and deploy them with confidence, wpm is made for you.

wpm manages WordPress core, plugins, and themes the way package managers manage dependencies everywhere else: declared in a manifest, resolved into a lock file, and reproducible on every machine. It uses Composer under the hood, but keeps the classic WordPress file tree in `web/`, so your site still looks and behaves like an ordinary WordPress installation. Premium plugins without a Composer repository are first-class citizens: install them from a local ZIP archive or fetch their updates from your production server.

wpm manages files only. It does not activate plugins or themes and never touches the WordPress database.

## Installation

### Requirements

- PHP 8.2 or newer with the `zip` extension
- [Composer](https://getcomposer.org/)
- Optional: an SSH client, if you want wpm to fetch updates from a production server

### Install wpm

```sh
git clone https://github.com/philippze/wpm.git
cd wpm
composer install --no-dev
```

Then make the `bin/wpm` executable available in your `PATH`, for example:

```sh
ln -s "$PWD/bin/wpm" ~/.local/bin/wpm
wpm help
```

If Composer is not in your `PATH`, point wpm to it with the `WPM_COMPOSER` environment variable. A custom SSH executable can be set with `WPM_SSH`.

## Getting started

A wpm project is a directory that contains these files:

| File                 | Purpose                                                              |
|----------------------|----------------------------------------------------------------------|
| `wpackage.json`      | Declared version constraints for core, plugins, and themes, plus optional production settings. |
| `wpackage-lock.json` | Resolved versions and hashes of all managed files.                   |
| `composer.json`      | Composer requirements, maintained by wpm.                            |
| `composer.lock`      | Composer's lock file.                                                |
| `vendor/`            | Package sources installed by Composer.                               |
| `web/`               | The classic WordPress file tree – this is your document root.        |

Commit `wpackage.json`, `wpackage-lock.json`, `composer.json`, and `composer.lock` to Git. Files that come from Composer are ignored automatically in `web/`. Packages installed from ZIP archives are not, so commit them too.

### Install a new WordPress website

```sh
mkdir mysite && cd mysite
wpm init
wpm install core
wpm install theme twentytwentyfive
wpm install plugin akismet@^5.3
wpm install plugin ./downloads/premium-plugin.zip
```

`wpm init` creates `wpackage.json`, adds wp-cli to the Composer requirements, and writes a root `.htaccess` that routes HTTP requests to `web/`. An existing root `.htaccess` is left unchanged. In interactive mode, it also asks for optional production settings (see below). `wpm install core` puts WordPress into `web/`. After that, create `web/wp-config.php` and run the WordPress installer as usual – or use the bundled wp-cli:

For security, configure your web server's document root to `web/` whenever possible. The root `.htaccess` is only a fallback for hosts where that is not possible. It deliberately omits an `<IfModule mod_rewrite.c>` guard, so Apache returns an error instead of serving project-root files if `mod_rewrite` is unavailable. This fallback only works when Apache allows `.htaccess` overrides; nginx and Apache with `AllowOverride None` ignore it, so configure those servers to use `web/` as the document root.

```sh
wpm wp config create --dbname=mysite --dbuser=mysite --prompt=dbpass
wpm wp core install --url=https://mysite.test --title="My Site" --admin_user=admin --admin_email=me@example.com
```

`wpm wp …` passes all arguments to wp-cli and uses `web/` as the WordPress path by default.

### Bring an existing WordPress website under wpm

Move the existing WordPress installation into a `web/` directory inside your project, then:

```sh
wpm init                         # suggests a core constraint based on the installed version
wpm install core                 # adopts the existing core files
wpm install plugin akismet       # adopts a plugin that is available via Composer
wpm install plugin ./web/wp-content/plugins/updraftplus
wpm install ./web/wp-content/themes/my-theme
wpm import --dry-run             # lists all unmanaged plugins and themes
wpm import --force               # adopts listed packages through Composer when available
```

Use `wpm install plugin|theme <path>` to bring an existing directory under wpm as local files. The directory must be directly inside `web/wp-content/plugins/` or `web/wp-content/themes/`; when the type is omitted, wpm infers it from the parent directory. These files are registered with their current version and hash, but are not copied or changed. The existing `wpm import plugin|theme <name>` form remains available as a shorthand for local registration.

For a complete takeover, `wpm import --dry-run` lists unmanaged plugins and themes without changing anything. Run `wpm import` to review the list and confirm; wpm first tries to adopt each Composer-compatible package through Composer and registers packages unavailable through Composer or with an incompatible name as local files. `--force` skips confirmation of the candidate list, but does not bypass the separate confirmation required before overwriting changed Composer-managed files.

### Update a website

```sh
wpm update                       # update everything within the constraints in wpackage.json
wpm update core
wpm update plugin akismet
wpm update plugin premium-plugin ./downloads/premium-plugin.zip
```

`wpm update` never changes `wpackage.json`. It resolves the newest versions that match your constraints and records them in `wpackage-lock.json`. To allow a new major version, change the constraint, for example `wpm install plugin akismet@^6.0`.

Before overwriting a package, wpm checks its files against the recorded hash. If someone has edited the files locally, wpm shows you the change and asks for confirmation (`--force` skips the question). While files are being replaced, WordPress is put into maintenance mode.

A core update may require a WordPress database update afterwards, for example with `wpm wp core update-db`.

### Uninstall a plugin or theme

```sh
wpm uninstall plugin akismet
wpm uninstall theme my-theme
```

`wpm uninstall` removes the package from `wpackage.json` and `wpackage-lock.json`, removes Composer requirements when the package is Composer-managed, and deletes its directory under `web/`. Changed files require confirmation; use `--force` to skip that prompt. wpm checks active status through wp-cli when available: an active plugin requires confirmation, and an active theme or its parent cannot be removed without `--force`. This check only reads WordPress state; wpm does not deactivate packages or change the database. If wp-cli or the database is unavailable, the check is skipped with a warning.

The lock file records a removal tombstone. Commit it with the other project files; a bare `wpm install` on another machine will remove the corresponding `web/` directory, after checking its hash and active status. Changed files require confirmation there too, or can be removed with `--force`. ZIP/local-file packages are part of Git, so commit their deletion as well.

On another machine – a colleague's laptop or the production server – restore exactly the recorded state with:

```sh
git pull
wpm install
```

A bare `wpm install` runs `composer install`, copies changed packages into `web/`, and verifies the hashes of ZIP-managed packages. It never resolves new versions.

### Production settings

`wpackage.json` can contain an optional `production` section:

```json
{
    "production": {
        "siteurl": "https://www.example.com",
        "ssh": "user@host:/var/www/mysite",
        "composer": "/usr/local/bin/composer"
    },
    "core": "^6.9",
    "plugins": {},
    "themes": {}
}
```

You can set these values with `wpm init --siteurl=… --production-ssh=… --production-composer=…`. When `production.ssh` is configured, `wpm update` also retrieves updates of ZIP-managed plugins and themes from the production server.

## Typical use cases

- **Version your site with Git.** The lock files describe the exact state of core, plugins, and themes. The repository stays small because Composer-managed files are not committed.
- **Update locally, deploy safely.** Run `wpm update` on your development machine, test the result, commit the lock files, and run `wpm install` on the server. The server gets exactly what you tested.
- **Premium plugins without a Composer repository.** Install them from the ZIP archive you downloaded from the vendor. wpm tracks their version and hash like any other package.
- **Premium plugins licensed for the production domain.** Many premium plugins only deliver updates to the domain they are licensed for. wpm downloads these updates through your production site via SSH – and you test them locally before they go live.
- **Detect unexpected changes.** Because wpm records a hash for every managed package, it notices when files have been modified – by a colleague, a hotfix on the server, or something worse.
- **Take over a legacy site.** Import an existing installation step by step without breaking it, and get a reproducible setup in the end.

## Cover Complexity with Magic: the principles behind wpm

Composer-based WordPress setups are powerful, but they usually force you to restructure your site: WordPress in a subdirectory, a custom `wp-content` location, a new `wp-config.php`. wpm takes the opposite approach. The complexity is still there, but wpm hides it behind a few simple commands. These are the principles:

- **The classic WordPress file tree stays.** `web/` looks like any WordPress installation. Hosting, backups, plugins with hard-coded paths, and the people who maintain the site don't need to learn anything new.
- **Composer works under the hood.** Core comes from `roots/wordpress-no-content`, plugins and themes from the [WP Packages](https://repo.wp-packages.org) repository. Composer resolves versions into `vendor/`, and wpm copies the files into `web/`.
- **Two files describe the site.** `wpackage.json` says what you want, and `wpackage-lock.json` says what you have, including a hash of every managed package.
- **Nothing is overwritten silently.** wpm compares the files with the recorded hashes and asks before replacing anything that has changed.
- **Files only.** wpm does not activate or deactivate plugins and themes, and it never changes the database. For everything else, `wpm wp` gives you wp-cli.
- **ZIP archives are packages too.** Not every plugin lives in a Composer repository, and wpm doesn't pretend otherwise.

## Limitations and project status

wpm is young and under active development. Things to be aware of:

- wpm does not handle the database. Activating plugins, running database migrations, and syncing content are up to you – for example with `wpm wp`.
- To install a plugin or theme for the first time, it must be available in the WP Packages repository, as a ZIP archive, or already exist under `web/wp-content/plugins/` or `web/wp-content/themes/`. Once it is managed by wpm, it can also be updated in other ways, for example via the production server.

Run `wpm help` for an overview of all commands and `wpm help <command>` for details.

## Contributing and testing

Everybody is welcome to contribute! The most valuable thing right now is testing wpm on real-world sites: different hosters, legacy installations, unusual premium plugins. If something doesn't work as expected, please [open an issue](https://github.com/philippze/wpm/issues) and describe your setup.

Pull requests are welcome too. To run the test suite:

```sh
composer install
composer test
```

## License

wpm is released under the [MIT License](LICENSE).
