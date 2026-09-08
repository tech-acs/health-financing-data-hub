# Manual Steps: Ethiopia NHA 2019/20

This walkthrough uses the consolidated `ethiopia-nha-2019-20.csv` file to exercise the governed source-to-release workflow manually.

These steps assume the application is running with `APP_ENV=local`. Local installations allow the same authorized administrator to create and approve governed work. Production environments require a different user for approval.

Use the administrator account created on the setup page throughout this walkthrough. A new installation gives that user an immediately effective, open-ended administrator role assignment. If this database was installed before that behavior was added, open **System > Access control > Roles**, assign yourself the **Approver** role with today's date as **Effective from**, leave **Effective until** empty, and enter `Local manual workflow approval authority` as the reason.

## Expected result

The primary SHA account should contain twelve detailed rows and reconcile to the same five financing-source subtotals and grand total:

| Financing source | Value (ETB) |
| --- | ---: |
| Donor financing | 43,210,000,000 |
| Government financing | 41,040,000,000 |
| Household out-of-pocket financing | 38,920,000,000 |
| CBHI voluntary prepayment | 1,130,000,000 |
| Private employers and other financing | 3,170,000,000 |
| **Total** | **127,470,000,000** |

The report displays private employers and others as ETB 3.16 billion, while its displayed recurrent and capital components sum to ETB 3.17 billion. The fixture uses ETB 3.17 billion so the account reconciles exactly.

## 1. Prepare the period

Sign in as the administrator created during application setup.

1. Open **System > Reference catalogues > Reporting periods**.
2. Click **Add reporting period**.
3. Enter:
   - Period label: `2019/20`
   - Period type: `Fiscal year`
   - Starts on: `2019-07-08`
   - Ends on: `2020-07-07`
4. Click **Save reporting period**.
5. Confirm that `2019/20` is **Active**.

## 2. Open the accounting round

1. Open **Health Accounts Engine > SHA > Accounting rounds**.
2. Click **Open round**.
3. Enter:
   - Round name: `Ethiopia Health Accounts 2019/20`
   - Description: `Manual reconstruction of the eighth Ethiopia Health Accounts round`
   - Purpose: `Reproduce the principal financing-source totals published in the 2019/20 report`
   - Analytical scope: `National health expenditure for Ethiopia, including current and capital expenditure`
   - Methodology version: `SHA 2011`
   - Reporting currency: `ETB`
   - Currency basis: `Current local currency`
   - Assumptions: `Published aggregate values are governed synthetic source evidence`
   - Limitations: `Aggregate synthetic records do not reproduce institution-level microdata`
   - Preparation notes: `Expected total is ETB 127.47 billion`
   - Reporting period: `2019/20`
4. Click **Open round**.
5. Use the sidebar **Working accounting round** selector to select `Ethiopia Health Accounts 2019/20`.
6. Keep the round open and selected for the rest of the workflow.

## 3. Confirm the provider and source system

The provider record identifies the organization responsible for the source system. Source provenance belongs to the source submission, while authorization evidence belongs to the grant.

1. Open **System > Sources & ingestion > Providers**.
2. Confirm that **Ministry of Health** is available as a provider.
3. Open **System > Sources & ingestion > Ingestion pipelines** and confirm that **Ethiopia National Health Accounts file ingestion pipeline** is **ACTIVE**.

## 4. Create and activate the authorization grant

1. Open **System > Sources & ingestion > Source authorization grants**.
2. Click **Add grant**.
3. Select the existing source system **Ethiopia National Health Accounts**.
4. Enter **Authorization grant name**: `Ethiopia NHA 2019/20 manual reconstruction`.
5. Select these authorized domain concepts:
   - `Donor expenditure`
   - `Government health expenditure`
   - `Out-of-pocket expenditure`
   - `Prepaid health expenditure`
   - `Private health expenditure`
6. Select reporting period `2019/20`.
7. Select geography `national`.
8. Under **Authorized users**, select your administrator account.
9. Under **Permitted operations**, select **Access**, **Staging**, **Review**, **Transformation**, **Retention**, **Reuse**, and **Publication**.
10. Enter data usage terms: `Synthetic aggregate evidence derived from the published Ethiopia Health Accounts 2019/20 report; permitted for testing and demonstration.`
11. Enter **Supporting evidence reference**: `Ethiopia Health Accounts 2019/20 report, Ministry of Health, April 2022`.
12. Set **Effective from** to a date before today and leave **Effective until** empty.
13. Click **Create draft grant**.
14. Click **Submit for review**.
15. On the same administrator account, open the grant under review and click **Activate**.
16. Confirm the grant status is **ACTIVE**.

## 5. Upload and stage the consolidated CSV

Continue as the setup-created administrator.

Complete the following steps once for the consolidated CSV:

1. Open **Data Ingestion > Sources > Source datasets**.
2. Click **Add source dataset**.
3. Under **Data source**, select **Ethiopia National Health Accounts**.
4. Under **Active authorization grant**, select the grant created in the previous section.
5. Under **Concept coverage**, select all five concepts represented in the CSV `concept` column.
6. Select reporting period `2019/20`.
7. Select geography `national`.
8. Enter vintage: `April 2022 publication`.
9. Enter this **Provenance URI**: `https://apps.who.int/nha/database/DocumentationCentre/GetFile/60033121/en`.
10. Select the CSV file from this directory.
11. Leave **Extracted at** at its current timestamp.
12. Click **Upload source dataset**.
13. Confirm the submission status is **STAGED**.
14. Record the submission ID and staged-source ID shown in the register.

Upload this file with these concepts:

| File | Concepts |
| --- | --- |
| `ethiopia-nha-2019-20.csv` | `donor_expenditure`, `government_health_expenditure`, `out-of-pocket_expenditure`, `prepaid_health_expenditure`, `private_health_expenditure` |

The CSV contains twelve detailed rows. Every row is mapped to all four SHA axes (`HC`, `HP`, `HF`, and `FS`), so the resulting account can populate all supported matrix views without double-counting. The detailed rows partition the five original financing-source totals.

If a submission is **QUARANTINED**, stop before continuing. The current register shows the finding count, but its correction flow is not reliable enough for this walkthrough. Verify that the selected concept, period, geography, and CSV contents match exactly, then restart with a clean corrected upload after the UI issue is resolved.

## 6. Create and approve source-of-record decisions

Create one decision for each concept scope represented in the consolidated staged dataset. The same staged dataset may be selected as the candidate for each decision.

1. Confirm `Ethiopia Health Accounts 2019/20` is selected in the sidebar **Working accounting round** selector. The decision form does not contain a round field.
2. Open **Data Ingestion > Sources > Source-of-record decisions**.
3. Click **Add decision**.
4. Select the matching **Upstream decision scope**. Each option inherits its concept, period, geography, and unit from immutable staged source rows.
5. Leave **Default conflict class** as **None**.
6. Confirm the inherited scope summary shows period `2019/20`, geography `national`, and unit `ETB`.
7. Select the consolidated staged source as the compatible candidate. Confirm its **Upstream values** section shows the expected value for the selected concept; candidate values are read-only and cannot be entered manually.
8. For the candidate, select **High**, **Medium**, or **Low** for every criterion: **Authority**, **Authorization**, **Fit**, **Method**, **Completeness**, **Type**, **Uncertainty**, **Timeliness**, and **Reproducibility**.
9. Add decision notes: `Aggregate value copied from Table 2 of the Ethiopia Health Accounts 2019/20 report.`
10. Click **Create decision draft**.
11. Click **Submit for review**.

Use these inherited scopes and values:

| Concept | Period | Geography | Unit | Upstream value |
| --- | --- | --- | --- | ---: |
| `donor_expenditure` | `2019/20` | `national` | `ETB` | `43,210,000,000.00` |
| `government_health_expenditure` | `2019/20` | `national` | `ETB` | `41,040,000,000.00` |
| `out-of-pocket_expenditure` | `2019/20` | `national` | `ETB` | `38,920,000,000.00` |
| `prepaid_health_expenditure` | `2019/20` | `national` | `ETB` | `1,130,000,000.00` |
| `private_health_expenditure` | `2019/20` | `national` | `ETB` | `3,170,000,000.00` |

On the same administrator account, for each decision:

1. Open the **REVIEW** decision.
2. Select its staged CSV as **Source of record**.
3. Leave corroborating evidence empty.
4. Click **Approve source of record**.
5. Confirm the status is **APPROVED**.

## 7. Create and approve cross-walk rules

Continue as the setup-created administrator.

1. Open **Health Accounts Engine > ICHA cross-walks > Cross-walk rules**.
2. Click **Add cross-walk rule**. The **Map a staged dataset** page opens.
3. In **Staged dataset**, select the dataset uploaded in Step 5. Do not select a different upload.
4. Use the **Source lines** list on the right to work through the twelve CSV rows. The currently selected line is shown in the main panel. Match it by its **source label** and **source code**; do not map by value alone.
5. For the selected source line, complete all four ICHA selectors in the same **ICHA allocation** form:
    - `HC`: health care function
    - `HP`: health care provider
    - `HF`: financing scheme
    - `FS`: source of funding
6. Set **Expenditure type** to `CURRENT`, **Split ratio** to `1`, and **Split basis** to `Direct classification from the published financing-source category`. Leave **Effective from** and **Effective until** blank.
7. Click **Save allocation**. This creates one draft cross-walk rule containing all four dimension codes. It is not four separate rules.
8. Confirm the source line shows **Configured** and total allocation `1.000`. The page normally advances to the next incomplete line; if it does not, click the next line in **Source lines**.
9. Repeat steps 4–8 for each of the twelve rows using this exact mapping table:

| Source code | HC | HP | HF | FS |
| --- | --- | --- | --- | --- |
| `NHA_DONOR_HOSPITAL` | `HC.1` | `HP.1.1` | `HF.4.2` | `FS.7` |
| `NHA_DONOR_PREVENTIVE` | `HC.6` | `HP.6` | `HF.4.2` | `FS.7` |
| `NHA_DONOR_GOODS` | `HC.5.1` | `HP.5.1` | `HF.4.2` | `FS.7` |
| `NHA_GOV_HOSPITAL` | `HC.1` | `HP.1.1` | `HF.1.1` | `FS.1` |
| `NHA_GOV_AMBULATORY` | `HC.1.3` | `HP.3.1` | `HF.1.1` | `FS.1` |
| `NHA_GOV_PREVENTIVE` | `HC.6` | `HP.6` | `HF.4.2` | `FS.1` |
| `NHA_OOP_HOSPITAL` | `HC.1` | `HP.1.1` | `HF.3` | `FS.6.1` |
| `NHA_OOP_GOODS` | `HC.5.1.2` | `HP.5.1` | `HF.3` | `FS.6.1` |
| `NHA_CBHI_AMBULATORY` | `HC.1.3` | `HP.3.1` | `HF.2.1` | `FS.5.1` |
| `NHA_CBHI_HOSPITAL` | `HC.1` | `HP.1.1` | `HF.2.1` | `FS.5.1` |
| `NHA_PRIVATE_HOSPITAL` | `HC.1` | `HP.1.1` | `HF.2.3` | `FS.6.2` |
| `NHA_PRIVATE_AMBULATORY` | `HC.1.3` | `HP.3.1` | `HF.2.3` | `FS.6.2` |

The source label and source code are already populated from the selected staged row. Do not change them. The twelve rules should each have split ratio `1`, so the mapping progress should reach `12 of 12 source lines configured`.

On the same administrator account:

1. Open **ICHA cross-walks > Cross-walk rules > Draft**.
2. Confirm there are twelve draft rules, one for each source code in the table above.
3. Approve each draft rule.
4. Open **ICHA cross-walks > Cross-walk rules > Approved** and confirm all twelve rules appear there.

## 8. Transform the staged datasets

Continue as the setup-created administrator.

1. Open **Data Ingestion > Sources > Source datasets**.
2. Before transforming the submission, confirm that the consolidated staged dataset is the approved source of record for each concept scope, its matching cross-walk rules are **APPROVED** and effective for `2019/20`, and the grant remains **ACTIVE** with **Transformation** permitted for your account.
3. Click **Transform** for the consolidated staged submission.
4. Confirm one canonical fact is created for each of the twelve mapped source rows.
5. Open **Health Accounts Engine > ICHA cross-walks > Mapping history > Mapped**.
6. Confirm there are twelve canonical facts with source, staged-payload checksum, cross-walk, and source-decision lineage. Reference inputs do not carry a manually entered checksum.

## 9. Select the facts for the SHA account

Fact selection is now part of SHA-account assembly; there is no separate **Round inputs** page.

1. Keep `Ethiopia Health Accounts 2019/20` selected in the sidebar **Working accounting round** selector.
2. Open **Health Accounts Engine > SHA > SHA accounts**.
3. Click **Add account**. The **Assemble SHA account** form opens.
4. Under **Account scope**, select `Ethiopia Health Accounts 2019/20`, period `2019/20`, and geography `national`.
5. Confirm the **Canonical facts** table lists the twelve approved facts produced in Step 8. The list is filtered by the selected period and geography; it is not populated from the old Mapping history page.
6. Select the checkbox for all twelve facts. The selected fact IDs are submitted with the account form; there is no separate **Select fact** action or confirmation message for each row.
7. Leave the twelve facts selected while continuing with Step 10.

## 10. Assemble and reconcile the SHA account

1. On the **Assemble SHA account** form opened in Step 9, accept the generated **Account version**.
2. Enter **Expected total (optional)**: `127470000000`.
3. Confirm all twelve canonical facts remain selected, then click **Assemble draft account**.
4. Confirm the draft account contains twelve rows.
5. Assembly runs reconciliation automatically. Confirm **Account total consistency** shows expected `127470000000`, actual `127470000000`, difference `0`, and status **PASS**.
6. Confirm the account contains populated HC, HP, HF, and FS coordinates. The five financing-source subtotals and the grand total must remain unchanged.

Confirm every account row includes source-row, staged-source, source-payload checksum, mapping-rule, and source-decision lineage. Confirm there are no unresolved critical quality findings or pending balancing adjustments. A failed historical reconciliation check blocks submission even if a later check passes, so do not repeatedly change the expected total on this account. No balancing adjustment should be necessary.

## 11. Approve the SHA account

On the setup-created administrator account:

1. Click **Submit for review** on the draft account.
2. Confirm the account status is **REVIEW**.

Still on the same administrator account:

1. Open **Governance > Approval inbox > Awaiting my approval**.
2. Open the SHA-account review.
3. Confirm reconciliation passed and lineage is present.
4. Click **Approve**.
5. Confirm the account status is **APPROVED** and it appears under **Release-ready SHA accounts**.

## 12. Assemble and approve the statistical release package

On the setup-created administrator account:

1. Open **Analytics & Publication > Publication > Release packages**.
2. Click **Add package**.
3. Under **Reference period**, select `2019/20`. The selector is populated from approved outputs in the active accounting round.
4. Accept release version `release-v1`.
5. Select geography `national`.
6. Under **Approved SHA accounts**, select the approved account.
7. Leave **This is an explicitly scoped partial package** unchecked.
8. Add accepted limitation: `Synthetic aggregate reconstruction based on published rounded totals; not official source microdata.`
9. Click **Assemble draft**.
10. Confirm the package contains one approved SHA-account output.
11. Click **Submit**.

Still on the same administrator account:

1. Open **Governance > Approval inbox > Awaiting my approval**.
2. Open the release-package review.
3. Confirm the included account remains approved and matches period and geography.
4. Click **Approve**.
5. Confirm the package status is **APPROVED** and it is marked **Current**.

## 13. Verify the release

1. Open **Analytics & Publication > Publication > Release outputs > Published**.
2. Confirm the current package is `release-v1` for `2019/20` and `national`, with one included output and passing data quality.
3. Open **Analytics & Publication > Publication > Release packages > Current** and expand **View manifest** for `release-v1`.
4. Confirm the manifest contains one SHA-account dependency for `2019/20` and `national`.
5. Open **Health Accounts Engine > SHA > Release-ready accounts** and confirm the approved account has twelve rows and passing reconciliation.
6. Open **Health Accounts Engine > SHA > SHA accounts**, expand **View account rows and lineage**, and verify that the twelve values sum to ETB 127,470,000,000.

The current Release outputs page and account-only CSV export do not expose individual SHA facts or the SHA account total.

This account-only package does not require a disclosure clearance. Disclosure clearance is required when restricted derived indicators are added to a package.

## 14. Register and approve a reference input

Create a 2019/20 GDP reference input so the supported `CHE_GDP` indicator can be calculated.

1. Open **Analytics & Publication > Analytics > Reference inputs**.
2. Click **Register reference input**.
3. Enter:
   - Series key: `GDP_CURRENT_ETB`
   - Label: `Gross domestic product, current prices`
   - Source name: `Ethiopian Statistics Service`
   - Period: `2019/20`
   - Value: `1274700000000`
   - Unit: `ETB`
   - Data type: `REPORTED`
   - Version: `reference-2019-20-v1`
4. Enter **Source document URI**: `https://apps.who.int/nha/database/DocumentationCentre/GetFile/60033121/en`, plus the vintage, lineage, and approval context. There is no checksum field; reference-input integrity is represented by its immutable version and provenance metadata.
5. Create the reference input draft.
6. Submit the reference input for review.
7. Open **Governance > Approval inbox > Awaiting my approval**.
8. Open the reference-input review and approve it.
9. Confirm the reference input status is **APPROVED**.

## 15. Create and approve an indicator contract

Use the setup-created administrator account.

1. Open **Analytics & Publication > Analytics > Indicator contracts**.
2. Open **Analytics & Publication > Analytics > Indicator templates** and choose **Use preset** for `CHE_GDP`.
3. The preset populates the contract definition, numerator, denominator, unit, periodicity, calculation method, quality rules, and source-of-record path. Treat these governed fields as locked; do not replace them with manually invented values.
4. Confirm the preset pins the approved SHA account as the numerator dependency and the approved `GDP_CURRENT_ETB` reference input as the denominator dependency.
5. Enter or confirm only the contract version, geography applicability (`national_only`), and any genuinely applicable limitations or scope selections.
6. Create the indicator contract draft.
7. Submit the contract for review.
8. Open **Governance > Approval inbox > Awaiting my approval**.
9. Open the indicator-contract review.
10. Confirm the contract contains both approved dependencies and the preset-derived definition fields.
11. Approve the contract.
12. Confirm the contract status is **APPROVED**.

## 16. Calculate the derived indicator

1. Open the approved indicator contract.
2. Choose period `2019/20`.
3. Choose geography `national`.
4. Calculate the indicator.
5. Confirm one derived result is created.
6. Confirm the result is based on the approved SHA account and GDP reference input and carries both dependency lineages.
7. Confirm the result value is `10 PERCENT`.
8. Confirm the result is marked as a reported/observed result, not modeled or projected.
9. Confirm the derived result is immutable and cannot be recalculated over the same contract/period/geography identity.

## 17. Assemble the indicator release package

Create a new package version because `release-v1` is already approved and immutable.

1. Open **Analytics & Publication > Publication > Release packages**.
2. Click **Add package**.
3. Select reference period `2019/20`.
4. Accept the next release version, expected to be `release-v2`.
5. Select geography `national`.
6. Under **Approved SHA accounts**, select `sha-account-v1`.
7. Under **Indicators**, select the approved `CHE_GDP` derived result.
8. Leave the partial-package option unchecked.
9. Record any accepted limitations.
10. Click **Assemble draft**.
11. Confirm the draft contains two outputs:
    - One approved SHA account
    - One approved derived indicator
12. Confirm the package manifest contains both dependencies.
13. Submit the package for review.
14. Open **Governance > Approval inbox > Awaiting my approval**.
15. Approve the package.
16. Confirm `release-v2` is approved and current for `2019/20`.

## 18. Verify published release outputs

1. Open **Analytics & Publication > Publication > Release outputs > Published**.
2. Confirm the current package is `release-v2`.
3. Confirm the package scope is `2019/20 / national`.
4. Confirm both the SHA-account output and `CHE_GDP` indicator are present.
5. Confirm the indicator value is displayed as `10 PERCENT`.
6. Confirm the output identifies its period, geography, unit, data type, quality status, limitations, and release version.
7. Open **Data Explorer**.
8. Confirm the indicator is available only through the approved current release.
9. Confirm draft, review, superseded, and unapproved outputs are not exposed.
10. Export the approved release output where permitted.
11. Confirm the export contains release metadata and dependency lineage.

## 19. Restricted-indicator disclosure path

This is an optional governance test and should use a separate indicator or package.

1. Create or calculate an indicator marked as restricted.
2. Confirm the restricted result cannot be included in a package without disclosure clearance.
3. Open **Governance > Disclosure clearances**.
4. Select the restricted derived indicator.
5. Complete the assessment for:
   - Re-identification
   - Small-cell risk
   - Geography risk
   - Uniqueness
   - Sensitive groups
   - Differencing/mosaic risk
   - Package-combination risk
   - Audience
   - Source terms
6. Submit the disclosure clearance for review.
7. Approve or generalize the clearance.
8. Assemble a package containing the restricted indicator.
9. Confirm package approval is blocked when clearance is missing, expired, or mismatched to the audience.
10. Confirm package approval succeeds only after valid clearance is present.
11. Confirm the package manifest preserves the indicator and disclosure-clearance lineage.

## 20. Final release verification

1. Confirm `release-v2` is the only current approved package for `2019/20`.
2. Confirm `release-v1` remains available as historical package evidence but is no longer current.
3. Confirm the release manifest contains:
   - The approved SHA account
   - The approved `CHE_GDP` indicator contract
   - The `CHE_GDP` derived indicator result
   - Period and geography
   - Quality and limitation metadata
   - Approval work and approver lineage
4. Confirm the published release output does not expose raw staged payloads.
5. Confirm the account-only output still contains the twelve detailed SHA rows and total of `ETB 127,470,000,000`.
6. Confirm the indicator output is derived from the approved account and not directly from staged source data.
7. Confirm approved-only exports succeed.
8. Confirm draft, review, rejected, superseded, and uncleared restricted outputs are excluded.
