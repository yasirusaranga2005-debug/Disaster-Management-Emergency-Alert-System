# DMEAS | Public facility directory

This update follows the role dashboards and live updates. It supplies a six-site starter list for Matara and Galle. No account, migration, grant, licence key, external API, Docker service or new PHP dependency is required for the directory. Existing admin access is required to publish. The package does not include a database or a backup of any user data.

## Installer 1.1

Use this self-contained replacement if the first preview stopped at change 2 of the alerts page. Neither the old installer nor a manual edit of the alerts page is needed. Do not copy the package web subfolder over the application. Previewing never writes project files.

The installer keeps local wording if the original notice is absent. ADAPT means it recognised a variant. KEEP means a local phrase was left alone. In either case, review the Local alerts page after installation. If the first alert hint is already current, MERGE can be lower and SAME can be higher. All 25 target files are checked. A structural conflict still stops the operation before any project files are written.

## Install on Windows

1. Stop the running Composer development process with Ctrl+C. Extract the archive. Keep the extracted DMEAS-Directory-Fix folder next to the existing web folder. The installer should be one level up from web and inside DMEAS-Directory-Fix. Keep the installer outside the public web root.
2. From PowerShell in web run the preview.

```powershell
php ..\DMEAS-Directory-Fix\install.php
```

3. The first preview on the reference project shows 6 ADD and 19 MERGE. It stops on conflicts. If the preview is clean, run these commands one at a time. Stop on an error.

```powershell
php ..\DMEAS-Directory-Fix\install.php --apply
composer dump-autoload --no-plugins
php artisan config:clear
php artisan route:clear
php artisan view:clear
php artisan route:list --name=routing.resources.places
php ..\DMEAS-Directory-Fix\test.php --check
php ..\DMEAS-Directory-Fix\test.php
composer run dev
```

The installer saves original edited files under storage/app/dmeas-directory-* with double underscores replacing directory separators. Keep this backup private. It leaves .env and database rows unchanged. The test runner checks the forced in-memory SQLite configuration in phpunit.reporting.xml. It runs the new DirectoryPlacesTest only. It writes a local evidence folder next to test.php. Never run database refresh tests on the shared MySQL database. The two existing interface tests for the route preview and suggested radius now assert the revised wording. There are no changes to the decision rules.

## Publish reviewed sites

1. Hard-refresh the browser. As an active, verified Administrator open Resources → Manage resources → Review public facilities. Direct path is /emergency-resources/manage. Opening this list writes nothing.
2. Compare the institution, site and coordinates against the linked sources and local knowledge. A site marker may be a campus or building centre. Confirm any usable entrance separately. Leave uncertain locations unchecked. In particular, the Matara municipal council directory supplies a contact for enquiries. The Matara fire station pin comes from a third-party directory. Confirm it with the council before publication. Do not call emergency numbers to test the app.
3. Select the checked sites, tick the review confirmation and choose Publish selected. Each site becomes an active revision in resource_versions. No agency will be contacted, assigned, or registered as a user. No evacuation route is created. A batch with an unavailable district or a changed match is rejected as a whole.
4. Existing items, including inactive ones, stay intact. A matching key, a recognised name in the same district, or a non-sample entry of the same type within 65 metres in that district can block a candidate. Use the link to inspect the match. A nearby facility may be a different building. Confirm it before deciding whether to use the existing entry or Add new. The matching rule cannot detect every spelling or location. If an existing Karapitiya Hospital row is hidden due to an old sample description, check its details and pin before editing it. Do not rename a fictional destination to pass it off as a real site.
5. To correct a pin or hide a facility use the existing editor and Save version. Inactive entries leave the finder while previous revisions stay available to the Administrator. Close the form without publishing to cancel. Check the directory before retrying a request after network loss.
6. As a Civilian open Resources. Try district Galle and resource type Fire & rescue, then clear and search for Karapitiya. Search uses the public name, type, district and description. Show map loads the existing map services. List view needs no map tiles. The location panel measures from the chosen point. Area checks, previews and location consent keep their existing rules. No live bed, vehicle or road availability is implied.

## What changed

- The four role dashboards link to emergency services. Generic coursework notices have been removed from the main pages and device notification text. A service worker update can take another visit after closing the old tabs. Test pushes remain identified.
- The finder can filter Police and Fire & rescue. Both use the existing Response unit database type. For additional stations use Response unit with the word Police or Fire in the public name. Hospital is a separate existing type. Include an accurate public address and coordinates in each entry. The program does not sync public directories automatically.
- The directory omits DEMO- keys, names beginning with Demo, Test, Fictional or Sample, and selected old training descriptions by default. The admin list marks these as Hidden sample. Review the remaining records manually. This is a display filter and does not erase old incidents, resource versions, maps, or evidence. To test the original drill fixtures locally, set DMEAS_SHOW_SAMPLE_RESOURCES=true and clear cached configuration. Remove this setting afterwards. Automated testing uses sample fixtures by default.
- Dashboard, map and local alert displays mark numbered TEST, DEMO and DRILL title prefixes with a compact Test label. For example, TEST 004 is marked. This is a naming hint. It cannot detect every test or establish whether a report is real. Test cases still count and can trigger the existing alerts and zone checks. Keep real recipients out of the test database. Keep mock records in a separate environment before any public release.
- The site directory and the authority dispatch rules remain separate. Public place markers are not live responder positions. A preview relies on the existing routing settings. It does not establish that a road or an entrance is open.
- This package changes labels, resource search and directory publication. It does not establish official endorsement or production readiness. See SOURCES.md for coverage and location provenance.

## Recovery

To hide a published entry use Inactive in Manage resources. To revert the files, stop development processes and compare your changes to the installer backup. Restore the original files to their matching paths. Remove only the six newly added files listed by the initial preview if they have no later edits. Refresh the autoloader and caches as above. Restoring the previous code also restores its visibility rules for old sample entries. Database history is intentionally retained.
