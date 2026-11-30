# Offline verification

No live API requests were sent and no application data was changed.

- Parsed 335 Bruno requests and 4 environments using the installed Bruno parser.
- Compiled and tokenized 671 scripts using JavaScript and the installed desktop tokenizer.
- Verified exact mapping of workbook case IDs 1 through 118 and all 105 original Validation Data rows against a fresh extraction of the supplied workbook.
- Ran 367 prerequisite and coverage-gate checks. Missing configuration, stale prior-run results, partial results and unrun entries cannot receive a complete-run pass.
- Checked eight exact scaled-decimal arithmetic boundaries, including half-up rounding and the two-line and original 101-line totals.
- Ran 20 mocked scenario/control exercises in Bruno QuickJS with 243 assertions, including a deliberately injected server failure and explicit missing-adapter behavior. These validate scripts; they do not establish backend acceptance.

90 case IDs have API scenario/validation implementations; 28 require an unavailable external QA fixture service. Some of the 90 additionally need dedicated role accounts, lifecycle data or unresolved contracts. Every delivered case remains NOT_RUN and requirements_fully_verified=false.
