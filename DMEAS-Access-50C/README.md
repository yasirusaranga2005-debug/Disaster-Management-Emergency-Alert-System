# DMEAS • Step 50C
## Security and access control tests

This package runs against the Laravel project with the Live, Profile, Resource Manager, Charts and Nearby updates. It uses the installed PHP CLI, PHPUnit and project dependencies. No installer, administrator account, Docker service or MySQL migration is needed.

### Run from Windows PowerShell

1. Extract the folder beside the existing web folder. Check that web/artisan and DMEAS-Access-50C/run.php are at the same depth. Open a PowerShell terminal in web.
2. Check the project files, PHP extensions and forced test configuration.

```powershell
php ..\DMEAS-Access-50C\run.php --check
```

Continue only after Preflight OK. If configuration or routes are cached, follow the corresponding message and repeat the check. A configuration mismatch requires reviewing phpunit.reporting.xml. Keep .env, the real APP_KEY, database credentials and grants unchanged.

3. Run the suite.

```powershell
php ..\DMEAS-Access-50C\run.php
```

4. Find the new evidence folder printed by the runner. Open report.html locally or print it to A4 with browser headers and footers off. For coursework, use the output generated on your own machine and retain the run ID. The package contains no prefilled results.

### Interpret the checks

A completed passing run reports 34 PHPUnit tests, 243 distinct GET access comparisons and zero mismatches. Assertion totals can vary with the installed version. A partial run is flagged for review. The runner checks that the complete suite and matrix were recorded. If a test fails, retain the output and check the first failing test before retrying.

- The main matrix exercises 37 GET endpoints for a guest and the four active, verified roles. Guest requests use JSON headers. A separate check covers redirection to the login page.
- Unverified and inactive account checks each cover 29 additional combinations. Only feeds normally available to each role are tested for those states.
- The expected response totals are 72 allowed (200), 37 requiring sign-in (401) and 134 forbidden (403). A 403 is a pass when the role should be refused. The 243 comparisons are included in the test assertions.
- Other checks cover alerts, profile changes, ownership, private channels, release of assigned teams, service publication and deactivation, location privacy, consent and report exports. The checks compare expected outcomes with real Laravel responses and verify selected database effects.

### Evidence files

| Local file | Contents |
| --- | --- |
| report.html | Printable role matrix and per-test results |
| access-matrix.csv | Expected and observed HTTP statuses for each role and GET request |
| summary.txt | Run time in UTC, versions, totals and completion status |
| checks.txt | Individual PHPUnit results |
| results.xml | Raw JUnit results, potentially including file paths and failure details |

Keep the evidence folder private. Review it before sharing. For troubleshooting, share the first test name and a redacted error message. Exclude tokens, account information, SQL dumps and environment files.

### Test limits

The runner requires the forced SQLite memory database, array sessions, cache and mail, and a synchronous queue. It sets a temporary key in the test process and checks the effective configuration before refreshing test tables. It uses synthetic users and simulated broadcasting. Laravel may compile its normal local view cache. The package does not edit application code or access the demo MySQL data.

These tests cover the named Laravel workflows. They do not measure production security, MySQL grants, real push or GPS delivery, browser CSRF behaviour, road network availability or performance under load.
