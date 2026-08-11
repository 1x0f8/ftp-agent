# Contributing

Thanks for helping make FTP Agent safer and more useful on constrained hosting.

## Before changing code

- Open an issue before a large feature or security-boundary change.
- Keep the PHP 8.2 baseline and the Composer-free runtime.
- Preserve the separation between `public/`, private application code, writable state, and editable site roots.
- Do not add telemetry, hosted dependencies, or outbound services without explicit documentation and opt-in behavior.

## Development checks

Run these before opening a pull request:

```bash
php bin/doctor.php
php tests/smoke.php
```

Lint every PHP file:

```bash
find bin config public src tests -name '*.php' -print0 | xargs -0 -n1 php -l
```

On PowerShell:

```powershell
Get-ChildItem bin,config,public,src,tests -Recurse -Filter *.php | ForEach-Object { php -l $_.FullName }
```

HTTP security tests require the disposable test configuration described in the README. Never run `tests/create-test-env.php` over an existing deployment; it refuses to overwrite `.env`.

## Pull requests

Keep changes focused, explain their security impact, add tests for behavior changes, and update the README or changelog when users need to act differently.

By contributing, you agree that your contribution is licensed under the MIT License.
