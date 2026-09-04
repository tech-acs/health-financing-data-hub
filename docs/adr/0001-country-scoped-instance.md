# Use a Generic Country-Scoped Instance

The Hub uses a single-country application boundary rather than multi-tenant infrastructure. The current deployment is configured for Ethiopia, but domain rules remain generic so a future country can be supported without implying that cross-country aggregation, comparison, or shared tenancy already exists.

## Considered Options

- Use Ethiopia-specific domain language throughout the application.
- Build multi-country tenancy immediately.
- Use a generic country-scoped instance now, with multi-tenancy deferred.

## Consequences

Every governed artifact and access decision is scoped to one country. Future multi-country support will require an explicit architectural decision rather than being inferred from today’s country parameter.
