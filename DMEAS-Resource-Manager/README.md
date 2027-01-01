# DMEAS Resource Manager 2

This update is for the Laravel project with Directory 1.1 already installed. It changes the administrator's Manage resources screen. The installer does not connect to MySQL, import facilities, delete records, change permissions or edit the environment settings. Existing published entries and their history stay in place.

## Install from Windows PowerShell

1. Stop the development processes with Ctrl+C. Keep a copy of any local work.
2. Extract the ZIP into the project root. The folder containing this README and install.php should sit next to the existing web folder. Do not copy the inner web folder over the project.
3. Open a terminal in the project's web folder. Preview the changes.

```powershell
php ..\DMEAS-Resource-Manager\install.php
```

A fresh installation normally reports ADD 9 and MERGE 5. SAME indicates a matching file. A conflict stops the preview before any project file is written. Keep the reported file and compare it with your local edits. Do not force an overwrite.

4. If the preview succeeded, run the following commands one at a time. Stop on error.

```powershell
php ..\DMEAS-Resource-Manager\install.php --apply
composer dump-autoload --no-plugins
php artisan config:clear
php artisan route:clear
php artisan view:clear
php ..\DMEAS-Resource-Manager\test.php
```

The test runner checks the forced testing environment in phpunit.reporting.xml before it runs the ResourceManager tests with SQLite in memory. It saves results in a new evidence folder beside the installer. The new test suite has 12 tests. No database migration, OSRM process, extra package or new database grant is required.

5. Start the app and sign in with an active, email-verified Administrator account.

```powershell
composer run dev
```

Open Resources → Manage resources. Reload an old tab with Ctrl+F5.

## What to check

- The default directory excludes entries identified as examples by the existing DirectoryPlaces rules. The screen counts matching resources and displays up to 12 per page. Status refers to the resource's own setting. An inactive district also hides its resources from the public finder.
- Search by name, district or type. Select a district, type and status together, then use Apply. Reset clears the filters. Response unit includes Police and Fire & rescue.
- Import Resources opens the existing Matara and Galle selection. It reads the local catalogue. It does not upload a spreadsheet or fetch live data. Expand existing matches to inspect possible duplicates. Select only facilities you have verified, then confirm the review and choose Publish selected. This adds listings only. It neither dispatches a team nor approves a road route.
- Add new opens an inactive entry by default. Edit opens a saved resource and its version history. Unapproved routes stay hidden. Check the route again before approving it after an edit.
- Deactivate opens a review page. Cancel returns without saving. Confirm deactivation creates an inactive version and preserves earlier versions. An existing route becomes a draft. To restore a resource, filter by Inactive, open Edit, choose Active and save the new version.
- The preview folder shows example screens rendered from an isolated test database. No action in the installer publishes the remaining facility. A possible match is excluded from the selectable list to prevent duplicates.

## Installation records

The first successful merge saves the original five files under the timestamped storage/app/dmeas-resource-manager-* folder reported by the installer. Keep that backup private. The backup contains code only. The original finder.manage template is left untouched. The controller now renders finder.manager. The five merges update the controller, the resource routes, the shared service label helper and the two existing feature suites that check the previous screen.

To revert this code update, stop the development processes, compare any later edits, and restore the five original files from that installation's backup to the corresponding project paths. Each double underscore in a backup filename represents a folder separator. Remove only files marked ADD in that same installation if they are unchanged. Refresh autoloading and clear the three caches again. Reverting code does not reverse a resource version that an administrator deliberately saved.
