## Onde paramos
- Cards #1 e #2 prontos: stack Docker (Laravel 12, Pest, pgvector, redis, ollama) e modelo `qwen2.5:3b` escolhido (uma chamada por transação).
- Card #3 pronto, falta commit: migrations das 7 tabelas da seção 5 (`imports`, `transactions`, `categories`, `category_rules`, `bills`, `reconciliations`, `llm_calls`), com CHECK no banco para `direction`, `category_source`, `confidence` (0 a 1), tipo de categoria e método de conciliação.
- `fingerprint` único, `amount_cents` em bigint, `embedding vector(768)` via `pgvector/pgvector` 0.2.2 (cast `Vector`).
- Models só `Category` e `Transaction`. `CategorySeeder` idempotente: 11 categorias de sistema (2 receitas, 9 despesas). `migrate:fresh --seed` roda limpo; 16 testes verdes.
- `llm_calls` guarda só `prompt_hash`, nunca o prompt.

## Próximo passo
- `scripts/board start 4`: gerador de dataset falso rotulado, 200 transações (150 histórico, 50 teste), incluindo uma com prompt injection na descrição.
