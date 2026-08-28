# User Testing

## Reset And Seed

Run these commands from the repository root:

```bash
php artisan migrate:fresh --seed --no-interaction
php artisan db:seed --class=Database\\Seeders\\UserTestingSeeder --no-interaction
```

The seeded accounts use the password `password`:

| Account | Email | Purpose |
| --- | --- | --- |
| Administrator | `admin@example.com` | Full workspace administration |
| Analyst | `analyst@example.com` | Data entry and analyst workflows |
| Approver | `approver@example.com` | Review and approval workflows |

## Workflow Checklist

- [ ] Sign in as the analyst and inspect source submissions, including staged and quarantined records.
- [ ] Review source-of-record decisions and confirm approved, blocked, and draft states.
- [ ] Inspect crosswalk rules and mapped canonical facts.
- [ ] Review SHA accounts, reconciliation checks, approved adjustments, and pending adjustments.
- [ ] Review indicator contracts, reference inputs, derived indicators, and restricted outputs.
- [ ] Review release packages, including current, superseded, withdrawn, draft, and in-review states.
- [ ] Review disclosure clearances, including cleared, suppressed, and pending states.
- [ ] Run the Simulator using the approved current release package.
- [ ] Sign in as the approver and verify approval actions are available only to the approver.
- [ ] Confirm restricted outputs remain governed by disclosure clearance before publication.

## Verification

The fixture invariant test can be run with:

```bash
php artisan test --compact tests/Feature/UserTestingSeederTest.php
```
