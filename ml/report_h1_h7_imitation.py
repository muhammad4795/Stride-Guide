"""Render saved experiment results only; no training."""
from pathlib import Path
import json
ROOT=Path(__file__).resolve().parents[1]; P=ROOT/'ml/results/h1_h7_imitation_v1_run2'
m=json.loads((P/'metrics.json').read_text()); v=json.loads((P/'validation_selection.json').read_text())
lines=['# H1–H7 Random Forest imitation experiment — results for 01','',
'11 December 2026. Owner-authorised isolated research experiment. **Not integrated.** Current feature, dataset and H1–H7 remain the baseline. No readiness/injury/HR target substitution.', '',
'## Decision', '',
'**Do not integrate these RF candidates as a replacement for the current engine.** All selected RF/tree candidates reproduce all 13,236 generated test labels, but all fail the exact sleep boundary: 108/810 artificial cases disagree with H1–H7, including 18 Increase predictions where the rule says Reduce. Adding duration and HR offers no measured fidelity benefit. RF is larger and slower than the small tree in the measured Python setup. Direct rules retain exact policy semantics.', '',
'The candidate is reproducible and usable as an offline research comparator. It is not technically ready to replace the live policy over the engine’s continuous sleep input domain. This conclusion is about implementation fidelity, not whether the generating recommendations are physiologically appropriate.', '',
'## Frozen protocol and data', '',
'Version `h1_h7_imitation_v1`; completed training/evaluation artifacts in `ml/results/h1_h7_imitation_v1_run2/`. Labels came directly from the unchanged pure PHP H1–H7 evaluator. All 67,145 rows were cross-checked against independent branch logic and later an independent scalar direction oracle. Source features were matched to the original by participant/date; no source values changed. Duration minutes were converted to seconds only at the PHP interface.', '',
'Primary predictors: sleep hours, stress, manual intensity. Secondary: those three plus duration and average HR. Numeric passthrough and training-fitted one-hot categories; no IDs, dates, fitness, generated flags/branches/actions or future fields in predictors. One-hot categories reject unknown values; fitted classifiers are not substitutes for the app’s full input/context validation.', '',
'Participant-disjoint historical assignments and pilot-in-train restrictions were preserved. The test partition has already been inspected/reused in earlier work and the descriptive audit: this is **exploratory reused-test evaluation**, not a fresh independent holdout. The source is synthetic; timing, questionnaire/category equivalence and suitability of the reference run remain unverified. No independent recommendation labels or beneficial outcomes are present.', '',
'| Split | Participants | Rows | Increase | Maintain | Reduce |','| --- | ---: | ---: | ---: | ---: | ---: |']
for split in ['train','validation','test']:
 c=m['coverage'][split]; lines.append(f"| {split} | {c['participants']:,} | {c['rows']:,} | {c['classes']['Increase']:,} | {c['classes']['Maintain']:,} | {c['classes']['Reduce']:,} |")
lines += ['', 'All source running rows were technically evaluable; this does not establish eligibility for actual exercise advice. No withholding/mismatch guard was applied to improve reported model scores. Explanation dimensions remain deterministic policy outputs and were not learned.', '',
'## Validation selection — before test evaluation', '',
'Seed42. RF200 trees, one worker. Tree candidates depth3/leaf1 and depth6/leaf1; RF depth6/leaf10 and depth12/leaf5. Highest validation macro-F1 wins; first/simpler wins exact ties. Selected models refitted on train+validation (53,909 rows). Majority baselines used training labels only. Configurations and selection were saved before test predictions. No test-driven changes.', '',
'| Inputs / family | Candidate depth / leaf | Validation accuracy | Validation macro-F1 | Selected |', '| --- | --- | ---: | ---: | --- |']
for k,items in v['candidates'].items():
 for i,z in enumerate(items):
  lines.append(f"| {k} | {z['config']['max_depth']} / {z['config']['min_samples_leaf']} | {z['metrics']['accuracy']:.6f} | {z['metrics']['macro_f1']:.6f} | {'Yes' if i==v['selected'][k]['candidate_index'] else 'No'} |")
lines += ['', 'The selected small tree has only9 nodes (5 leaves), despite a maximum-depth setting of6. Both selected RF candidates use depth6/leaf10. Full validation per-class metrics and count/normalised confusion matrices for every candidate, including rejected depth3 trees, are in `validation_selection.json`.', '',
'## Selected validation/test results', '',
'| Method | Validation accuracy | Validation macro-F1 | Test accuracy | Test macro-F1 | Test errors |', '| --- | ---: | ---: | ---: | ---: | ---: |']
for k,r in m['results'].items():
 lines.append(f"| {k} | {r['validation']['accuracy']:.6f} | {r['validation']['macro_f1']:.6f} | {r['test']['accuracy']:.6f} | {r['test']['macro_f1']:.6f} | {r['test']['errors']:,} |")
lines += ['', '**These are generated-label imitation scores, not independent recommendation accuracy.** Direct-rule self-agreement is100% by construction. The majority baseline always says Reduce; it demonstrates why accuracy alone is insufficient.', '',
'| Stage / method | Class | Precision | Recall | F1 | Support |', '| --- | --- | ---: | ---: | ---: | ---: |']
for stage in ['validation','test']:
 for name,k in [('All selected RF/tree and direct rules','three_tree'),('Majority (either input set)','three_majority')]:
  for c in ['Increase','Maintain','Reduce']:
   a=m['results'][k][stage]['per_class'][c]
   lines.append(f"| {stage}: {name} | {c} | {a['precision']:.6f} | {a['recall']:.6f} | {a['f1-score']:.6f} | {int(a['support']):,} |")
lines += ['', 'Confusion matrices below use **rows = generating-rule direction, columns = predicted Increase / Maintain / Reduce**. Selected learned methods share the same matrices; direct rules match them by construction. Full row-normalised versions are in `metrics.json`.', '']
for stage in ['validation','test']:
 for label,k in [('selected RF/tree','three_tree'),('majority','three_majority')]:
  lines += [f'{stage} — {label}:','```text',*[' '.join(f'{n:6d}' for n in row) for row in m['results'][k][stage]['confusion_counts']],'```','']
lines += ['## Errors by branch and observed thresholds', '',
'| Test subset | Rows | Errors: each selected RF/tree | Errors: majority |', '| --- | ---: | ---: | ---: |']
for k,z in m['results']['three_tree']['test_diagnostics'].items():
 lines.append(f"| {k} | {z['rows']:,} | {z['errors']} | {m['results']['three_majority']['test_diagnostics'][k]['errors']:,} |")
lines += ['', 'Near-threshold subsets are sleep6.9–7.1 inclusive, stress3/4 and stress7/8; they overlap and are not additive. All selected learned methods have zero observed test errors in every H branch and these subsets, and zero Increase-when-rule-Reduce errors. Participant-average test error is0 for each selected learned model; corresponding baseline values are saved in metrics. No confidence intervals or external validity are claimed.', '',
'## Artificial boundary evaluation — distinct from observed data', '',
'Predeclared grid: sleep6.9/6.99/7/7.01/7.1 × stress1/3/4/7/8/10 × Low/Medium/High × duration20/70/120min × HR83/130/201 =810 cases. These are engineering fixtures, never mixed into training or counted as independent runners.', '',
'| Method group | Agreement | Errors | Increase where rule says Reduce |', '| --- | ---: | ---: | ---: |',
'| Each selected RF and tree, three/five inputs |702/810 (86.67%)|108|18|',
'| Majority, either feature set |486/810 (60.00%)|324|0|',
'| Direct rules |810/810 (100%)|0|0|', '',
'All108 learned-model errors occur at sleep6.99 with stress below8. Of these,18 predict Increase and90 Maintain when H1–H7 says Reduce. The18 Increase cases represent two stress values (1 and3) at Low effort, repeated across nine duration/HR combinations; they are not18 independent real-world incidents.', '',
'Example: sleep6.99, stress3, Low, duration70min, HR130 → **H3 Reduce duration**, but all four learned candidates predict Increase. The nine-node tree splits sleep at approximately6.95000005, a midpoint between the source’s6.9 and7.0 values. This faithfully separates observed rounded data but not the actual `<7` engine condition. Stress splits3.5 and7.5 correctly separate the tested integer stress categories. A fractional stress input is outside the specified domain and was not tested as valid.', '',
'No rounding of user input, relabelling, threshold adjustment, extra model candidate or boundary-driven retraining was performed. Such steps would change the specification or require a separately frozen experiment. The discovered boundary mismatch is retained as a result.', '',
'## Do duration and HR help?', '',
'No improvement or additional errors were observed when moving from three to five inputs: all selected learned methods agree with one another on the test set and the810-case grid. Both trees use the same effective split thresholds and9 nodes. The five-input RF has more nodes and a larger artifact. Across the grid, varying duration/HR with the three driving inputs fixed caused no prediction changes; this limited check is not a proof of invariance over every possible numeric value. These contextual variables still have no causal or target-definition role in the policy.', '',
'## Size and timing', '',
'Uncompressed joblib bundles include preprocessing/provenance. Resident Python prediction, one thread, three warmups then21 repeats; medians below. DataFrame selection/preprocessing included, model loading/disk/PHP startup excluded. Batch is all13,236 test rows. Fixed sequential benchmark order and normal workstation variability limit small timing comparisons. No deployed latency claim.', '',
'| Method | Bundle bytes | Tree nodes | One-row median ms | Full-batch median ms |', '| --- | ---: | ---: | ---: | ---: |']
for k in ['three_tree','five_tree','three_rf','five_rf','three_majority','five_majority']:
 s,t=m['artifact_size'][k],m['timing'][k];lines.append(f"| {k} | {s['joblib_bytes']:,} | {s['tree_nodes']:,} | {t['one_record']['median_ms']:.4f} | {t['test_batch']['median_ms']:.4f} |")
t=m['timing']['direct_python_equivalent']
lines += [f"| Direct Python-equivalent policy | not a model bundle | — | {t['one_record']['median_ms']:.4f} | {t['test_batch']['median_ms']:.4f} |", '',
'Direct timing measures the independently verified Python equivalent, **not the production PHP service**. PHP source is4,109 bytes, a different artifact type from a serialized ML bundle. The small tree was faster than this particular vectorised Python rule implementation on a full batch; direct Python was faster for one row. RF offered no fidelity advantage and was slower/larger than the tree. No general claim that rules are always computationally fastest is made.', '',
'## Readiness and limitations', '',
'1. **Offline research ready:** versioned label provenance, reproducible configs/splits, raw predictions, independent metric recalculation and model reload checks are available.',
'2. **Not ready for live replacement:** valid continuous sleep inputs near7 do not preserve policy direction. Classifiers do not implement the app’s missing/context checks, current-condition freshness, selected-run reference handling or dimension explanations. No API integration has been implemented or tested.',
'3. **No demonstrated RF advantage:** perfect rounded-source imitation is shared by a9-node tree; five inputs add cost without measured benefit. Retain the direct live engine and keep RF as the research comparison.',
'4. **Recommendation validity unchanged:** synthetic source, undocumented measurement equivalence/timing, generated targets, reused test data and unverified progression/reference assumptions remain. No health effectiveness, safety, injury-prevention or independent recommendation accuracy claim follows.', '',
'## Reproducibility and preservation', '',
'Artifacts: `generated_label_ledger.csv`, `protocol.json`, `validation_selection.json`, `metrics.json`, six versioned `.joblib` bundles, raw `test_predictions.csv`, `artificial_boundary_predictions.csv`, error files, `independent_verification.json`, `output_hashes.json`, and `executed_experiment_source.py`. Ledger includes participant/date/source row, split, source/policy hashes, branch, direction and dimension provenance; only whitelisted predictors enter fitting.', '',
'Source SHA256: `4e18dd1e5669d47c559ff17437e096250d5ead3ab49fca2aa213d0cf7f638fa0`. Policy SHA256: `170bc86df0ff2117ec6e78d99b3db3d9a1427156284c90e5abd8bbabdd6d4ecc`. Split/script/plan hashes and dependency versions are in the frozen protocol. Dependencies were isolated in `tmp/h1_h7_research_deps`; the unusable historical environment was not changed.', '',
'The initial v1 attempt stopped before training during artificial-table column setup; its protocol/ledger and an abort note are preserved. Run2 performed the single validation-selection/test experiment reported here. Afterwards the broad file-preservation assertion failed before its before-map was saved. Exact changed files cannot be reconstructed; live session/rate-limit files had recent timestamps, consistent with concurrent app use but not proof of the cause. An independent check verified all60 previously hashed source/dataset/historical-result/engine files unchanged. The experiment contains no application endpoint, database operation or web-file mutation. We do not claim a successful complete database/runtime byte-for-byte check.', '',
'All saved models reload with identical predictions. Independent scalar direction checks matched all67,145 labels and810 fixtures; count confusion matrices and macro-F1 were independently recomputed. The runner was subsequently changed only to persist both preservation inventories and report differences instead of losing the audit map; no training, selection or results changed. The exact executed source matching the protocol hash is archived separately.', '',
'Reproduce with bundled Python and pinned research dependencies, using `ml/h1_h7_imitation_experiment.py --output <fresh-directory>`; it refuses an existing directory. The script records actual library versions. `ml/verify_h1_h7_imitation.py` rechecks the saved run without fitting. Use a fresh directory only for an authorised reproduction, not to search test-driven settings.', '',
'Short explanation for Madam: “We compared Random Forest, a small decision tree and direct rules using separately generated H1–H7 labels. RF and the tree reproduced every label in the reused synthetic test partition, but both made errors just below the sleep threshold. Adding duration and HR did not help. These results measure rule imitation; they do not independently validate the training recommendations. We therefore retain the direct rules in the app.”','']
(ROOT/'docs/H1_H7_RF_IMITATION_RESULTS_FOR_01.md').write_text('\n'.join(lines),encoding='utf-8')
print('Saved report from frozen results.')
