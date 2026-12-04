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

## Questions (known numeric answers)

| Model | Questions | Right tool | Right value | Timeouts | Latency per question |
|---|---|---|---|---|---|
| qwen2.5:3b | 17 | 59% (10/17) | 35% (6/17) | 1 | 15.7 s |
| qwen2.5:3b | 15 | 47% (7/15) | 27% (4/15) | 0 | 16.6 s |
| qwen2.5:7b | 15 | 60% (9/15) | 33% (5/15) | 5 | 16.3 s (answered only) |

The 2 bill questions (`open_bills`) were both right. Between the two 3B runs, 2 sum questions moved to the right tool: small models are not deterministic, so one run is a sample, not a score.
The 3B model sends sum questions to `list_transactions` and adds up the rows itself, so the value comes out wrong.
The 7B model picks the right tool in 9 of the 10 questions it answers, but on CPU 5 requests go past the 30 s limit.

## Takeaways

- qwen2.5:3b is the default: it is the most accurate at categorization, and it is twice as fast on CPU.
- Tool choice for totals is the weak spot of small models. The next step is a clearer `sum_by_category` description, measured with the same eval.
