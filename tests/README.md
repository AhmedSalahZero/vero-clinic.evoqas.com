# Tests

| Folder | What it checks | Needs |
|---|---|---|
| `tests/Unit` | The calculations and small rules, one by one, with numbers worked out by hand | PHP |
| `tests/Feature` | The real server: who may do what, what is refused, what is saved, what goes to the books | PHP, a test database |
| `tests/Security` | The doors: sign-in, other clinics, other branches, strange input, private data | PHP, a test database |
| `tests/js` | The screens in a simulated browser: what is shown and what each button sends | Node |
| `tests/js/guards` | Every page with what the server really sends it, in English and Arabic | Node, `tests/Fixtures` |
| `e2e` | The real screens in Chromium, as each role: whole jobs, every screen, every save | A scratch database, Playwright. See `e2e/README.md` |
| `tests/Fixtures` | Not tests: the answers that the tests compare with, most of them worked out by hand | |
| `tests/Concerns` | Not tests: helpers that build a clinic, sign people in and make records | |

## Set up once

```
composer install
npm install
```

The tests empty their database at the start. Give them one of their own, never the real one:

```
CREATE DATABASE vero_clinic_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

To use another server, user or database name, copy `phpunit.xml` to `phpunit.local.xml`, change the copy and add `-c phpunit.local.xml` to the commands below. That file is not in git. Do not run `php artisan config:cache` on a computer that runs tests: the tests would read the real settings. `TestSetupTest` checks this.

## Run

```
XDEBUG_MODE=off php vendor/bin/phpunit                                    # all PHP tests
XDEBUG_MODE=off php vendor/bin/phpunit --testsuite=Unit                   # Unit, Feature or Security
XDEBUG_MODE=off php vendor/bin/phpunit tests/Feature/InvoicesTest.php     # one file
npm test                                                                  # all screen tests
npx vitest run tests/js/guards                                            # one folder
npx vitest run --coverage                                                 # how much of the screens is tested
```

Two PHP runs at the same time need two databases, and `TEST_TOKEN=2` in front of the second one: it gives that run its own folder for uploaded files, or one run deletes the files of the other. On a busy computer add `--testTimeout=60000` to vitest.
Slow files, some minutes each: `HostileInputSecurityTest`, `RefusalsForTheScreensTest`, `ManyRecordsTest`, `RandomOperationsTest`, `GoldenMonthTest`, `refusals.spec.js`.

The browser scripts are run one by one, see `e2e/README.md`. Their pictures go to `storage/e2e-run`, never into the tests folder.

## Saved answers

- The sheets in `tests/Fixtures/*.json` are written by hand from the business rules. When a test does not agree with a sheet, find out which one is right before changing either.
- `tests/Fixtures/pages` and `tests/Fixtures/refusals.json` are written by the server. After a change of a page or of a form's rules, write them again, look at the difference, then run the guards:

```
UPDATE_FIXTURES=1 XDEBUG_MODE=off php vendor/bin/phpunit tests/Feature/PagesForTheScreensTest.php
UPDATE_FIXTURES=1 XDEBUG_MODE=off php vendor/bin/phpunit tests/Feature/RefusalsForTheScreensTest.php
npx vitest run tests/js/guards
```

- `tests/Fixtures/golden/month.json` is worked out by `make.py` in the same folder, outside the app.

## What has to be added with new work

| New | Fails until you add it |
|---|---|
| An address that writes | A correct request in `forms()` of `tests/Concerns/FillsClinic.php`. The hostile input and the refusals then try it by themselves |
| A page | Its saved data (`UPDATE_FIXTURES=1`, see above) |
| A box in a form | Its message on the page, and `refusals.json` written again |
| A test file, a helper or a browser script | A line in this file |

## The files

### Unit

| File | What it checks |
|---|---|
| `tests/Unit/AgingMathTest.php` | Who owes how much and how late |
| `tests/Unit/AllergyCheckTest.php` | When a prescribed drug raises the allergy alert |
| `tests/Unit/SharedListTest.php` | Two people keep one list: each save writes only what that person changed |
| `tests/Unit/AnalysisMathTest.php` | The sums behind the analysis reports |
| `tests/Unit/AttendanceMathTest.php` | What each day of a month is for one employee: present, off, leave, absent, late, overtime |
| `tests/Unit/BookingRulesTest.php` | When two appointments overlap and which times are free |
| `tests/Unit/ClaimMathTest.php` | Insurance claims: what an invoice still waits for, how a payment is shared, the tax withheld |
| `tests/Unit/ClosingMathTest.php` | Which months can be closed or opened again, and the entry at the end of the year |
| `tests/Unit/CommissionMathTest.php` | What a doctor earns on one invoice |
| `tests/Unit/CoverageRulesTest.php` | How a contract splits a price between the patient and the insurer |
| `tests/Unit/CreditMathTest.php` | Credit notes, what a patient still owes, and who may give money back |
| `tests/Unit/DashboardMathTest.php` | The small sums behind the dashboards |
| `tests/Unit/DepreciationMathTest.php` | Depreciation of an asset, and the entries for buying and selling it |
| `tests/Unit/DesignSystemCssTest.php` | The stylesheet files: every shared class and colour is there |
| `tests/Unit/DiagnosisNamesTest.php` | When two names on the diagnosis list are the same one |
| `tests/Unit/FundingMathTest.php` | How an asset is paid for: payment plan, installments, bank loan |
| `tests/Unit/ImportValuesTest.php` | How the cells of an imported file are read: numbers, dates, phones, yes and no |
| `tests/Unit/InvestigationFlowTest.php` | The steps of a lab request and a scan, and who may do each one |
| `tests/Unit/InvoiceMathTest.php` | The money of an invoice: discount, VAT, insurer share, and its journal entry |
| `tests/Unit/LeaveMathTest.php` | The working days of a leave and what is left of the year |
| `tests/Unit/LedgerMathTest.php` | Running balance, trial balance and reversals |
| `tests/Unit/OpeningMathTest.php` | How opening balances become entries |
| `tests/Unit/PackageMathTest.php` | What each session of a prepaid package is worth, and cancelling a package |
| `tests/Unit/PatientRulesTest.php` | Phone comparison, names, age, and what is kept about who pays |
| `tests/Unit/PayablesMathTest.php` | Supplier bills, expenses, and cash that never goes below zero |
| `tests/Unit/PaymentMathTest.php` | What a payment settles and how it is posted, with exchange differences |
| `tests/Unit/PayrollMathTest.php` | The pay of one employee for a month and the entry it makes |
| `tests/Unit/PermissionRulesTest.php` | Which role starts with which permission |
| `tests/Unit/PostingRulesTest.php` | When an entry may be posted, document numbers, and the discount each role may give |
| `tests/Unit/QueueFlowTest.php` | The steps of the waiting room and when a wait turns red |
| `tests/Unit/ResultFlagsTest.php` | When a lab value is marked low, high or normal |
| `tests/Unit/ScheduleRulesTest.php` | How the working week of a doctor becomes bookable times |
| `tests/Unit/ServiceRulesTest.php` | The margin of a service, its category and its code |
| `tests/Unit/ShiftMathTest.php` | The cash drawer: expected cash, the difference and its entry |
| `tests/Unit/SpreadsheetReaderTest.php` | Reading Excel and CSV files from different programs |
| `tests/Unit/StatementMathTest.php` | Profit and loss, balance sheet and cash flow |
| `tests/Unit/SubscriptionRulesTest.php` | The price and the last day of a subscription |
| `tests/Unit/TestIndexTest.php` | This file names every test, helper and browser script, and nothing that is gone |
| `tests/Unit/TestSetupTest.php` | The tests can never reach real data, and no browser output lands in the tests folder |
| `tests/Unit/TranslationsTest.php` | English and Arabic server messages have the same keys |
| `tests/Unit/VatMathTest.php` | The VAT return of a month |
| `tests/Unit/VitalsRulesTest.php` | BMI and the marks on vital signs |

### Feature

| File | What it checks |
|---|---|
| `tests/Feature/AgingTest.php` | Who owes the clinic and who the clinic owes, and that the list agrees with the books |
| `tests/Feature/AppointmentsTest.php` | Booking, moving and cancelling an appointment, and the waiting list |
| `tests/Feature/AssetFinancingTest.php` | Buying an asset on credit, in installments or with a loan |
| `tests/Feature/AssetsTest.php` | The asset register, the monthly depreciation, selling and scrapping |
| `tests/Feature/AttendanceAndLeaveTest.php` | Attendance, days off, and leave with its approval |
| `tests/Feature/AuditLogTest.php` | Who may read the activity log, its filters, and that a clinic sees only its own lines |
| `tests/Feature/AuditorAreaTest.php` | Journal, ledger, chart of accounts, trial balance and the check of the books |
| `tests/Feature/AuthenticationTest.php` | Signing in and out, and that nobody can register alone |
| `tests/Feature/BillsTest.php` | Supplier bills: VAT, tax withheld, paying in part or in full |
| `tests/Feature/PrintedListsAndRepeatsTest.php` | A printed list has every row of its filter, and a refused form can be sent again at once |
| `tests/Feature/BranchFormsTest.php` | A person of one branch cannot send a form with a record of another branch |
| `tests/Feature/BranchListsTest.php` | A person of one branch sees only the rows, totals and Excel files of that branch |
| `tests/Feature/CashierTest.php` | Opening, counting and closing the drawer, and the alert about a difference |
| `tests/Feature/ClaimsTest.php` | Insurance claims from the batch to the payment, the write-off and the second try |
| `tests/Feature/CloseOutTest.php` | Opening balances of insurers and suppliers, the checks of the books, Excel on the lists |
| `tests/Feature/ClosingTest.php` | Closing and opening months, the end of the year, and the adjustment entry |
| `tests/Feature/CommissionsTest.php` | The terms of a doctor, what is earned on collected money, and paying it |
| `tests/Feature/CreditNotesTest.php` | Taking lines of an invoice back and what happens to money already paid |
| `tests/Feature/DashboardsTest.php` | The figures of each dashboard, from the same books as the statements |
| `tests/Feature/DataExportTest.php` | The copy of the clinic's own data as a zip of CSV files |
| `tests/Feature/DatabaseStructureTest.php` | The tables have the agreed columns |
| `tests/Feature/DoctorScheduleTest.php` | Working hours, slot length and leave of a doctor |
| `tests/Feature/EmailLogoTest.php` | The logo that the emails point to exists |
| `tests/Feature/EmailsTest.php` | The four emails in both languages: subject, text, direction, link, person. And the daily reminder: who, when, how often |
| `tests/Feature/EmployeesTest.php` | The staff file: adding, editing, documents, and leaving the clinic |
| `tests/Feature/EnterOrganizationTest.php` | The platform owner works inside a clinic and comes out again |
| `tests/Feature/EveryFormTest.php` | Every address that writes has one correct request in FillsClinic, and the app accepts it |
| `tests/Feature/ExpensesTest.php` | Expenses paid at once, voiding them, and cash that never goes below zero |
| `tests/Feature/Golden/ComparesTheMonth.php` | Helper of GoldenMonthTest: compares every screen and report with the answers |
| `tests/Feature/Golden/GoldenEdgesTest.php` | The problems that the golden month showed, each on the smallest story and beside a case that is right |
| `tests/Feature/Golden/GoldenScriptTest.php` | The answers of the golden month come from make.py alone, which knows nothing about the app |
| `tests/Feature/Golden/PlaysTheMonth.php` | Helper of GoldenMonthTest: does the work of the month through the real addresses |
| `tests/Feature/GoldenMonthTest.php` | A whole month of a clinic with two branches, compared with answers worked out outside the app |
| `tests/Feature/ImportsTest.php` | Importing patients, services and opening balances from Excel or CSV |
| `tests/Feature/InsuredCorrectionsTest.php` | A credit note on an insured invoice splits the rest again |
| `tests/Feature/InsurersTest.php` | Insurers, companies and their contracts |
| `tests/Feature/InvestigationsTest.php` | Laboratory and radiology, from the request to the released result |
| `tests/Feature/ReopenedVisitBillsTest.php` | A finished visit is opened again and changed: every service is billed once, whatever the desk does with its bills |
| `tests/Feature/InvoicesTest.php` | Invoices: draft, issue, posting, discount, insurance, currency, cancelling |
| `tests/Feature/LanguageAndPreferencesTest.php` | Changing the language and the colours, and that the choice is kept |
| `tests/Feature/ManyRecordsTest.php` | The number of queries of every page stays the same when the clinic grows to thousands of records |
| `tests/Feature/MenuRulesFixtureTest.php` | The menu of every role against the agreed sheet |
| `tests/Feature/DrawerExpensesTest.php` | An expense paid from the drawer of a shift: at the closing, after it, and voided |
| `tests/Feature/MoneyMovementsTest.php` | Cash to the bank and back, the owner's money, paying over what payroll held back, and the drawer the cash came from |
| `tests/Feature/MoneyScreenTest.php` | The Cash and bank screen: who opens it, what it lists, saving, voiding and Excel |
| `tests/Feature/NavigationAndRolesTest.php` | What each role sees in the menu, and the switches of the modules |
| `tests/Feature/OldDatabaseMigrationTest.php` | A database of an older version is updated and loses nothing |
| `tests/Feature/OpeningBalanceTest.php` | The guided opening balances: what is posted, who may, and until when |
| `tests/Feature/OrganizationDeleteTest.php` | Deleting a clinic removes everything of it and nothing of the others |
| `tests/Feature/OrganizationEditTest.php` | The platform owner corrects what was typed when a clinic was created |
| `tests/Feature/PackagesTest.php` | Selling a package, giving its sessions, cancelling it |
| `tests/Feature/PagesForTheScreensTest.php` | What the server sends to every page, kept in tests/Fixtures/pages for the screen guards |
| `tests/Feature/PatientPayersTest.php` | Who pays for a patient over time |
| `tests/Feature/PatientsTest.php` | Registering a patient, duplicates, the profile and its documents |
| `tests/Feature/PaymentsTest.php` | Payments, advances, credit, exchange differences, refunds and voiding |
| `tests/Feature/PayrollTest.php` | The monthly salaries, from the calculation to the payment |
| `tests/Feature/PlatformOrganizationsTest.php` | Creating a clinic with its first owner |
| `tests/Feature/PostingEngineTest.php` | Balanced entries, numbering, closed months and reversals |
| `tests/Feature/QueueTest.php` | Checking a patient in and moving him through the waiting room |
| `tests/Feature/RandomOperationsTest.php` | Hundreds of money operations in a random order, and the books still agree after each one |
| `tests/Feature/RefusalsForTheScreensTest.php` | Which boxes the server refuses in every form, kept in tests/Fixtures/refusals.json for the screen guards |
| `tests/Feature/ReportsTest.php` | The reports centre and the analysis reports |
| `tests/Feature/RolesScreenTest.php` | The table of roles and screens |
| `tests/Feature/RoutesAndWiringTest.php` | Routes, controllers, pages and translations agree with each other |
| `tests/Feature/SeesPatientsTest.php` | An owner or a manager who also treats patients |
| `tests/Feature/ServicesTest.php` | The list of services and prices |
| `tests/Feature/SettingsAndBranchesTest.php` | The settings of the clinic and its branches |
| `tests/Feature/SetupWizardTest.php` | The first steps of a new clinic |
| `tests/Feature/SignedInHomeTest.php` | Every role reaches its dashboard after signing in |
| `tests/Feature/StatementsAssetsTest.php` | The statements after assets were bought, depreciated and sold |
| `tests/Feature/StatementsTest.php` | The three statements agree with the books, and an issued pack stays as it was |
| `tests/Feature/SubscriptionEndTest.php` | The warning before the end of a subscription, and no sign-in after it |
| `tests/Feature/SubscriptionsTest.php` | The subscriptions screen: users, price, end date |
| `tests/Feature/TaxTest.php` | The VAT return, filing it, and paying the tax office |
| `tests/Feature/TenantIsolationAndBranchesTest.php` | A clinic sees only its own accounts and branches |
| `tests/Feature/TogetherTest.php` | Two people press at the same moment, each in a process of its own |
| `tests/Feature/UserAccessTest.php` | Screens that are given to one person and not to the role |
| `tests/Feature/UsersAndInvitationsTest.php` | Adding, inviting, editing and switching off a person |
| `tests/Feature/VisitsTest.php` | The visit: notes, vitals, diagnoses, prescription, services, orders |
| `tests/Feature/WholeClinicCostsTest.php` | A cost of the whole clinic: in no single branch, while the cash leaves one branch |

### Security

| File | What it checks |
|---|---|
| `tests/Security/AccessControlSecurityTest.php` | A screen that is not in the menu of a role is refused by its address too |
| `tests/Security/AdjustmentBranchTest.php` | An adjustment entry takes a branch of this clinic only |
| `tests/Security/AuthenticationSecurityTest.php` | Lock after wrong passwords, reset links that work once, password rules, cookies |
| `tests/Security/BranchIsolationSecurityTest.php` | What a person of one branch can reach in a group with several branches |
| `tests/Security/BranchSweepSecurityTest.php` | A person of one branch tries every address with a record of the other branch |
| `tests/Security/ConfigurationSecurityTest.php` | Safe settings, and nothing private in git |
| `tests/Security/CrossClinicSweepSecurityTest.php` | A clinic tries every address with the records of another clinic |
| `tests/Security/ForeignRecordsInFormsSecurityTest.php` | A form of my clinic with the record number of another clinic inside |
| `tests/Security/HostileInputSecurityTest.php` | Strange values in every box of every form: never a broken page, never a wrong value saved |
| `tests/Security/InputHandlingSecurityTest.php` | Scripts, SQL, disguised and too big files, spreadsheet formulas |
| `tests/Security/MedicalPrivacySecurityTest.php` | Medical data only for people with the right to the clinical record |
| `tests/Security/RouteSecurityTest.php` | Every address needs a sign-in, the right group and a limit on tries where it matters |
| `tests/Security/SecurityHeadersTest.php` | The protection headers of the browser on every page |
| `tests/Security/SessionsSecurityTest.php` | Two devices, a changed password, a person switched off, a suspended clinic, a new role |
| `tests/Security/SourceCodeSecurityTest.php` | Dangerous patterns in the code of the app |
| `tests/Security/Support/SourceRules.php` | Helper of SourceCodeSecurityTest: the patterns |
| `tests/Security/Support/SourceScan.php` | Helper of SourceCodeSecurityTest: reads the files |

### Screens

| File | What it checks |
|---|---|
| `tests/js/age.spec.js` | The age of a patient in words, and the drugs of a prescription by name |
| `tests/js/appointmentActions.spec.js` | The day calendar and booking an appointment |
| `tests/js/assets.spec.js` | The asset screens |
| `tests/js/auditor.spec.js` | The screens for the auditor |
| `tests/js/authAndShell.spec.js` | The sign-in pages and the top bar |
| `tests/js/modal.spec.js` | Pop-up windows keep the keyboard inside, close with Esc (not while saving) and give the focus back |
| `tests/js/labels.spec.js` | Every label is tied to its field |
| `tests/js/lists.spec.js` | Tabs stay after a reload, the next page starts at the top, and printing asks for every row |
| `tests/js/toastsBack.spec.js` | The Back button does not repeat an old refusal |
| `tests/js/cameBack.spec.js` | Back opens the page again from the server and keeps it locked until the answer |
| `tests/js/listChanges.spec.js` | What one person changed in a list that others change too |
| `tests/js/formStandIn.spec.js` | The stand-in for a form behaves like the one of Inertia |
| `tests/js/branchLock.spec.js` | What a person of one branch sees of the other branches |
| `tests/js/cashierActions.spec.js` | Counting and closing the drawer |
| `tests/js/claimActions.spec.js` | The windows of an insurance claim |
| `tests/js/claimButtons.spec.js` | The small buttons of a claim |
| `tests/js/closeout.spec.js` | The Excel and PDF buttons, and the opening balances of insurers and suppliers |
| `tests/js/closing.spec.js` | Closing a month and a year, and the adjustment entry |
| `tests/js/components.spec.js` | The small parts that many screens share |
| `tests/js/dashboards.spec.js` | The dashboards, their charts and the lists of things to do |
| `tests/js/dates.spec.js` | Dates in Cairo time and adding months |
| `tests/js/doctors.spec.js` | The screens of doctors and their shares |
| `tests/js/format.spec.js` | How numbers and money are written |
| `tests/js/guards/app.js` | Helper: opens a page in the real app, with a made-up server |
| `tests/js/guards/everyPageOpens.spec.js` | Every page opens in both languages, with no error, missing value or raw key |
| `tests/js/guards/explore.js` | Helper: finds every form of a page by pressing its buttons, and sends it |
| `tests/js/guards/refusals.spec.js` | Every page shows the message of every box that the server refused |
| `tests/js/helpers.js` | Helper: opens a screen with a stand-in for Inertia, types and clicks |
| `tests/js/hr.spec.js` | The screens of employees, attendance and leave |
| `tests/js/i18n.spec.js` | English and Arabic have the same words, and none is empty |
| `tests/js/imports.spec.js` | The screens for importing lists and exporting the data |
| `tests/js/investigations.spec.js` | The laboratory and radiology screens |
| `tests/js/invoiceButtons.spec.js` | The buttons around an invoice |
| `tests/js/invoiceEditor.spec.js` | Editing an invoice: sums, discounts and saving by itself |
| `tests/js/moduleStub.spec.js` | The page of a module that is still to come |
| `tests/js/openingBalance.spec.js` | The screen of the opening balances |
| `tests/js/organizationForm.spec.js` | The form of a new or edited clinic |
| `tests/js/packageActions.spec.js` | Selling a package |
| `tests/js/packageSessions.spec.js` | The buttons of one package |
| `tests/js/pageCheck.spec.js` | Every screen file has a test |
| `tests/js/patientActions.spec.js` | The buttons of the patient profile |
| `tests/js/patientAndSetup.spec.js` | The patient form, the settings and the first set-up |
| `tests/js/money.spec.js` | The Cash and bank screen: the window of a movement, the drawer, voiding |
| `tests/js/payables.spec.js` | Expenses, bills and paying suppliers |
| `tests/js/payroll.spec.js` | The payroll screens |
| `tests/js/platformOrganizations.spec.js` | The buttons of the list of clinics |
| `tests/js/press.js` | Helper: presses every button of a screen |
| `tests/js/pressAppointments.spec.js` | Presses every button of the appointments |
| `tests/js/pressEverything.spec.js` | Presses every button of most screens |
| `tests/js/pressInvoiceEditor.spec.js` | Presses every button of the invoice editor |
| `tests/js/pressMore.spec.js` | Presses every button of the other screens |
| `tests/js/pressPatientSetup.spec.js` | Presses every button of patients and settings |
| `tests/js/priceForms.spec.js` | The forms of a service and of an insurance contract |
| `tests/js/queueActions.spec.js` | The board of the waiting room |
| `tests/js/render.spec.js` | The main screens open in both languages |
| `tests/js/reports.spec.js` | The reports centre and the analysis reports |
| `tests/js/shellLayout.spec.js` | The frame around every page |
| `tests/js/sidebar.spec.js` | Opening and closing the side menu |
| `tests/js/statements.spec.js` | The financial statements and the choice of a period |
| `tests/js/taxaging.spec.js` | Who owes what, VAT and tax withheld |
| `tests/js/useT.spec.js` | The helper that gives the words of a language |
| `tests/js/userForm.spec.js` | The form of a person and the screens he may open |
| `tests/js/visitActions.spec.js` | The screen of a visit and saving it by itself |
| `tests/js/visitSaving.spec.js` | The visit on a slow net, with a refused save, and with two people on it |
| `tests/js/wiring.spec.js` | The screens, the menu and the server use the same names |

### Browser

| File | What it checks |
|---|---|
| `e2e/actions.mjs` | Everything that does not save: search, filters, pages, Excel, printing, the keyboard, dark colours |
| `e2e/after-answers.mjs` | The cash of a shared purchase and of a salary without a branch, a wrong first day back, a doctor who stops being one |
| `e2e/bill-void.mjs` | The window that voids a payment of a supplier, and its two buttons |
| `e2e/branch-lock.mjs` | A patient of one branch is served in another one |
| `e2e/drawer.mjs` | An expense paid from a cashier's drawer, during the shift and after it |
| `e2e/import.mjs` | A new clinic moves in from Excel, and the totals agree with the files |
| `e2e/journeys.mjs` | A clinic from its first day to the end of its month, each job by the person who does it |
| `e2e/kit.mjs` | Helper: signing in, sizes, languages, pictures, results |
| `e2e/layout.mjs` | Helper: finds cut, overlapping and untranslated text on a drawn page |
| `e2e/money.mjs` | Cash to the bank and back, the owner's money, paying the insurance authority, voiding |
| `e2e/pages.mjs` | Helper: every address, who may open it, and the records it needs |
| `e2e/saves-accounts.mjs` | Part of saves.mjs: suppliers, bills, expenses, tax, assets, closing |
| `e2e/saves-billing.mjs` | Part of saves.mjs: invoices, the drawer, payments, packages |
| `e2e/saves-core.mjs` | Helper of saves.mjs: sends a request from a signed-in page and compares the records before and after |
| `e2e/saves-desk.mjs` | Part of saves.mjs: patients, appointments, the queue, the visit |
| `e2e/saves-insurance.mjs` | Part of saves.mjs: insurers, contracts, claims |
| `e2e/saves-lab.mjs` | Part of saves.mjs: laboratory and radiology |
| `e2e/saves-people.mjs` | Part of saves.mjs: doctors' shares, employees, leave, salaries |
| `e2e/saves-platform.mjs` | Part of saves.mjs: the platform owner, signing in and out, passwords |
| `e2e/saves-screen.mjs` | The saves people do most, pressed on the screen: a refusal, a double click, going back, two people at one record |
| `e2e/saves-settings.mjs` | Part of saves.mjs: settings, users, services, imports |
| `e2e/saves.mjs` | Every address that writes: a good save, the same save twice at once, a refused one, and one without the right |
| `e2e/screens.mjs` | Every screen for every role, on a computer and a phone, in Arabic and English |
| `e2e/steps.mjs` | Helper: fills a form by its labels, saves, and looks into the database |
| `e2e/visit-two.mjs` | The visit on a slow net, with a refused save and with two people on it, and the allergy in its three states |
| `e2e/windows.mjs` | The windows: a refusal is written inside, the keyboard stays in, and on a phone the top can be reached |

### Helpers

| File | What it checks |
|---|---|
| `tests/Concerns/BillsPatients.php` | A clinic on Monday 2 November 2026 with its accounts, an open shift and issued invoices |
| `tests/Concerns/CreatesClinics.php` | A clinic and its people |
| `tests/Concerns/FillsBranches.php` | Two branches with one record of every kind |
| `tests/Concerns/FillsClinic.php` | A clinic with something on every screen, and one correct request for every address that writes |
| `tests/Concerns/MakesCommissions.php` | Doctors with terms, and their paid invoices |
| `tests/Concerns/MakesInvestigations.php` | Lab tests, scans and requests |
| `tests/Concerns/MakesStaff.php` | Employees and leave requests |
| `tests/Concerns/SignsInAsRole.php` | Signing in as a role, and reading its menu |
