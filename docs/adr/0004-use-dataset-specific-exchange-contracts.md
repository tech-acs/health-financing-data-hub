# Use Dataset-Specific Exchange Contracts

The data warehouse accepts datasets with completely different schemas, using a common metadata envelope and dataset-specific admission contracts rather than a universal health-financing schema. Applications declare their own input requirements, and relationships between dataset versions and fields are optional and explicit.

This favors diverse reusable datasets over immediate uniform queryability. Compatibility, joins and mappings must be explicit; warehouse admission cannot imply SHA compatibility or suitability for every application.
