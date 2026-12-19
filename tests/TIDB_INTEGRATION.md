# TiDB integration checks

These checks run the real API against a disposable TiDB database. They create temporary users and announcements, run the authenticated API operations, and remove only the rows created by the test. The script refuses to run unless `RUN_TIDB_INTEGRATION_TESTS=YES`, the database name ends in `_test`, and the database starts with no users, announcements, or snapshots.

## PHP runtime

Use PHP 8.4 locally to match `Dockerfile.vercel` (PHP 8.4). WampServer provides PHP 8.4 add-ons; install the 64-bit add-on matching the installed WampServer architecture, then invoke its `php.exe` directly. Enable `pdo_mysql`, `curl`, `mbstring`, `openssl`, and `mongodb` in that PHP installation. PHP 8.1 can lint the source, but Composer's `^8.2` requirement prevents installing the project dependencies under PHP 8.1.

From the project root, install the Composer dependencies with the PHP 8.4 environment. Do not lower the PHP requirement in `composer.json`.

## Prepare a disposable database

1. Create a separate empty MySQL-compatible TiDB database named, for example, `quick_annonce_test`.
2. Select that database in the TiDB Cloud SQL editor and run `quickannonces_tidb_database.sql`. Do not run it against a populated database.
3. Keep the production `.env` untouched. Set the `TEST_DB_*` variables in the current PowerShell session to the test database host, port, name, user, password, and optionally CA path.

The schema setup creates the application tables and initial categories only. It omits stored routines and triggers, creates the Tanger view, and leaves the optional FULLTEXT index separate. TiDB Cloud CHECK enforcement is plan/configuration dependent; see the comments in the setup SQL.

## Run

```powershell
$php84 = 'C:\path\to\php8.4\php.exe'
$env:RUN_TIDB_INTEGRATION_TESTS = 'YES'
$env:TEST_DB_HOST = 'your-test-cluster-host'
$env:TEST_DB_PORT = '4000'
$env:TEST_DB_NAME = 'quick_annonce_test'
$env:TEST_DB_USER = 'your-test-user'
$env:TEST_DB_PASSWORD = 'your-test-password'
# Optional if the project root ca.pem is not the test cluster CA:
# $env:TEST_DB_CA = 'C:\path\to\test-ca.pem'
& $php84 tests/tidb_api_integration_test.php
```

The script uses verified TLS, starts a local PHP built-in server with only the `TEST_DB_*` connection settings, and exercises registration/login, listing creation, snapshot creation, approval/rejection, expiration, maintenance, and all admin reports. It cleans up its test rows on normal completion or failure. If the process is forcibly terminated, inspect the disposable database and remove any rows with the generated `qa_tidb_` title/email prefix before rerunning.
