# Keep Modeled Results Separate from Observed Evidence

The Health Accounts Engine and publication workflows deal with governed observed/statistical evidence. Any future simulator is treated as a black-box integration and must produce separately governed modeled or projected results from pinned inputs; modeled results must not be written into observed facts or statistical release packages.

## Considered Options

- Treat modeled outputs as another kind of observed release evidence.
- Keep the simulator as a separate, run-scoped evidence boundary.

## Consequences

Future simulator integrations must preserve model, calibration, input, contract, and run identity. Consumers must be able to distinguish statistical evidence from projections without relying on presentation labels alone.
