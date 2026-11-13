# Separate the Data Foundation from Analytical Applications

Use distinct Data lake, Data processing and Data warehouse modules within one Laravel application, with module-owned writes and explicit cross-module interfaces. Data lake collection preserves machine-readable source datasets; semantic transformation belongs to user-triggered Data processing, and analytical applications consume data warehouse datasets while retaining their own outputs.

This replaces the accounting-centered organization of upstream processing so datasets can serve non-NHA uses without requiring accounting rounds or SHA classifications. Separate deployment is not required; applications deliberately do not feed analytical results back into the Exchange, even though doing so could enable additional reuse.
