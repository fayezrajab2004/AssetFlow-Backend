# Demo data

Run the demo seeder only in a local or testing environment:

```powershell
php artisan migrate:fresh --seed
```

This command deletes the current database data before recreating the schema.
The command prints the demo manager email and a generated password. To use a
stable local password, set `DEMO_MANAGER_PASSWORD` to at least 12 characters in
your uncommitted `.env` file. `DEMO_MANAGER_EMAIL` can also be overridden.

The seeded flow contains one organization, an active maintenance manager, two
sites, three assets, three critical services, and six asset-service links.
`DatabaseSeeder` skips demo data in production, and `DemoDataSeeder` refuses a
direct production run.
