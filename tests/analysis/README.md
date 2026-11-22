# Offline forecast experiments

These scripts were moved out of `python/` because the web application does not import or run them. Their executable statements are unchanged. Run them deliberately in a research/test environment; they are not an automated regression suite or proof of current production accuracy.

| Script | Purpose | Required inputs |
| --- | --- | --- |
| `compare_horizons.py` | Calls the local product-evaluation route for the listed product IDs with 7/30/60-row holdout requests; prints WAPE and MAE comparisons. | Running Flask service and a matching disposable database dataset. `USER_ID` and `PRODUCTS` are hard-coded historical research identifiers. |
| `compare_zero_handling.py` | Compares sparse and zero-filled synthetic histories with a fixed-seasonality model and simplified zero-salvage restock estimate. Prints MAPE, WAPE, MAE, and order comparisons. | `synthetic_slow_sparse.csv` and `synthetic_slow_zerofilled.csv` beside the script. |
| `cross_validation_check.py` | Compares a fixed 30-day MAPE holdout with Prophet rolling-origin cross-validation. | `synthetic_sales.csv` beside the script and sufficient data for the fixed 730-day initial window. |

The synthetic input files in the last two rows are **not included**. These scripts will fail to load their data until those inputs are supplied. They use pandas/Prophet (and scipy for zero-handling), not the application UI. `compare_zero_handling.py` and `cross_validation_check.py` execute their experiments at import time; do not import them into Flask or a discovery-based test runner.

Commands from the project root:

```powershell
python tests/analysis/compare_horizons.py
python tests/analysis/compare_zero_handling.py
python tests/analysis/cross_validation_check.py
```

`__file__`-relative paths still read beside the script, now in this directory. No datasets were generated, experiments run, database settings changed, or model calculations modified during relocation.
