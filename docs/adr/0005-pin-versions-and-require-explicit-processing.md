# Pin Dataset Versions and Require Explicit Processing

Processing runs are initiated by users against immutable lake dataset versions and retain the configurations and mappings used. Warehouse datasets are not processing inputs in the target one-way lifecycle. New source versions flag dependent results but do not automatically initiate processing or silently replace existing outputs.

This trades automatic freshness for deliberate execution and explainable evidence. Successful runs may admit outputs directly where configured checks permit; separate review is required only by the applicable governance, while new versions must pass applicable gates before replacing current selections.
