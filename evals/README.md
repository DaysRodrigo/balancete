# Evals

Two evals run against fake data, inside a database transaction that is always rolled back.
Raw runs live in `results/YYYY-MM-DD.json`.

- `php artisan eval:categorize --model=X --fewshot=on|off`: layer 2 of the categorization (nearest labeled neighbors + LLM, no rules) on the 50 rows of `dataset/test.csv`, with the 150 rows of `dataset/history.csv` as labeled memory.
- `php artisan eval:questions --model=X`: the 17 questions in `questions.json` (15 on transactions, 2 on the bills of `dataset/bills.csv`), answered through the chat's tool calling. "Right tool" means the expected tool ran without an error. "Right value" means the expected amount is in the answer text and came from a tool result.

Hardware: CPU only (WSL, no GPU), Ollama. The app limits each LLM request to 30 s. A request that hits the limit counts as wrong.

## Categorization (50 transactions)

| Model | Few-shot | Accuracy | Sent straight through (accuracy) | Timeouts | Latency per transaction |
|---|---|---|---|---|---|
| qwen2.5:3b | off | 76% | 0 (all go to review) | 0 | 4.6 s |
| qwen2.5:3b | **on** | **94%** | 36 (97.2%) | 0 | 5.3 s |
| qwen2.5:7b | off | 56% | 0 (all go to review) | 0 | 10.7 s |
| qwen2.5:7b | on | 84% | 32 (100%) | 5 | 10.3 s |

Few-shot examples retrieved with pgvector raised accuracy from 76% to 94% on qwen2.5:3b, and from 56% to 84% on qwen2.5:7b.
Without examples, the confidence is capped at 0.5, so every transaction goes to the review queue.
On 2026-12-08 the prompt started asking for the reason in Brazilian Portuguese (it is written in the queue, with no browser language to follow). The 3B few-shot run gave the same result: 94%, 36 sent straight through at 97.2%, no failed calls, 6.1 s per transaction.

## Questions (known numeric answers)

| Model | Run | Questions | Right tool | Right value | Timeouts | Latency per question |
|---|---|---|---|---|---|---|
| qwen2.5:3b | 2026-12-08, answer in the language of the question | 17 | 53% (9/17) | **47% (8/17)** | 0 | 17.5 s |
| qwen2.5:3b | 2026-12-08, `list_transactions` returns a total | 17 | 59% (10/17) | 41% (7/17) | 0 | 22.9 s |
| qwen2.5:3b | 2026-12-08, same code, machine under load | 17 | 41% (7/17) | 29% (5/17) | 6 | 15.9 s (answered only) |
| qwen2.5:3b | 2026-12-04 | 17 | 59% (10/17) | 35% (6/17) | 1 | 15.7 s |
| qwen2.5:3b | 2026-12-04 | 15 | 47% (7/15) | 27% (4/15) | 0 | 16.6 s |
| qwen2.5:7b | 2026-12-04 | 15 | 60% (9/15) | 33% (5/15) | 5 | 16.3 s (answered only) |

The 3B model often sends sum questions to `list_transactions`. It used to add up the rows itself and get the value wrong; `list_transactions` now returns the net total of the listed rows and whether the limit cut the list. In the clean run after that change, the questions answered through `list_transactions` with the right value went from 1 to 4, while tool choice stayed at 10/17. The first run that day lost 6 questions to the 30 s limit and is kept for the record, not compared.
Small models are not deterministic: 2 questions on other tools (`top_counterparties`, `open_bills`) came out wrong in that run after being right before, so one run is a sample, not a score. Latency rose with more questions reaching the second (longer) call; one run does not separate that from machine load.
The prompt used to require answers in Portuguese; the model often answered English questions in English anyway, so it now answers in the language of the question and copies amounts exactly as the tool formatted them (in English it had written R$ 10,244.81, which the amount check cannot read). On these Portuguese questions the run stayed within the usual variation: one less right tool, one more right value.

The 7B model picks the right tool in 9 of the 10 questions it answers, but on CPU 5 requests go past the 30 s limit.

## Takeaways

- qwen2.5:3b is the default: it is the most accurate at categorization, and it is twice as fast on CPU.
- Tool choice for totals is the weak spot of small models. Returning the total from `list_transactions` made that path give right values; the next step is a clearer `sum_by_category` description, so category totals go to the tool built for them, measured with the same eval.
