# DMEAS individual testing record

CS6003 • Step 50A • Blank template for the person who performed the checks

Copy this file for each tester. Keep the relevant rows and add any missing component. Record only observations from the run you performed. Use a local demo database, synthetic accounts, and a new exercise report or an appropriate existing demo. Reuse an active test assignment if possible. Avoid real emergency messages, real locations and personal media. Mask identifying details in screenshots.

| Run details | Fill in |
|---|---|
| Tester and component(s) | |
| Build or Git commit | |
| Test date and Sri Lanka time | |
| PHP, browser, device and viewport | |
| Test environment and demo reference | |
| Automated results folder, if run | |

## Browser checks

Use separate sessions for each role. For live updates, keep the destination tab visible. Note the time of the change and the first successful update. Record an unavailable prerequisite as Blocked.

| ID | Component | Action | Expected observation |
|---|---|---|---|
| B01 | Access control | Open /admin/monitoring as a verified Civilian, then as a verified Admin. | Civilian receives 403. Admin can view the monitoring page. |
| B02 | Coordination | In a matching demo office, acknowledge an open referral before assigning anyone. | One receipt appears. The acknowledgement alone creates no team assignment. |
| B03 | Reporting | Submit an Earthquake report in Matara at 5.949139, 80.540771 with severity High. Save the reference. | My reports shows Reported. The shared map has no zone for that reference yet. |
| B04 | Verification | As a different Officer, verify the report after checking the pin. Confirm 1,500 m. | One verified zone shows the confirmed radius. Configured matching offices receive internal referrals. |
| B05 | Alerts | Before B04, save 5.955000, 80.540000 for A and 5.965000, 80.540771 for a separate B account. Check both after B04. | Only A receives the new local alert for this reference. Seeing the zone on the shared map is independent of that alert. |
| B06 | Communication | On a demo assignment, send a short exercise chat as the Officer. Reply as its Responder. | Both accounts see the correct assignment conversation. A Civilian has no access to that chat. |
| B07 | Mapping | Select the new reference on the Civilian incident map, then compare with the Officer records. | The type, district, status and radius agree. The private report title and description are absent from the shared map. |
| B08 | Resource finder | With the original Matara demo points, open Resources after B04 and select Demo Shelter A. | The shelter has an affected-area warning. Affected destinations have no driving preview. Other open areas may affect additional resources. |
| B09 | Analytics | Compare the Matara report and verified counts immediately before B03 and after B04 with the same date range and no unrelated writes. | The report and verification counts each rise by one, even if several offices receive referrals. |
| B10 | Monitoring | As Admin, filter the audit log by the new reference and the correct date. | Submission and verification events appear. Private report description is absent. |

Suggested order for a shared exercise is B01, the baseline for B09, B05 location setup, B03, B04, then B05 results and the remaining checks. Use an authorised demo team for B06. The automated tests use separate temporary data, so their reports will never appear in the browser.

## Actual results

Use Pass, Fail, Blocked or Not run. Link to a redacted screenshot or log and give the observed value, including the reference suffix where helpful. Keep failures alongside retest evidence.

| ID | Actual observation | Result | Evidence file | Issue or retest |
|---|---|---|---|---|
| B01 | | | | |
| B02 | | | | |
| B03 | | | | |
| B04 | | | | |
| B05 | | | | |
| B06 | | | | |
| B07 | | | | |
| B08 | | | | |
| B09 | | | | |
| B10 | | | | |

## Automated evidence

- Record which checks you personally ran and the actual PHPUnit summary.
- Explain one expected outcome, the observed result, and any corrective action.
- Keep local in-process timings separate from browser update time and actual Web Push delivery.
- Record any unresolved failures or limitations before submitting evidence.
