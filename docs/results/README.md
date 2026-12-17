# Experiment results

Put raw logs and generated tables here so the report's numbers can be traced back to data.
Only real measurements belong in this folder — never output of `tests/fake_gateway.py`.

Suggested names: `<test>_<environment>_<distance>_<SF>_<device>.txt`, e.g. `range_LOS_250m_SF7_gateway.txt`.

Templates (copy, then replace the example rows):

| File | Used by |
|---|---|
| `range_manifest.template.csv` | `analysis/range_analysis.py` |
| `accuracy_ref.template.csv` | `analysis/accuracy_analysis.py --ref` |
| `power_states.template.csv` | `analysis/power_analysis.py --states` |
