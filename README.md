# Balancete

**AI-assisted bookkeeping for small businesses: import a bank statement, get every transaction categorized, match it against bills, and ask questions answered with the transactions behind each number.**

![Review queue: each transaction with its category, where it came from, the confidence and the reason](docs/screenshots/01-review-queue.png)

## The problem

Owners of small Brazilian businesses spend hours every month doing three things by hand:
reading the bank statement and labeling each line (supplier, tax, payroll, sale...), checking which bills were already paid,
and answering simple questions such as "how much did I pay supplier X in October?".

Balancete does the three of them. The design rule is **rules where possible, an LLM only where needed**:
reconciliation and totals are deterministic code; the LLM only labels ambiguous text and picks which query tool to call.

## How it works

```mermaid
flowchart LR
    CSV[Bank statement CSV] --> Q1[Import job<br/>fingerprint dedup]
    Q1 --> DB[(PostgreSQL<br/>+ pgvector)]
    Q1 --> R[Reconciliation<br/>amount, date ±3 days,<br/>counterparty]
    Q1 --> Q2[Categorize job]
    Q2 --> L1{1. Exact rule?}
    L1 -- yes --> DB
    L1 -- no --> L2[2. 5 nearest labeled<br/>transactions + LLM]
    L2 -- confident --> DB
    L2 -- low confidence --> L3[3. Review queue<br/>Filament]
    L3 -- correction becomes<br/>a new example --> DB
    R --> DB
    U[Question] --> C[Chat with tool calling]
    C --> T[4 read-only query tools]
    MCP[MCP client] --> T
    T --> DB
```

**Categorization in 3 layers**

1. **Exact rules.** A description that contains a rule's pattern (e.g. `posto ipiranga` → Transporte) goes straight to its category, with no LLM call. After the user labels the same description the same way 3 times, the app suggests turning it into a rule.
2. **Few-shot with pgvector.** The description is embedded (`nomic-embed-text`), the 5 nearest labeled transactions go into the prompt, and the model answers with structured output: a category from a closed list and a confidence. An invalid category is rejected.
3. **Human review.** Below the confidence threshold the transaction goes to the "Revisar" queue. A correction becomes a labeled example, so the next similar transaction is categorized from it.

**Questions.** The chat never writes SQL. The model picks one of 4 validated tools (`sum_by_category`, `list_transactions`, `top_counterparties`, `open_bills`), and the answer cites the transaction ids those tools returned. An amount in the answer that no tool returned is flagged.

**Reconciliation.** An open bill matches a transaction with the same direction, the exact amount, a date within 3 days of the due date and a similar counterparty. Exactly one candidate reconciles automatically; anything ambiguous waits for a manual choice.

## Screenshots

The panel is in English and Brazilian Portuguese: it opens in the browser language and the user menu switches it.

| | |
|---|---|
| ![Transaction detail](docs/screenshots/02-transaction-detail.png) | ![A question answered with its source](docs/screenshots/06-question.png) |
| **Transaction detail**: confirm or correct the category; a correction becomes an example for the next ones. | **Questions**: the answer, the tool calls behind it and links to the cited transactions. |
| ![Imports](docs/screenshots/03-imports.png) | ![Bills](docs/screenshots/04-bills.png) |
| **Imports**: rows read, new, duplicated and invalid for each statement. | **Bills**: open and paid, with the transaction each one was reconciled with. |
| ![Rules](docs/screenshots/05-rules.png) | ![Language menu](docs/screenshots/07-language.png) |
| **Rules**: exact patterns that label without the LLM. | **Language**: English or Portuguese from the user menu. |

## Eval results

Fake data, CPU only (WSL, no GPU), Ollama. Details and raw runs in [`evals/`](evals/README.md).

**Categorization** (50 test transactions, 150 labeled history transactions):

| Model | Few-shot examples | Accuracy | Sent without review (accuracy) | Latency per transaction |
|---|---|---|---|---|
| qwen2.5:3b | no | 76% | 0 | 4.6 s |
| qwen2.5:3b | **yes** | **94%** | 36 (97.2%) | 5.3 s |
| qwen2.5:7b | no | 56% | 0 | 10.7 s |
| qwen2.5:7b | yes | 84%\* | 32 (100%) | 10.3 s |

Few-shot examples retrieved with pgvector raised accuracy from 76% to 94% on qwen2.5:3b.

**Questions** (17 questions with a known numeric answer):

| Model | Questions | Right tool | Right value | Latency per question |
|---|---|---|---|---|
| qwen2.5:3b | 17 | 53% (9/17) | 47% (8/17) | 17.5 s |
| qwen2.5:7b | 15 (run before the 2 bill questions) | 60% (9/15)\* | 33% (5/15)\* | 16.3 s |

\* Requests that went past the app's 30 s limit on CPU count as wrong: 5 for the 7B model in each eval.
The small model's weak spot is totals: it often lists transactions instead of calling `sum_by_category`. `list_transactions` now returns the total of the listed rows, which raised right values from 35% to 41% with the same tool choice (47% in the latest run); every run is in [`evals/README.md`](evals/README.md).

## Key decisions

- **Money in integer cents** (`bigint`), never floats. Amounts typed in reais are converted with string arithmetic.
- **Rules before the LLM.** Totals, reconciliation and exact-match categories never call a model: they are cheaper, faster and testable.
- **Tools instead of SQL.** The model chooses among 4 validated tools with typed parameters; it never generates a query.
- **Idempotent import.** Each transaction has a fingerprint, so importing the same file twice changes nothing.
- **Sensitive data and prompt injection.** CPF, CNPJ and account numbers are masked before any prompt. Statement text is treated as untrusted input: descriptions are cut and suspicious ones are replaced before they reach the chat. No personal data and no full prompt is logged.
- **Every LLM call is logged** in `llm_calls` (model, purpose, tokens, latency, error), without the prompt.
- **The test suite never calls the LLM.** `Embedder` and `Categorizer` are interfaces with fakes; real-model checks live in `tests/smoke/`.

## Run it

Requires Docker only. Plan for:

- **Disk:** about 13 GB (10 GB of images, most of it the Ollama image, plus 2.2 GB for `qwen2.5:3b` and `nomic-embed-text`).
- **Memory:** about 4 GB for the whole stack with `qwen2.5:3b` loaded; give Docker 8 GB. `qwen2.5:7b` needs about 3 GB more.
- **CPU is enough**, no GPU needed, but answers take 15-25 s. The first question after start also loads the model and may hit the app's 30 s limit once: ask again.

```bash
git clone https://github.com/DaysRodrigo/balancete.git && cd balancete
docker compose up -d --build          # installs, creates .env, runs migrations, starts the worker
docker compose exec ollama ollama pull qwen2.5:3b
docker compose exec ollama ollama pull nomic-embed-text
docker compose exec app php artisan db:seed
docker compose exec app php artisan make:filament-user
```

The `worker` service runs the queues (imports and categorization). After changing code, run `docker compose restart worker`.

Open http://localhost:8000/admin. Then:

```bash
docker compose exec app php artisan balancete:seed-history           # labeled history for few-shot
docker compose exec app php artisan import:statement evals/dataset/test.csv --account="Demo"
docker compose exec app php artisan balancete:ask "Quanto gastei com transporte em novembro de 2026?"
docker compose exec app php artisan eval:categorize --fewshot=on
docker compose exec app php artisan eval:questions
docker compose exec app php artisan test
docker compose exec app ./vendor/bin/phpstan analyse --memory-limit=1G   # Larastan level 5 + dead code
```

The UI is in Brazilian Portuguese and English: it opens in the browser language (Brazilian Portuguese otherwise) and the user menu switches it. The chat answers in the language of the question. The code is in English.

## MCP

The same 4 query tools are exposed by a read-only MCP server over stdio. To use it from Claude Code:

```bash
claude mcp add balancete -- docker compose -f /path/to/balancete/docker-compose.yml exec -T app php artisan mcp:start balancete
```

In Claude Desktop, add the same command to `claude_desktop_config.json`:

```json
{
  "mcpServers": {
    "balancete": {
      "command": "docker",
      "args": ["compose", "-f", "/path/to/balancete/docker-compose.yml", "exec", "-T", "app", "php", "artisan", "mcp:start", "balancete"]
    }
  }
}
```

stdio is meant for a local client. A cloud-hosted client would receive the tool results: documents are masked, but names, e-mails and phone numbers in descriptions are not.

## Limitations and next steps

- Out of scope: Open Finance or real bank connections, OFX, multiple currencies, multiple users or tenants, production deployment, mobile app.
- Single admin user; `APP_DEBUG` must be `false` outside development.
- A clearer `sum_by_category` description, measured with the same eval, to fix the small model's tool choice for totals.
- MCP over HTTP with a token (origin check, authentication, timeouts).
- A filter by direction in `open_bills`, and undo for reconciliations.
- The LLM reason of a category is written in Brazilian Portuguese, since the queue has no browser language to follow: in English the panel shows it as written. Next: ask the model for the reason in both languages and store both.
- Accounts as their own table (name, bank), managed in the panel. Today an account is the name given at upload, picked from the ones already used.

## Built with AI-assisted development

Built with Claude Code as a coding assistant. I made the architecture, security and testing decisions, and reviewed every change.

## License

[MIT](LICENSE)
