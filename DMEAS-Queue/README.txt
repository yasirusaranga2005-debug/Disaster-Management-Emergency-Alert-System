DMEAS  |  STEP 06
Local database queue and Reverb test  •  Windows PowerShell  •  Node 24

Start in the project web folder. Extract DMEAS-Queue beside web, so the
following command returns True.

    Test-Path ..\DMEAS-Queue\install.php

Part A  •  Check Reverb first

This check does not require a database change. Keep the existing APP_KEY,
Reverb credentials, CACHE_STORE and QUEUE_CONNECTION. Local setup expects
APP_ENV=local and BROADCAST_CONNECTION=reverb. The two Reverb host entries
must be 127.0.0.1. The HTTP and WebSocket ports must agree. Example settings
for port 8080 follow. Update existing lines only once. Do not copy secrets.

    REVERB_SERVER_HOST=127.0.0.1
    REVERB_SERVER_PORT=8080
    REVERB_HOST=127.0.0.1
    REVERB_PORT=8080
    REVERB_SCHEME=http

If you changed the settings, stop composer run dev with Ctrl+C and run
php artisan config:clear before starting it again. Use just one instance.

Terminal 1

    composer run dev

Terminal 2

    node ..\DMEAS-Queue\verify.cjs --socket-only

Expected

    WebSocket OK
    Subscription OK | No job sent

This checks the local handshake and subscription to a fresh public test
channel. No application record is sent. If it fails, check the Reverb
process, host and port. Keep the existing allowed origin restrictions.
Fix the connection before starting part B.

Part B  •  Install in the local demo

Stop composer run dev with Ctrl+C. Pause other workers and schedulers.
Keep a current private demo backup. Use the normal dmeas_app account.
Run each command separately and stop on any error.

    php ..\DMEAS-Queue\install.php

Expect up to five ADD lines. SAME means identical source is installed.
KEEP means a different migration already defines a queue table. Confirm
that migration has already run. If there is a conflict, review the file.
The installer never replaces an existing file. It does not write .env.

    php ..\DMEAS-Queue\install.php --apply
    composer dump-autoload --no-plugins
    php artisan config:clear
    php ..\DMEAS-Queue\test.php

Expect 8 tests and 48 assertions. The test runner checks the forced
SQLite memory and array settings in phpunit.reporting.xml. Do not change
the testing queue setting. Only these tests switch to the in-memory
database queue. TestDox and JUnit reports stay in this extracted folder.

Part C  •  Set up the worker tables

    php ..\DMEAS-Queue\migrate.php

The migration helper is for local MySQL on port 3306, dmeas_db and
dmeas_app@localhost. It checks the connected identity, then prompts for
the local dmeas_migrator password without displaying it. It changes
credentials only within that short-lived process. Keep .env on dmeas_app.
The expected migration names end in

    000033_create_jobs_table
    000034_create_failed_jobs_table

Review the SQL and type YES only for the expected CREATE TABLE operations.
Press Enter to cancel. Existing tables are kept. If there is a migration
history conflict, stop and inspect the status. MySQL DDL can commit one
table before the other. Do not run migrate:fresh, reset or rollback.

After both tables exist, open DMEAS-Queue\setup\grants.sql in MySQL Workbench
on the local demo server. Review and execute it as the local database grant
administrator. This grants the app read, insert and delete access to the
jobs queue, update on two reservation fields and insert on failed_jobs.
No existing grant is revoked. Failed job inspection stays with authorised
database administrators. Keep job payloads, failure records and any private
application data out of screenshots, chat and Git.

Part D  •  Switch the worker

Edit only these three lines in web\.env, keeping each once.

    QUEUE_CONNECTION=database
    DB_QUEUE=dmeas-live
    QUEUE_FAILED_DRIVER=database-uuids

Keep BROADCAST_CONNECTION=reverb. Keep the same APP_KEY. The database
queue uses the default MySQL connection and jobs table. Do not point
DB_QUEUE_CONNECTION or DB_QUEUE_TABLE at another database or table.

In the web terminal

    php artisan config:clear
    php artisan dmeas:queue-check

Expect Queue preflight OK. With no --probe this tests permissions using
zero-row statements and adds no jobs. It does not test for excess grants.
If permission is denied (1142 or 1143), check only the queue grants.
If a table is missing (1146), check migration history first.

    composer run dev

Look for Reverb, server, queue, Vite and scheduler. The queue listener
should use [dmeas-live]. Avoid starting another worker or scheduler.

In a second web terminal

    node ..\DMEAS-Queue\verify.cjs

Expected

    WebSocket OK
    QUEUED | dmeas-live
    PASS | Database queue -> worker -> Reverb -> WebSocket

The client subscribes before requesting one encrypted synthetic job.
The worker sends only a random receipt to a fresh temporary test channel.
PASS requires the receipt to match. A late job expires after 60 seconds.
A failed job may leave a record in failed_jobs. If the test times out,
check [queue] and [reverb], the selected queue, permissions and both
ports. Restart composer run dev after any environment changes. Avoid
sharing logs containing cookies, private keys, tokens or payloads.

Scope and recovery

This establishes a background job path and a local connection test.
It does not exercise a browser, private channels or an actual emergency
alert. Existing polling, the push scheduler, sign-in, OTP, maps and OSRM
are unchanged. Existing synchronous code remains synchronous unless the
code dispatches a queued job. Never send account or incident information
to the public probe channel.

To revert the queue default, stop composer run dev, restore the previous
QUEUE_CONNECTION=sync and the previous DB_QUEUE and QUEUE_FAILED_DRIVER
settings, run php artisan config:clear and restart composer run dev.
Leave the tables and migration history intact. Review any pending jobs
with the database administrator before switching queues. Keep the extracted
folder for repeat tests or store it outside the repository.
