## Onde paramos
- Card #1 pronto: Docker Compose (app, pgvector, redis, ollama 0.40.19), Laravel 12 e Pest. Smoke: `bash tests/smoke/01-stack.sh`.
- Card #2 pronto, falta commit: modelos baixados no Ollama (`qwen2.5:3b`, `qwen2.5:7b`, `nomic-embed-text`). Smoke: `bash tests/smoke/02-ollama-speed.sh` (uns 5 min).
- Medido em CPU (WSL, 8 CPUs, sem GPU), 10 transações falsas: 3B por transação 4,5s/tx e 100% de acerto; 3B em lote 3,7s/tx e 70%; 7B 8,4s/tx (90%) e 8,9s/tx em lote (90%); embedding 0,015s/texto, 768 dimensões.
- Escolhido: `qwen2.5:3b`, uma chamada por transação (`OLLAMA_CHAT_MODEL` e `OLLAMA_EMBED_MODEL` no `.env.example`). Eval de 50 tx em cerca de 4 min; 200 tx sem regra em cerca de 15 min na fila.

## Próximo passo
- `scripts/board start 3`: migrations do modelo de dados (seção 5 do briefing) e seeder das categorias.
