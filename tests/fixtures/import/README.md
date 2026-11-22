# Manual import fixtures

These CSV files were relocated from `python/` without changing their data. The application does not load them automatically. Use them through the file-import UI when deliberately testing previews and validation in a disposable store; a confirmed import replaces that store's dataset.

| File / group | Intended case |
| --- | --- |
| `capability_test.csv` | Larger generated sample for manual import exercises. |
| `capability_test_bad_rows.csv` | Companion sample containing problematic records. |
| `dirty/structural_bom.csv` | UTF-8 BOM handling. |
| `dirty/structural_semicolon.csv` | Semicolon-delimited input; use to observe current delimiter handling, not to assume support. |
| `dirty/sniff_ambiguous_dates.csv` | Date-format ambiguity and explicit date selection. |
| `dirty/rejected_rows_test.csv` | Invalid records in the review/validation flow. |
| `dirty/mapping_amount_steals_qty.csv` | Competing quantity/amount column names. |
| `dirty/mapping_product_code_steals_product.csv` | Product-name versus product-code mapping. |
| `dirty/mapping_subcategory_steals_category.csv` | Category/subcategory detection. |
| `dirty/killer_category_length.csv` | Category field-length handling. |
| `dirty/killer_sku_length.csv` | SKU field-length handling. |
| `dirty/killer_price_overflow.csv` | Prices beyond supported storage range. |
| `dirty/killer_encoding_cp1252.csv` | Windows-1252 input normalization. |
| `dirty/combined_problems_test.csv` | Several issues in a single upload. |

Filenames describe the case being exercised, not an assertion that the current implementation accepts or repairs every case. The existing automated `tests/system_smoke.php` builds its own temporary CSV and does not depend on these fixtures.
